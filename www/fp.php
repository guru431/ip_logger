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

$visit_id = (int)$body['v'];
if ($visit_id <= 0) { http_response_code(400); echo '{"ok":false}'; exit; }

// Compute the visit age inside MySQL (ts vs NOW() in the same session tz) so the
// 300 s window does not depend on PHP's date_default_timezone_set matching the
// MySQL session timezone — a mismatch would shift the window and silently expire
// or accept every POST.
$st = db()->prepare("SELECT id, TIMESTAMPDIFF(SECOND, ts, NOW()) AS age, fingerprint_id FROM visits WHERE id = ? AND kind = 'click'");
$st->execute([$visit_id]);
$visit = $st->fetch();
if (!$visit) { http_response_code(404); echo '{"ok":false}'; exit; }

if ((int)$visit['age'] > 300) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'err' => 'expired']);
    exit;
}

// Atomically claim the visit under a row lock so that concurrent or retried
// POSTs for the same visit_id cannot both pass the guard, both INSERT a
// fingerprint and both send a Telegram follow-up. Only the request that wins
// the lock (and finds fingerprint_id still NULL) proceeds past the commit.
$pdo = db();
$pdo->beginTransaction();
try {
    $st = $pdo->prepare("SELECT fingerprint_id FROM visits WHERE id = ? FOR UPDATE");
    $st->execute([$visit_id]);
    if (!empty($st->fetchColumn())) {
        $pdo->commit();
        echo json_encode(['ok' => true, 'note' => 'already_recorded']);
        exit;
    }
    $fp_id = attach_fingerprint($visit_id, $body['fp']);
    $pdo->commit();
} catch (\Throwable $e) {
    log_db_error('fingerprint write failed', $e);
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['ok' => false, 'err' => 'db']);
    exit;
}

$st = db()->prepare("SELECT * FROM fingerprints WHERE id = ?");
$st->execute([$fp_id]);
$fp_row = $st->fetch();
$msg = format_fingerprint_followup($visit_id, $fp_row ?: [], all_request_headers());
if ($msg !== '') tg_send($msg);

echo json_encode(['ok' => true, 'fp_id' => $fp_id]);
