<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'err' => 'method']);
    exit;
}

// Reject oversized bodies by the declared Content-Length BEFORE reading them,
// so a large POST cannot be buffered into memory first. The post-read check
// stays as a fallback for chunked requests that omit Content-Length.
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 65536) { http_response_code(413); echo '{"ok":false}'; exit; }

$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 65536) { http_response_code(413); echo '{"ok":false}'; exit; }

$body = json_decode($raw, true);
if (!is_array($body) || empty($body['v']) || empty($body['fp']) || !is_array($body['fp'])
    || json_encode($body) === false) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'err' => 'bad_body']);
    exit;
}

$visit_id = filter_var($body['v'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($visit_id === false) { http_response_code(400); echo '{"ok":false}'; exit; }

// Read and claim under the same lock used by visit deletion.
$pdo = null;
try {
    $pdo = db();
    $pdo->beginTransaction();
    $st = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, ts, NOW()) AS age, fingerprint_id
                         FROM visits WHERE id = ? AND kind = 'click' FOR UPDATE");
    $st->execute([$visit_id]);
    $visit = $st->fetch();
    if (!$visit) {
        $pdo->rollBack();
        http_response_code(404);
        echo '{"ok":false}';
        exit;
    }
    if ((int)$visit['age'] > 300) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['ok' => false, 'err' => 'expired']);
        exit;
    }
    if ($visit['fingerprint_id'] !== null) {
        $pdo->rollBack();
        echo json_encode(['ok' => true, 'note' => 'already_recorded']);
        exit;
    }
    $fp_id = attach_fingerprint($visit_id, $body['fp']);
    $pdo->commit();
} catch (\Throwable $e) {
    log_db_error('fingerprint write failed', $e);
    try {
        if ($pdo?->inTransaction()) $pdo->rollBack();
    } catch (\Throwable $rollback) {
        log_db_error('fingerprint rollback failed', $rollback);
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'err' => 'db']);
    exit;
}

echo json_encode(['ok' => true, 'fp_id' => $fp_id]);
fastcgi_finish_request_safe();

try {
    $st = $pdo->prepare("SELECT * FROM fingerprints WHERE id = ?");
    $st->execute([$fp_id]);
    $fp_row = $st->fetch();
    if ($fp_row) {
        $msg = format_fingerprint_followup($visit_id, $fp_row, all_request_headers());
        if ($msg !== '') tg_send($msg);
    }
} catch (\Throwable $e) {
    log_db_error('fingerprint follow-up failed', $e);
}
