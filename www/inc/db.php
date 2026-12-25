<?php
declare(strict_types=1);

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
    UNIQUE KEY uq_fp_visit (visit_id),
    CONSTRAINT fk_fp_visit FOREIGN KEY (visit_id) REFERENCES visits(id) ON DELETE CASCADE,
    INDEX idx_canvas (canvas_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_fails (
    ip VARBINARY(16) NOT NULL PRIMARY KEY,
    n INT UNSIGNED NOT NULL,
    t INT UNSIGNED NOT NULL,
    INDEX idx_t (t)
) ENGINE=InnoDB;
SQL;
    $pdo = db();
    foreach (preg_split('/;\s*\n/', trim($sql)) as $stmt) {
        $stmt = trim($stmt);
        if ($stmt !== '') $pdo->exec($stmt);
    }
    $columns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'slugs'")->fetchAll(PDO::FETCH_COLUMN);
    if (array_diff(['public_title', 'public_description'], $columns)) {
        $pdo->exec('ALTER TABLE slugs ADD COLUMN IF NOT EXISTS public_title VARCHAR(120) DEFAULT NULL, ADD COLUMN IF NOT EXISTS public_description VARCHAR(300) DEFAULT NULL');
    }
    if (!$pdo->query("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'login_fails' AND INDEX_NAME = 'idx_t'")->fetchColumn()) {
        $pdo->exec('ALTER TABLE login_fails ADD INDEX IF NOT EXISTS idx_t (t)');
    }
    $constraints = $pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fingerprints'")->fetchAll(PDO::FETCH_COLUMN);
    $changes = [];
    if (!in_array('uq_fp_visit', $constraints, true)) $changes[] = 'ADD UNIQUE KEY uq_fp_visit (visit_id)';
    if (!in_array('fk_fp_visit', $constraints, true)) {
        $changes[] = 'ADD CONSTRAINT fk_fp_visit FOREIGN KEY (visit_id) REFERENCES visits(id) ON DELETE CASCADE';
    }
    if ($changes) {
        // Never silently discard historical records during an unattended upgrade.
        if ($pdo->query('SELECT 1 FROM fingerprints GROUP BY visit_id HAVING COUNT(*) > 1 LIMIT 1')->fetchColumn()
            || $pdo->query('SELECT 1 FROM fingerprints f LEFT JOIN visits v ON v.id = f.visit_id WHERE v.id IS NULL LIMIT 1')->fetchColumn()) {
            throw new RuntimeException('Duplicate or orphaned fingerprints require review', 1001);
        }
        $changes[] = 'DROP INDEX IF EXISTS idx_visit';
        $pdo->exec('ALTER TABLE fingerprints ' . implode(', ', $changes));
    }
    redact_stored_urls($pdo);
}

function redact_stored_urls(PDO $pdo): void {
    // Catch up existing analytics rows in bounded batches. New visits are
    // already redacted. Leave the actual redirect targets in slugs untouched.
    $last = $pdo->query('SELECT MAX(id) FROM visits')->fetchColumn();
    if ($last === null) return;
    $read = $pdo->prepare("SELECT id, target_url, referer, query_string, headers_json
        FROM visits WHERE id > ? AND id <= ? AND (target_url REGEXP '[@?#]' OR referer REGEXP '[@?#]'
        OR query_string LIKE '%=%' OR LOWER(headers_json) REGEXP 'referer|token|key|secret|pass|pwd|auth|sess|sig|credential|jwt|bearer|cookie')
        ORDER BY id LIMIT 500");
    $update = $pdo->prepare('UPDATE visits SET target_url = ?, referer = ?, query_string = ?, headers_json = ? WHERE id = ?');
    $after = 0;
    do {
        $read->execute([$after, $last]);
        $rows = $read->fetchAll();
        foreach ($rows as $row) {
            $after = $row['id'];
            $target = redact_url($row['target_url']);
            $referer = redact_url($row['referer']);
            $query = redact_query($row['query_string']);
            if ($query !== null) $query = mb_substr($query, 0, 512, 'UTF-8');
            $json = $row['headers_json'];
            $headers = json_decode((string)$json, true);
            if (is_array($headers) && ($clean = redact_headers($headers)) !== $headers) {
                $json = json_encode((object)$clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            if ($target !== $row['target_url'] || $referer !== $row['referer'] || $query !== $row['query_string'] || $json !== $row['headers_json']) {
                // Replacing many short values with REDACTED can expand a full TEXT.
                $update->execute([$target === null ? null : mb_strcut($target, 0, 65535, 'UTF-8'),
                    $referer === null ? null : mb_strcut($referer, 0, 65535, 'UTF-8'), $query, $json, $after]);
            }
        }
    } while (count($rows) === 500);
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

function slug_has_cycle(string $slug, string $target, bool $activeOnly = false): bool {
    $base = $GLOBALS['CFG']['site']['base'];
    // At creation include inactive links. At runtime stop at the same 404 as inspection.
    return target_has_cycle($slug, $target, $base, static function (string $next) use ($activeOnly): ?string {
        static $st = null;
        $st ??= db()->prepare('SELECT target_url FROM slugs WHERE slug = ?'
            . ($activeOnly ? ' AND enabled = 1 AND (expires_at IS NULL OR expires_at > NOW())' : ''));
        $st->execute([$next]);
        $target = $st->fetchColumn();
        $st->closeCursor();
        return $target === false ? null : $target;
    });
}

function create_slug(string $slug, string $target, string $label, string $title, string $description): bool {
    $pdo = db();
    // Serialize graph validation and publication across administrator sessions.
    $name = 'iplog:slugs:' . substr(hash('sha256', $GLOBALS['CFG']['db']['name']), 0, 48);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
    $lock->execute([$name]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('slug graph lock unavailable');
    try {
        if (slug_has_cycle($slug, $target)) return false;
        $pdo->prepare('INSERT INTO slugs (slug, target_url, label, public_title, public_description) VALUES (?,?,?,?,?)')
            ->execute([$slug, $target, $label !== '' ? $label : null, $title !== '' ? $title : null,
                $description !== '' ? $description : null]);
        return true;
    } finally {
        $pdo->prepare('DO RELEASE_LOCK(?)')->execute([$name]);
    }
}

function change_slug(int $id, ?int $enabled): array {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT slug, enabled FROM slugs WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) {
            $result = 'missing';
        } elseif ($enabled === null) {
            $st = $pdo->prepare('DELETE FROM slugs WHERE id = ?');
            $st->execute([$id]);
            if ($st->rowCount() !== 1) throw new RuntimeException('slug was not deleted');
            $result = 'deleted';
        } elseif ($row['enabled'] !== null && (int)$row['enabled'] === $enabled) {
            $result = 'unchanged';
        } else {
            $pdo->prepare('UPDATE slugs SET enabled = ? WHERE id = ?')->execute([$enabled, $id]);
            $result = 'updated';
        }
        $pdo->commit();
        return [$result, $row['slug'] ?? null];
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}

function visit_journal(array $filters, int $days): array {
    $pdo = db();
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $pdo->beginTransaction();
    try {
        $now = new DateTimeImmutable($pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn(), new DateTimeZone('UTC'));
        $today = $now->setTimezone(new DateTimeZone(date_default_timezone_get()))->setTime(0, 0)
            ->setTimezone($now->getTimezone())->format('Y-m-d H:i:s');
        $where = ['1=1'];
        $args = [];
        foreach (['kind', 'slug', 'country_code', 'ip'] as $column) {
            if (!isset($filters[$column])) continue;
            if ($column === 'ip' && $filters[$column] === false) {
                $where[] = '0=1';
                continue;
            }
            if ($column === 'ip' && strlen($filters['ip']) === 4) {
                // Include historical rows written in IPv4-mapped IPv6 form.
                $where[] = 'v.ip IN (?, ?)';
                $args[] = str_repeat("\0", 10) . "\xff\xff" . $filters['ip'];
            } else {
                $where[] = "v.$column = ?";
            }
            $args[] = $filters[$column];
        }
        if ($days > 0) {
            $where[] = 'v.ts >= ?';
            $args[] = $now->sub(new DateInterval("P{$days}D"))->format('Y-m-d H:i:s');
        }
        $where = implode(' AND ', $where);
        $st = $pdo->prepare("SELECT v.*, f.canvas_hash, f.webgl_renderer, f.timezone, f.headless_score, f.screen_w, f.screen_h, f.platform
            FROM visits v LEFT JOIN fingerprints f ON f.id = v.fingerprint_id
            WHERE $where ORDER BY v.ts DESC, v.id DESC LIMIT 500");
        $st->execute($args);
        $rows = $st->fetchAll();

        $st = $pdo->prepare("SELECT COUNT(*) FROM visits v WHERE $where");
        $st->execute($args);
        $matched = (int)$st->fetchColumn();
        $st = $pdo->prepare('SELECT COUNT(*) AS total, COUNT(CASE WHEN ts >= ? THEN 1 END) AS today FROM visits');
        $st->execute([$today]);
        $totals = $st->fetch();
        $pdo->commit();
        return [$rows, $matched, (int)$totals['total'], (int)$totals['today']];
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}

function save_visit_note(int $id, mixed $note): void {
    if (!is_string($note) || !mb_check_encoding($note, 'UTF-8') || mb_strlen($note, 'UTF-8') > 255) {
        throw new InvalidArgumentException('Use up to 255 valid UTF-8 characters for the note.');
    }
    $note = trim($note);
    db()->prepare('UPDATE visits SET note = ? WHERE id = ?')->execute([$note === '' ? null : $note, $id]);
}

function delete_visit(int $id): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id FROM visits WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        if ($st->fetchColumn() === false) return false;
        $pdo->prepare('DELETE FROM fingerprints WHERE visit_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM visits WHERE id = ?')->execute([$id]);
        $pdo->commit();
        return true;
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}

function increment_slug_visits(int $id): void {
    db()->prepare("UPDATE slugs SET visits_count = visits_count + 1 WHERE id = ?")->execute([$id]);
}

function insert_visit(array $v): int {
    // Repair textual request fields before truncation. The packed IP is binary.
    static $maxlen = ['forwarded_for' => 255, 'accept_lang' => 255, 'request_path' => 255, 'query_string' => 512];
    foreach (['forwarded_for', 'user_agent', 'accept_lang', 'referer', 'target_url', 'request_path', 'query_string'] as $column) {
        if (!isset($v[$column])) continue;
        $value = mb_scrub($v[$column], 'UTF-8');
        $v[$column] = isset($maxlen[$column]) ? mb_substr($value, 0, $maxlen[$column], 'UTF-8')
            : mb_strcut($value, 0, 65535, 'UTF-8');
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

function attach_fingerprint(int $visit_id, array $fp, ?PDO $pdo = null): int {
    $pdo ??= db();
    $raw_json = json_encode($fp, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    // Hashes come from an unauthenticated POST: accept hex only (the admin
    // panel prints them) and cut to the CHAR(16) columns — the client sends
    // 32 chars, which strict-mode MariaDB rejects as "Data too long".
    $hex = fn($v) => is_string($v) && preg_match('~\A[0-9a-f]{8,64}\z~', $v) ? substr($v, 0, 16) : null;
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
    $text = fn($v) => is_scalar($v) ? mb_scrub((string)$v, 'UTF-8') : '';
    $list = fn($v) => mb_strcut(is_array($v) ? implode(',', array_map($text, array_filter($v, 'is_scalar'))) : $text($v), 0, 65535, 'UTF-8');
    $I32 = 2147483647;
    $scr = (isset($fp['scr']) && is_array($fp['scr'])) ? $fp['scr'] : [];
    $gpu = is_array($fp['gpu'] ?? null) ? $fp['gpu'] : [];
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
        'webgl_vendor'     => isset($gpu[0]) ? mb_substr($text($gpu[0]), 0, 120, 'UTF-8') : null,
        'webgl_renderer'   => isset($gpu[1]) ? mb_substr($text($gpu[1]), 0, 255, 'UTF-8') : null,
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
    $st = $pdo->prepare($sql);
    $st->execute(array_values($cols));
    $fp_id = (int)$pdo->lastInsertId();
    $st = $pdo->prepare("UPDATE visits SET fingerprint_id = ? WHERE id = ?");
    $st->execute([$fp_id, $visit_id]);
    if ($st->rowCount() !== 1) throw new RuntimeException('fingerprint was not linked to its visit');
    return $fp_id;
}
