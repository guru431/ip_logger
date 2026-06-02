<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'err' => 'method']);
    exit;
}

$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 65536) { http_response_code(413); echo '{"ok":false}'; exit; }

$body = json_decode($raw, true);
if (!is_array($body) || empty($body['v']) || empty($body['fp']) || !is_array($body['fp'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'err' => 'bad_body']);
    exit;
}

$visit_id = (int)$body['v'];
if ($visit_id <= 0) { http_response_code(400); echo '{"ok":false}'; exit; }

$st = db()->prepare("SELECT id, ts, fingerprint_id FROM visits WHERE id = ? AND kind = 'click'");
$st->execute([$visit_id]);
$visit = $st->fetch();
if (!$visit) { http_response_code(404); echo '{"ok":false}'; exit; }

if (strtotime((string)$visit['ts']) < time() - 300) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'err' => 'expired']);
    exit;
}

if (!empty($visit['fingerprint_id'])) {
    echo json_encode(['ok' => true, 'note' => 'already_recorded']);
    exit;
}

$fp_id = attach_fingerprint($visit_id, $body['fp']);

$st = db()->prepare("SELECT * FROM fingerprints WHERE id = ?");
$st->execute([$fp_id]);
$fp_row = $st->fetch();
$msg = format_fingerprint_followup($visit_id, $fp_row ?: [], all_request_headers());
if ($msg !== '') tg_send($msg);

echo json_encode(['ok' => true, 'fp_id' => $fp_id]);
