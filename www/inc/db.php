<?php
declare(strict_types=1);

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $cfg = $GLOBALS['CFG']['db'];
        $dsn = "mysql:host={$cfg['host']};dbname={$cfg['name']};charset=utf8mb4";
        $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function db_init_schema(): void {
    $sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS slugs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(32) NOT NULL UNIQUE,
    target_url TEXT NOT NULL,
    label VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP NULL DEFAULT NULL,
    enabled TINYINT(1) DEFAULT 1,
    visits_count INT UNSIGNED DEFAULT 0,
    INDEX idx_slug_enabled (slug, enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visits (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    kind ENUM('pixel','click') NOT NULL,
    slug VARCHAR(32) DEFAULT NULL,
    target_url TEXT DEFAULT NULL,
    ip VARBINARY(16) NOT NULL,
    ip_str VARCHAR(45) NOT NULL,
    forwarded_for VARCHAR(255) DEFAULT NULL,
    user_agent TEXT,
    accept_lang VARCHAR(255) DEFAULT NULL,
    referer TEXT,
    request_path VARCHAR(255) DEFAULT NULL,
    query_string VARCHAR(512) DEFAULT NULL,
    headers_json JSON,
    country_code CHAR(2) DEFAULT NULL,
    country_name VARCHAR(80) DEFAULT NULL,
    city VARCHAR(120) DEFAULT NULL,
    region VARCHAR(120) DEFAULT NULL,
    latitude DECIMAL(8,5) DEFAULT NULL,
    longitude DECIMAL(9,5) DEFAULT NULL,
    asn INT UNSIGNED DEFAULT NULL,
    asn_org VARCHAR(255) DEFAULT NULL,
    is_proxy TINYINT(1) DEFAULT 0,
    browser VARCHAR(40) DEFAULT NULL,
    browser_v VARCHAR(40) DEFAULT NULL,
    os VARCHAR(80) DEFAULT NULL,
    device VARCHAR(20) DEFAULT NULL,
    fingerprint_id BIGINT UNSIGNED DEFAULT NULL,
    note VARCHAR(255) DEFAULT NULL,
    INDEX idx_ts (ts),
    INDEX idx_slug (slug),
    INDEX idx_ip (ip),
    INDEX idx_country (country_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fingerprints (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    visit_id BIGINT UNSIGNED NOT NULL,
    canvas_hash CHAR(16) DEFAULT NULL,
    webgl_hash CHAR(16) DEFAULT NULL,
    audio_hash CHAR(16) DEFAULT NULL,
    timezone VARCHAR(64) DEFAULT NULL,
    timezone_offset INT DEFAULT NULL,
    screen_w INT DEFAULT NULL,
    screen_h INT DEFAULT NULL,
    avail_w INT DEFAULT NULL,
    avail_h INT DEFAULT NULL,
    color_depth INT DEFAULT NULL,
    pixel_ratio DECIMAL(5,2) DEFAULT NULL,
    cpu_cores INT DEFAULT NULL,
    memory_gb DECIMAL(4,1) DEFAULT NULL,
    platform VARCHAR(64) DEFAULT NULL,
    languages VARCHAR(255) DEFAULT NULL,
    webgl_vendor VARCHAR(120) DEFAULT NULL,
    webgl_renderer VARCHAR(255) DEFAULT NULL,
    fonts TEXT,
    touch_points INT DEFAULT NULL,
    cookies_enabled TINYINT(1) DEFAULT NULL,
    do_not_track VARCHAR(8) DEFAULT NULL,
    webrtc_local_ips VARCHAR(255) DEFAULT NULL,
    headless_score TINYINT DEFAULT NULL,
    headless_signals TEXT,
    raw_json JSON,
    received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_visit (visit_id),
    INDEX idx_canvas (canvas_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_fails (
    ip VARBINARY(16) NOT NULL PRIMARY KEY,
    n INT UNSIGNED NOT NULL,
    t INT UNSIGNED NOT NULL
) ENGINE=InnoDB;
SQL;
    $pdo = db();
    foreach (preg_split('/;\s*\n/', trim($sql)) as $stmt) {
        $stmt = trim($stmt);
        if ($stmt !== '') $pdo->exec($stmt);
    }
}

function find_slug(string $slug): ?array {
    $st = db()->prepare(
        "SELECT id, slug, target_url, label, enabled, expires_at
         FROM slugs WHERE slug = ? AND enabled = 1
           AND (expires_at IS NULL OR expires_at > NOW())"
    );
    $st->execute([$slug]);
    $row = $st->fetch();
    return $row ?: null;
}

function increment_slug_visits(int $id): void {
    db()->prepare("UPDATE slugs SET visits_count = visits_count + 1 WHERE id = ?")->execute([$id]);
}

function insert_visit(array $v): int {
    $cols = [
        'kind', 'slug', 'target_url', 'ip', 'ip_str', 'forwarded_for', 'user_agent',
        'accept_lang', 'referer', 'request_path', 'query_string', 'headers_json',
        'country_code', 'country_name', 'city', 'region', 'latitude', 'longitude',
        'asn', 'asn_org', 'is_proxy', 'browser', 'browser_v', 'os', 'device',
    ];
    $placeholders = implode(',', array_fill(0, count($cols), '?'));
    $sql = 'INSERT INTO visits (' . implode(',', $cols) . ") VALUES ($placeholders)";
    $st = db()->prepare($sql);
    $st->execute(array_map(fn($c) => $v[$c] ?? null, $cols));
    return (int)db()->lastInsertId();
}

function attach_fingerprint(int $visit_id, array $fp): int {
    // Hashes come from an unauthenticated POST: accept hex only (the admin
    // panel prints them) and cut to the CHAR(16) columns — the client sends
    // 32 chars, which strict-mode MariaDB rejects as "Data too long".
    $hex = fn($v) => is_string($v) && preg_match('~^[0-9a-f]{8,64}$~', $v) ? substr($v, 0, 16) : null;
    $cols = [
        'visit_id'         => $visit_id,
        'canvas_hash'      => $hex($fp['canvas']    ?? null),
        'webgl_hash'       => $hex($fp['webglHash'] ?? null),
        'audio_hash'       => $hex($fp['audio']     ?? null),
        'timezone'         => $fp['tz']          ?? null,
        'timezone_offset'  => $fp['tzOff']       ?? null,
        'screen_w'         => $fp['scr'][0]      ?? null,
        'screen_h'         => $fp['scr'][1]      ?? null,
        'avail_w'          => $fp['scr'][2]      ?? null,
        'avail_h'          => $fp['scr'][3]      ?? null,
        'color_depth'      => $fp['scr'][4]      ?? null,
        'pixel_ratio'      => $fp['dpr']         ?? null,
        'cpu_cores'        => $fp['cores']       ?? null,
        'memory_gb'        => $fp['mem']         ?? null,
        'platform'         => $fp['plat']        ?? null,
        'languages'        => isset($fp['langs']) ? substr(is_array($fp['langs']) ? implode(',', $fp['langs']) : (string)$fp['langs'], 0, 255) : null,
        'webgl_vendor'     => $fp['gpu'][0]      ?? null,
        'webgl_renderer'   => $fp['gpu'][1]      ?? null,
        'fonts'            => isset($fp['fonts']) ? (is_array($fp['fonts']) ? implode(',', $fp['fonts']) : (string)$fp['fonts']) : null,
        'touch_points'     => $fp['touch']       ?? null,
        'cookies_enabled'  => isset($fp['cookies']) ? (int)(bool)$fp['cookies'] : null,
        'do_not_track'     => isset($fp['dnt']) ? substr((string)$fp['dnt'], 0, 8) : null,
        'webrtc_local_ips' => isset($fp['rtc']) ? substr(is_array($fp['rtc']) ? implode(',', $fp['rtc']) : (string)$fp['rtc'], 0, 255) : null,
        'headless_score'   => $fp['hl']          ?? null,
        'headless_signals' => isset($fp['hlSig']) ? (is_array($fp['hlSig']) ? implode(',', $fp['hlSig']) : (string)$fp['hlSig']) : null,
        'raw_json'         => json_encode($fp, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
    $names = array_keys($cols);
    $sql = 'INSERT INTO fingerprints (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')';
    $st = db()->prepare($sql);
    $st->execute(array_values($cols));
    $fp_id = (int)db()->lastInsertId();
    db()->prepare("UPDATE visits SET fingerprint_id = ? WHERE id = ?")->execute([$fp_id, $visit_id]);
    return $fp_id;
}
