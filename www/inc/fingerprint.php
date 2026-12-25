<?php
declare(strict_types=1);

function receive_fingerprint(string $method, int $length, callable $read): array {
    if ($method !== 'POST') return [405, ['ok'=>false, 'err'=>'method']];
    if ($length > 65536) return [413, ['ok'=>false]];
    $raw = $read(65537);
    if (strlen($raw) > 65536) return [413, ['ok'=>false]];
    $body = json_decode($raw, true);
    if (!is_array($body) || empty($body['fp']) || !is_array($body['fp']) || json_encode($body) === false) {
        return [400, ['ok'=>false, 'err'=>'bad_body']];
    }
    $id = $body['v'] ?? null;
    if ((!is_int($id) && !is_string($id)) || !filter_var($id, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]])) {
        return [400, ['ok'=>false, 'err'=>'bad_body']];
    }
    $pdo = null;
    try {
        $pdo = db();
        return record_fingerprint($pdo, (int)$id, $body['fp']);
    } catch (Throwable $e) {
        log_db_error('fingerprint write failed', $e);
        try {
            if ($pdo?->inTransaction()) $pdo->rollBack();
        } catch (Throwable $rollback) {
            log_db_error('fingerprint rollback failed', $rollback);
        }
        return [500, ['ok'=>false, 'err'=>'db']];
    }
}

function record_fingerprint(PDO $pdo, int $id, array $fp): array {
    // Both deletion and a second submission must wait for this visit lock.
    $pdo->beginTransaction();
    $st = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, ts, NOW()) AS age, fingerprint_id
                         FROM visits WHERE id = ? AND kind = 'click' FOR UPDATE");
    $st->execute([$id]);
    $visit = $st->fetch();
    if (!$visit || (int)$visit['age'] > 300 || $visit['fingerprint_id'] !== null) {
        $pdo->rollBack();
        if (!$visit) return [404, ['ok'=>false]];
        if ((int)$visit['age'] > 300) return [409, ['ok'=>false, 'err'=>'expired']];
        return [200, ['ok'=>true, 'note'=>'already_recorded']];
    }
    $fpId = attach_fingerprint($id, $fp, $pdo);
    $pdo->commit();
    return [200, ['ok'=>true, 'fp_id'=>$fpId]];
}

function fingerprint_followup(int $fpId, callable $send): void {
    try {
        $st = db()->prepare("SELECT * FROM fingerprints WHERE id = ?");
        $st->execute([$fpId]);
        $row = $st->fetch();
        if (!$row) return;
        $msg = format_fingerprint_followup((int)$row['visit_id'], $row, all_request_headers());
        if ($msg !== '') $send($msg);
    } catch (Throwable $e) {
        log_db_error('fingerprint follow-up failed', $e);
    }
}
