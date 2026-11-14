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
    public_title VARCHAR(120) DEFAULT NULL,
    public_description VARCHAR(300) DEFAULT NULL,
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
    // Idempotent migration for hosts installed before public link previews.
    $pdo->exec('ALTER TABLE slugs ADD COLUMN IF NOT EXISTS public_title VARCHAR(120) DEFAULT NULL, ADD COLUMN IF NOT EXISTS public_description VARCHAR(300) DEFAULT NULL');
}

function find_slug(string $slug): ?array {
    $st = db()->prepare(
        "SELECT id, slug, target_url, label, public_title, public_description, enabled, expires_at
         FROM slugs WHERE slug = ? AND enabled = 1
           AND (expires_at IS NULL OR expires_at > NOW())"
    );
    $st->execute([$slug]);
    $row = $st->fetch();
    return $row ?: null;
}

function slug_has_cycle(string $slug, string $target): bool {
    $base = $GLOBALS['CFG']['site']['base'];
    if (local_target_slug($target, $base) === null) return false;
    // Include disabled/expired links: re-enabling one must not create a cycle.
    $rows = db()->query('SELECT slug, target_url FROM slugs')->fetchAll();
    return slug_target_cycles($slug, $target, $base, $rows);
}

function increment_slug_visits(int $id): void {
    db()->prepare("UPDATE slugs SET visits_count = visits_count + 1 WHERE id = ?")->execute([$id]);
}

function insert_visit(array $v): int {
    // Length-limited VARCHAR columns fed from attacker-controlled headers and
    // the query string. Strict-mode MariaDB rejects over-long values with
    // "Data too long" (→ uncaught PDOException → HTTP 500, so a legit click
    // with long UTM params loses its redirect), so cut to the schema sizes.
    // UA-derived browser_v / os are already cut by parse_ua().
    static $maxlen = ['forwarded_for' => 255, 'accept_lang' => 255, 'request_path' => 255, 'query_string' => 512];
    foreach ($maxlen as $c => $n) {
        if (isset($v[$c]) && is_string($v[$c]) && mb_strlen($v[$c], 'UTF-8') > $n) {
            $v[$c] = mb_substr($v[$c], 0, $n, 'UTF-8');
        }
    }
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
    $raw_json = json_encode($fp, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    // Hashes come from an unauthenticated POST: accept hex only (the admin
    // panel prints them) and cut to the CHAR(16) columns — the client sends
    // 32 chars, which strict-mode MariaDB rejects as "Data too long".
    $hex = fn($v) => is_string($v) && preg_match('~^[0-9a-f]{8,64}$~', $v) ? substr($v, 0, 16) : null;
    // Numeric fields come from the same unauthenticated POST and feed INT/DECIMAL
    // columns. A non-numeric value ("Incorrect integer value") or one past the
    // column range ("Out of range") makes strict-mode MariaDB abort the whole
    // INSERT — fingerprint and Telegram follow-up lost, client gets 500. Coerce
    // to null when non-numeric or below the field minimum; cap overflow at the
    // column maximum without turning invalid negative measurements into zero.
    $int = function ($v, int $min, int $max) {
        if (!is_numeric($v) || !is_finite((float)$v)) return null;
        $n = (float)$v;
        return $n < $min ? null : ($n > $max ? $max : (int)$n);
    };
    $dec = function ($v, float $max) {
        if (!is_numeric($v) || !is_finite((float)$v) || (float)$v < 0) return null;
        return min((float)$v, $max);
    };
    // Ignore structured list entries instead of warning/aborting the entire
    // fingerprint. Older clients may also send these fields as plain strings.
    $text = fn($v) => is_scalar($v) ? (string)$v : '';
    $list = fn($v) => is_array($v) ? implode(',', array_map($text, array_filter($v, 'is_scalar'))) : $text($v);
    $I32 = 2147483647;
    $scr = (isset($fp['scr']) && is_array($fp['scr'])) ? $fp['scr'] : [];
    $cols = [
        'visit_id'         => $visit_id,
        'canvas_hash'      => $hex($fp['canvas']    ?? null),
        'webgl_hash'       => $hex($fp['webglHash'] ?? null),
        'audio_hash'       => $hex($fp['audio']     ?? null),
        'timezone'         => isset($fp['tz']) ? mb_substr($text($fp['tz']), 0, 64, 'UTF-8') : null,
        'timezone_offset'  => $int($fp['tzOff'] ?? null, -$I32, $I32),
        'screen_w'         => $int($scr[0] ?? null, 0, $I32),
        'screen_h'         => $int($scr[1] ?? null, 0, $I32),
        'avail_w'          => $int($scr[2] ?? null, 0, $I32),
        'avail_h'          => $int($scr[3] ?? null, 0, $I32),
        'color_depth'      => $int($scr[4] ?? null, 0, $I32),
        'pixel_ratio'      => $dec($fp['dpr'] ?? null, 999.99),
        'cpu_cores'        => $int($fp['cores'] ?? null, 0, $I32),
        'memory_gb'        => $dec($fp['mem'] ?? null, 999.9),
        'platform'         => isset($fp['plat']) ? mb_substr($text($fp['plat']), 0, 64, 'UTF-8') : null,
        'languages'        => isset($fp['langs']) ? mb_substr($list($fp['langs']), 0, 255, 'UTF-8') : null,
        'webgl_vendor'     => isset($fp['gpu'][0]) ? mb_substr($text($fp['gpu'][0]), 0, 120, 'UTF-8') : null,
        'webgl_renderer'   => isset($fp['gpu'][1]) ? mb_substr($text($fp['gpu'][1]), 0, 255, 'UTF-8') : null,
        'fonts'            => isset($fp['fonts']) ? $list($fp['fonts']) : null,
        'touch_points'     => $int($fp['touch'] ?? null, 0, $I32),
        'cookies_enabled'  => isset($fp['cookies']) ? (int)(bool)$fp['cookies'] : null,
        'do_not_track'     => isset($fp['dnt']) ? mb_substr($text($fp['dnt']), 0, 8, 'UTF-8') : null,
        'headless_score'   => $int($fp['hl'] ?? null, 0, 127),
        'headless_signals' => isset($fp['hlSig']) ? $list($fp['hlSig']) : null,
        'raw_json'         => $raw_json,
    ];
    $names = array_keys($cols);
    $sql = 'INSERT INTO fingerprints (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')';
    $st = db()->prepare($sql);
    $st->execute(array_values($cols));
    $fp_id = (int)db()->lastInsertId();
    db()->prepare("UPDATE visits SET fingerprint_id = ? WHERE id = ?")->execute([$fp_id, $visit_id]);
    return $fp_id;
}
