<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/fingerprint.php';

header('Content-Type: application/json');
[$status, $response] = receive_fingerprint($_SERVER['REQUEST_METHOD'] ?? '', (int)($_SERVER['CONTENT_LENGTH'] ?? 0),
    static fn(int $limit): string => (string)file_get_contents('php://input', false, null, 0, $limit));
http_response_code($status);
echo json_encode($response);
if (isset($response['fp_id'])) {
    fastcgi_finish_request_safe();
    fingerprint_followup($response['fp_id'], 'tg_send');
}
