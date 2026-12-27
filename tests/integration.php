<?php
// Manual integration against an isolated local MariaDB on port 33999.
// Creates and drops only a fresh iplog_test_* database; never loads config.php.
declare(strict_types=1);
ob_start();
require dirname(__DIR__) . '/www/inc/util.php';
require dirname(__DIR__) . '/www/inc/connection.php';
require dirname(__DIR__) . '/www/inc/db.php';
require dirname(__DIR__) . '/www/inc/admin.php';
require dirname(__DIR__) . '/www/inc/fingerprint.php';
require dirname(__DIR__) . '/www/inc/public.php';
require dirname(__DIR__) . '/www/inc/slug_form.php';
require dirname(__DIR__) . '/www/inc/geo.php';
require dirname(__DIR__) . '/www/vendor/autoload.php';

function ensure(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException($name);
    echo "  ok   $name\n";
}

class ObservedStatement extends PDOStatement {
    protected function __construct(private Closure $onExecute) {}

    public function execute(?array $params = null): bool {
        ($this->onExecute)($this->queryString, $params);
        return parent::execute($params);
    }
}

function configure(string $name): void {
    $GLOBALS['CFG'] = ['db'=>['host'=>'127.0.0.1;port=33999', 'name'=>$name, 'user'=>'root', 'pass'=>''],
        'site'=>['base'=>'https://links.example.com'], 'admin'=>['pass_hash'=>'fixture-hash'],
        'geo'=>['city'=>__DIR__.'/fixtures/city.mmdb', 'asn'=>__DIR__.'/fixtures/asn.mmdb']];
    $_SERVER['REMOTE_ADDR'] = '2001:db8::1';
    $_SERVER['REQUEST_TIME'] = 1800000000;
}

function submit_fp(int $id): array {
    $request = json_encode(['v'=>$id,'fp'=>['cores'=>4]]);
    return receive_fingerprint('POST', strlen($request), fn()=>$request);
}

if (($argv[1] ?? '') === '--worker') {
    if (!preg_match('/\Aiplog_test_[0-9a-f]{12}\z/', $argv[2])) exit(2);
    configure($argv[2]);
    $pdo = db();
    $pdo->exec('SET timestamp = ' . (int)$argv[3]);
    $task = $argv[4];
    if ($task === 'create') {
        echo create_slug($argv[5], 'https://links.example.com/' . $argv[6], '', '', '') ? 'created' : 'cycle';
        exit;
    }
    $gate = 'iplog:test:' . $argv[2];
    if ((int)$pdo->query("SELECT GET_LOCK('$gate', 5)")->fetchColumn() !== 1) exit(3);
    $pdo->exec("DO RELEASE_LOCK('$gate')");
    if ($task === 'fp') {
        [$code,$body] = submit_fp((int)$argv[5]);
        echo $body['note'] ?? (isset($body['fp_id']) ? 'recorded' : "http$code");
    } elseif ($task === 'delete') {
        echo delete_visit((int)$argv[5]) ? 'deleted' : 'missing';
    } elseif ($task === 'login') {
        $_SERVER['REMOTE_ADDR'] = $argv[5];
        echo login_attempt_allowed($last) ? ($last ? 'threshold' : 'allowed') : 'blocked';
    } elseif ($task === 'reset') {
        login_fails_reset();
        echo 'reset';
    } else exit(4);
    exit;
}

function with_test_database(PDO $server, string $name, callable $test): void {
    $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = null;
    try {
        $test($pdo);
    } finally {
        try {
            if ($pdo?->inTransaction()) $pdo->rollBack();
        } finally {
            $server->exec("DROP DATABASE `$name`");
        }
    }
}

function simultaneous(PDO $server, string $name, array $tasks): array {
    $lock = $tasks[0][0] === 'create' ? 'iplog:slugs:' . substr(hash('sha256', $name), 0, 48) : 'iplog:test:' . $name;
    if ((int)$server->query("SELECT GET_LOCK('$lock', 5)")->fetchColumn() !== 1) throw new RuntimeException('No test lock');
    $workers = [];
    $ready = false;
    try {
        $ts = db()->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        foreach ($tasks as $task) {
            $process = proc_open([PHP_BINARY, '-d', 'max_execution_time=20', __FILE__, '--worker', $name, (string)$ts, ...$task],
                [1=>['pipe', 'w'], 2=>['redirect', 1]], $pipes);
            if (!is_resource($process)) throw new RuntimeException('Could not start worker');
            $workers[] = [$process, $pipes[1]];
        }
        $deadline = hrtime(true) + 3500000000;
        do {
            $count = $server->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE DB = '$name' AND STATE = 'User lock'")->fetchColumn();
            if ((int)$count === count($tasks)) { $ready = true; break; }
            usleep(10000);
        } while (hrtime(true) < $deadline);
    } finally {
        $server->exec("DO RELEASE_LOCK('$lock')");
    }
    $results = [];
    foreach ($workers as [$process, $pipe]) {
        $results[] = stream_get_contents($pipe);
        fclose($pipe);
        if (proc_close($process) !== 0) throw new RuntimeException('Failed worker: ' . end($results));
    }
    if (!$ready) throw new RuntimeException('Workers did not reach the lock barrier');
    sort($results);
    return $results;
}

$name = 'iplog_test_' . bin2hex(random_bytes(6));
$server = new PDO('mysql:host=127.0.0.1;port=33999;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$failedName = 'iplog_test_' . bin2hex(random_bytes(6));
try {
    with_test_database($server, $failedName, static function (&$pdo) use ($failedName): void {
        new PDO("mysql:host=127.0.0.1;port=33999;dbname={$failedName}_absent", 'root', '');
    });
    throw new RuntimeException('Expected fixture connection failure');
} catch (PDOException $e) {
    if (($e->errorInfo[1] ?? null) !== 1049) throw $e;
}
$exists = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
$exists->execute([$failedName]);
ensure((int)$exists->fetchColumn() === 0, 'fixture database is removed after connection failure');

with_test_database($server, $name, static function (&$pdo) use ($server, $name): void {
    configure($name);
    $pdo = db();
    $pdo->exec("SET sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    date_default_timezone_set('Europe/Moscow');
    $clock = new DateTimeImmutable('2026-12-12 00:15:00 Europe/Moscow');
    $pdo->exec('SET timestamp = ' . $clock->getTimestamp());
    // Model the old installation, then exercise the production migration twice.
    db()->exec('CREATE TABLE slugs (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(32) UNIQUE NOT NULL, target_url TEXT NOT NULL, label VARCHAR(255), enabled TINYINT DEFAULT 1, expires_at TIMESTAMP NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, visits_count INT DEFAULT 0) COLLATE=utf8mb4_unicode_ci');
    db()->exec("INSERT INTO slugs (slug,target_url,label) VALUES ('old','https://example.com','internal label')");
    db_init_schema();
    db_init_schema();
    $pdo->exec('ALTER TABLE fingerprints DROP FOREIGN KEY fk_fp_visit, DROP INDEX uq_fp_visit, ADD INDEX idx_visit (visit_id)');
    $pdo->exec('ALTER TABLE login_fails DROP INDEX idx_t');
    $pdo->exec('INSERT INTO fingerprints (visit_id) VALUES (999), (999)');
    try {
        db_init_schema();
        throw new RuntimeException('Invalid history accepted');
    } catch (RuntimeException $e) {
        ensure($e->getCode() === 1001 && (int)$pdo->query('SELECT COUNT(*) FROM fingerprints')->fetchColumn() === 2,
            'migration stops without deleting ambiguous history');
    }
    $pdo->exec('DELETE FROM fingerprints WHERE visit_id = 999');
    db_init_schema();
    db_init_schema();
    ensure($pdo->query("SHOW INDEX FROM login_fails WHERE Key_name='idx_t'")->fetchColumn() !== false
        && !$pdo->query("SHOW INDEX FROM fingerprints WHERE Key_name='idx_visit'")->fetchColumn(),
        'legacy table indexes upgraded without redundant visit index');
    $old = find_slug('OLD');
    ensure($old && $old['label'] === 'internal label' && $old['public_title'] === null, 'schema upgrade is idempotent and keeps existing slugs');
    db()->prepare('INSERT INTO slugs (slug,target_url,public_title,public_description) VALUES (?,?,?,?)')
        ->execute(['preview','https://example.com','Public "name" <test>','Public & description']);
    ensure(find_slug('preview')['public_description'] === 'Public & description', 'public metadata survives database round trip');
    db()->exec("INSERT INTO slugs (slug,target_url,enabled) VALUES ('middle','https://links.example.com/LOOP',0)");
    ensure(slug_has_cycle('loop','https://links.example.com/MIDDLE'), 'cycle detection includes disabled links and database case rules');
    $pdo->exec("INSERT INTO slugs (slug,target_url,expires_at) VALUES ('expired','https://links.example.com/LOOP',NOW())");
    ensure(find_slug('middle') === null && find_slug('expired') === null
        && !slug_has_cycle('loop','https://links.example.com/MIDDLE', true)
        && !slug_has_cycle('loop','https://links.example.com/expired', true)
        && slug_has_cycle('loop','https://links.example.com/expired'), 'active route stops at disabled and expired slugs');
    increment_slug_visits((int)$old['id']);
    ensure((int)$pdo->query("SELECT visits_count FROM slugs WHERE slug='old'")->fetchColumn() === 1,
        'only the requested counter increments');
    $_COOKIE[MUTE_COOKIE] = mute_token($_SERVER['REQUEST_TIME']+3600);
    ob_start();
    handle_click('old', 'test');
    $muted = ob_get_clean();
    ob_start();
    handle_pixel('index.php', 'test');
    $mutedGif = ob_get_clean();
    unset($_COOKIE[MUTE_COOKIE]);
    ensure($mutedGif === transparent_gif() && str_contains($muted, 'Continue to example.com') && !str_contains($muted, 'const VID')
        && (int)$pdo->query('SELECT COUNT(*) FROM visits')->fetchColumn() === 0
        && (int)$pdo->query("SELECT visits_count FROM slugs WHERE slug='old'")->fetchColumn() === 1,
        'muted browser receives the destination and pixel without visits, collection or counter changes');
    ensure(!slug_has_cycle('new','https://links.example.com/old'), 'acyclic local redirect chains remain allowed');
    ensure(simultaneous($server, $name, [['create','one','two'], ['create','two','one']]) === ['created','cycle'],
        'concurrent administrators cannot save mutual links');
    ensure((int)$pdo->query("SELECT COUNT(*) FROM slugs WHERE slug IN ('one', 'two')")->fetchColumn() === 1,
        'only one mutual link persisted in the database');
    $base = $GLOBALS['CFG']['site']['base'];
    ensure(create_slug('Chain1', "$base/%43HAIN2/", '', '', '') && create_slug('cHaIn2', "$base/chain3", '', '', '')
        && create_slug('CHAIN3', 'https://destination.example', '', 'Public title', 'Public description'),
        'mixed-case, encoded and trailing-slash routes can lead to a finite chain');
    $lookups = [];
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ObservedStatement::class, [static function (string $sql, ?array $args) use (&$lookups): void {
        $lookups[] = [$sql, $args];
    }]]);
    try {
        $cycle = slug_has_cycle('Chain1', "$base/%43HAIN2/");
    } finally {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
    }
    ensure(!$cycle && $lookups === [['SELECT target_url FROM slugs WHERE slug = ?', ['chain2']],
        ['SELECT target_url FROM slugs WHERE slug = ?', ['chain3']]], 'cycle check reads only the links on the requested path');
    $rows = $pdo->query('SELECT *, 0 AS expired FROM slugs')->fetchAll();
    ensure(find_slug(request_slug('/%43hain2/'))['slug'] === 'cHaIn2'
        && inspect_slug('chain1', $base, $rows) === [['Chain1', 'cHaIn2', 'CHAIN3'], 'external destination', [], []]
        && inspect_slug('chain3', $base, $rows) === [['CHAIN3'], 'external destination', ['cHaIn2'], ['Chain1']]
        && (int)$pdo->query('SELECT COUNT(*) FROM visits')->fetchColumn() === 0,
        'route lookup and inspection ignore case and return stored spelling without generating visits');
    $chain3 = (int)find_slug('chain3')['id'];
    ensure(change_slug($chain3, 0) === ['updated', 'CHAIN3'] && change_slug($chain3, 0) === ['unchanged','CHAIN3']
        && change_slug($chain3, null) === ['deleted','CHAIN3'] && change_slug($chain3, 1) === ['missing',null]
        && change_slug($chain3, null) === ['missing',null], 'mutations report the original slug and distinguish stale links');
    try {
        db()->exec("INSERT INTO slugs (slug,target_url) VALUES ('OLD','https://duplicate.example')");
        throw new RuntimeException('duplicate accepted');
    } catch (PDOException $e) {
        ensure(($e->errorInfo[1] ?? null) === 1062, 'duplicate slug uses the driver code handled by admin UI');
    }
    // More than the display cap: all counts come from the production renderer.
    $visit = ['kind'=>'click','slug'=>'old','target_url'=>'https://example.com','ip'=>inet_pton('203.0.113.7'),'ip_str'=>'203.0.113.7'];
    db()->beginTransaction();
    for ($i=0; $i<650; $i++) insert_visit($visit);
    for ($i=0; $i<21; $i++) insert_visit(['slug'=>'preview'] + $visit);
    db()->commit();
    $_GET = ['slug'=>'/OLD','days'=>''];
    ob_start();
    require dirname(__DIR__) . '/www/inc/journal.php';
    $html = ob_get_clean();
    ensure(str_contains($html, 'matched: <b>650</b>') && str_contains($html, 'shown: <b>500</b>')
        && str_contains($html, 'total (all): <b>671</b>') && str_contains($html, 'slug=OLD&amp;days=30')
        && $_SESSION['journal_url'] === '/admin/?slug=OLD&days=0', 'filters survive period presets and return from visit above the 500-row cap');
    preg_match_all('~visit.php\?id=(\d+)~', $html, $ids);
    ensure(array_map('intval', $ids[1]) === range(650, 151), 'same-second visits use a stable descending ID order');
    $pdo->exec("UPDATE visits SET ts = '2026-12-11 20:30:00' WHERE id = 1");
    $pdo->exec("UPDATE visits SET ts = '2026-12-10 21:15:00' WHERE id = 2");
    [$rows, $matched, $total, $today] = visit_journal([], 1);
    ensure($matched === 671 && count($rows) === 500 && $total === 671 && $today === 669
        && site_timestamp('2026-12-11 20:30:00') === '2026-12-11 23:30:00 MSK'
        && site_timestamp('2026-12-11 21:15:00') === '2026-12-12 00:15:00 MSK', 'journal boundaries use one clock and site midnight');
    $pdo->exec('SET timestamp = ' . ($clock->getTimestamp() + 1));
    [, $matched] = visit_journal([], 1);
    [$rows, $empty] = visit_journal(['slug'=>'absent'], 1);
    ensure($matched === 670 && $rows === [] && $empty === 0, 'fixed day cutoff handles adjacent seconds and empty results');

    $target = 'https://user:SECRET@destination.example/path?token=SECRET#/private?token=SECRET';
    $clean = 'https://destination.example/path?token=REDACTED';
    $pixel = insert_visit(['kind'=>'pixel', 'ip'=>inet_pton('2001:db8::1'), 'ip_str'=>'2001:db8::1',
        'referer'=>$target, 'user_agent'=>"Acc\xe9nt", 'accept_lang'=>"t\xe9st", 'query_string'=>'0',
        'headers_json'=>json_encode(['referer'=>$target, 'other'=>'keep'])] + $visit);
    $click = insert_visit(['user_agent'=>"Acc\xe9nt", 'target_url'=>$target, 'query_string'=>'user[password]=SECRET&issue=may',
        'headers_json'=>json_encode(['x-api-token'=>'SECRET','sec-gpc'=>'1'])] + $visit);
    db_init_schema();
    db_init_schema();
    $stored = $pdo->query("SELECT * FROM visits WHERE id IN ($pixel, $click) ORDER BY id")->fetchAll();
    ensure($stored[0]['kind'] === 'pixel' && $stored[0]['query_string'] === '0' && $stored[0]['referer'] === $clean
        && json_decode($stored[0]['headers_json'], true) === ['referer'=>$clean, 'other'=>'keep']
        && $stored[1]['target_url'] === $clean && $stored[1]['query_string'] === 'user[password]=REDACTED&issue=may'
        && json_decode($stored[1]['headers_json'], true) === ['sec-gpc'=>'1'] && mb_check_encoding($stored[0]['user_agent'], 'UTF-8')
        && mb_check_encoding($stored[1]['user_agent'], 'UTF-8'), 'strict MariaDB retains both visit kinds and scrubs historical URL copies');
    foreach (['2001:db8::1', '2001:0db8:0:0:0:0:0:1', '203.0.113.7'] as $ip) {
        [$rows, $n] = visit_journal(['ip'=>inet_pton($ip)], 0);
        ensure($n === (str_contains($ip, ':') ? 1 : 672), "binary IP matches $ip");
    }
    [$rows, $n] = visit_journal(['ip'=>false], 0);
    ensure($rows === [] && $n === 0, 'invalid IP filter yields no matches');
    $id = attach_fingerprint(1, ['scr'=>[1920], 'cores'=>8, 'mem'=>'1e400']);
    $fp = db()->query('SELECT * FROM fingerprints WHERE id=' . $id)->fetch();
    ensure($fp['screen_h'] === null && $fp['memory_gb'] === null && json_decode($fp['raw_json'], true)['cores'] === 8,
        'normalized fingerprint and raw JSON satisfy actual MariaDB columns');
    $id = attach_fingerprint(2, ['scr'=>[-1, 0, -0.5, 0, -24], 'cores'=>-8, 'touch'=>0, 'tzOff'=>-180]);
    $fp = db()->query('SELECT * FROM fingerprints WHERE id=' . $id)->fetch();
    ensure($fp['screen_w'] === null && $fp['avail_w'] === null && $fp['color_depth'] === null && $fp['cpu_cores'] === null
        && $fp['screen_h'] === 0 && $fp['avail_h'] === 0 && $fp['touch_points'] === 0 && $fp['timezone_offset'] === -180
        && json_decode($fp['raw_json'], true)['scr'][0] === -1,
        'MariaDB stores negative measurements as NULL while preserving zero, signed offsets, and raw values');
    $pdo->exec("CREATE TRIGGER prevent_delete BEFORE DELETE ON visits FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture failure'");
    try {
        delete_visit(1);
        throw new RuntimeException('Fixture trigger should fail the deletion');
    } catch (PDOException $e) {
        ensure($e->getCode() === '45000' && (int)$pdo->query('SELECT COUNT(*) FROM fingerprints WHERE visit_id = 1')->fetchColumn() === 1,
            'visit deletion rolls back fingerprint deletion on failure');
    }
    $pdo->exec('DROP TRIGGER prevent_delete');
    ensure(delete_visit(1) && !delete_visit(1)
        && (int)$pdo->query('SELECT COUNT(*) FROM fingerprints WHERE visit_id IN (1,2)')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM visits WHERE id IN (1,2)')->fetchColumn() === 1,
        'visit deletion removes related data and preserves a neighbor with the same slug');

    insert_visit(['slug'=>'snapshot'] + $visit);
    $before = (int)$pdo->query('SELECT COUNT(*) FROM visits')->fetchColumn();
    $peer = new PDO("mysql:host=127.0.0.1;port=33999;dbname=$name", 'root', '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $peer->exec('SET timestamp = ' . $clock->getTimestamp());
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ObservedStatement::class, [static function (string $query) use ($peer): void {
        if (str_starts_with($query, 'SELECT COUNT(*) FROM visits v WHERE')) {
            $peer->exec("INSERT INTO visits (kind,slug,ip,ip_str) VALUES ('click','snapshot',INET6_ATON('203.0.113.7'),'203.0.113.7')");
        }
    }]]);
    try {
        [$rows, $matched, $total] = visit_journal(['slug'=>'snapshot'], 0);
    } finally {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
    }
    ensure(count($rows) === 1 && $matched === 1 && $total === $before
        && (int)$peer->query('SELECT COUNT(*) FROM visits')->fetchColumn() === $before + 1,
        'journal counts and rows share one snapshot while another connection inserts a visit');
    foreach (['INSERT INTO fingerprints (visit_id) VALUES (2)'=>1062, 'INSERT INTO fingerprints (visit_id) VALUES (999999)'=>1452] as $sql=>$code) {
        try {
            $pdo->exec($sql);
            throw new RuntimeException('Expected constraint failure');
        } catch (PDOException $e) {
            ensure($e->errorInfo[1] === $code, "database enforces visit relation ($code)");
        }
    }
    $pdo->exec('DELETE FROM visits WHERE id=2');
    ensure(!(bool)$pdo->query('SELECT 1 FROM fingerprints WHERE visit_id=2')->fetchColumn(), 'cascade handles direct SQL deletion');
    $long = str_repeat('😀', 17000);
    foreach ([
        ['gpu'=>'é', 'fonts'=>$long, 'hlSig'=>[$long], 'canvas'=>"12345678\n"],
        ['gpu'=>["bad\xff", ['object']], 'tz'=>str_repeat('я',90), 'scr'=>[[],null,-1,1e30], 'touch'=>0],
        ['gpu'=>false, 'dpr'=>'1e20', 'mem'=>99999999, 'langs'=>['a',[],'b'], 'scr'=>'bad'],
    ] as $i=>$payload) {
        $vid = insert_visit($visit);
        $fid = attach_fingerprint($vid, $payload);
        $fp = $pdo->query("SELECT * FROM fingerprints WHERE id=$fid")->fetch();
        ensure(match ($i) {
            0 => $fp['webgl_vendor'] === null && $fp['canvas_hash'] === null && strlen($fp['fonts']) === 65532
                && strlen($fp['headless_signals']) === 65532 && mb_check_encoding($fp['fonts'],'UTF-8'),
            1 => $fp['touch_points'] === 0 && mb_strlen($fp['timezone']) === 64 && $fp['avail_h'] === 2147483647,
            2 => $fp['languages'] === 'a,b' && (float)$fp['memory_gb'] === 999.9 && (float)$fp['pixel_ratio'] === 999.99,
        }, "strict-mode fingerprint case $i");
    }
    $now = $clock->getTimestamp();
    $pdo->exec("SET timestamp = $now");
    $vid = insert_visit($visit);
    $pdo->exec('SET timestamp = ' . ($now+301));
    ensure(submit_fp($vid) === [409,['ok'=>false,'err'=>'expired']] && submit_fp($pixel)[0] === 404,
        'endpoint rejects expired clicks and pixel IDs');
    $vid = insert_visit($visit);
    ensure(isset(submit_fp($vid)[1]['fp_id']) && submit_fp($vid)[1]['note'] === 'already_recorded',
        'endpoint claims each fresh click once');
    $vid = insert_visit($visit);
    ensure(simultaneous($server, $name, [['fp',$vid],['fp',$vid]]) === ['already_recorded','recorded']
        && (int)$pdo->query("SELECT COUNT(*) FROM fingerprints WHERE visit_id=$vid")->fetchColumn() === 1,
        'concurrent fingerprint requests share one claim');
    $vid = insert_visit($visit);
    $results = simultaneous($server, $name, [['fp',$vid],['delete',$vid]]);
    ensure(in_array($results, [['deleted','recorded'],['deleted','http404']], true)
        && !$pdo->query("SELECT 1 FROM fingerprints WHERE visit_id=$vid")->fetchColumn()
        && !$pdo->query("SELECT 1 FROM visits WHERE id=$vid")->fetchColumn(),
        'fingerprint versus deletion leaves no orphans');
    $pdo->exec("SET timestamp = $now");
    for ($i=1; $i<=4; $i++) {
        if (!login_attempt_allowed($last) || $last) throw new RuntimeException('Unexpected login threshold');
    }
    $pdo->exec('SET timestamp = ' . ($now-5));
    ensure(simultaneous($server, $name, [['login','2001:db8::2'],['login','2001:db8::3']]) === ['blocked','threshold']
        && !login_attempt_allowed($last) && !$last, 'one threshold across IPv6 /64 despite backwards clock step');
    $pdo->exec('SET timestamp = ' . ($now-5+LOGIN_LOCK_SEC));
    ensure(login_attempt_allowed($last) && !$last, 'new login slot at the exact expiration boundary');
    ensure(simultaneous($server, $name, [['login','2001:db8::2'],['reset']]) === ['allowed','reset'],
        'concurrent reset cannot cause spurious rejection');
    login_fails_reset();
    $_SERVER['REMOTE_ADDR'] = '::ffff:192.0.2.1';
    login_attempt_allowed();
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    login_fails_reset();
    ensure((int)$pdo->query('SELECT COUNT(*) FROM login_fails')->fetchColumn() === 0, 'mapped IPv4 shares one guard key');
    $conflicts = ['DELETE FROM login_fails WHERE t', 'SELECT n FROM login_fails'];
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ObservedStatement::class, [static function (string $sql) use (&$conflicts): void {
        if ($conflicts && str_starts_with($sql, $conflicts[0])) {
            array_shift($conflicts);
            $error = new PDOException('Simulated InnoDB deadlock');
            $error->errorInfo = ['40001', 1213];
            throw $error;
        }
    }]]);
    try {
        $allowed = login_attempt_allowed($last);
    } finally {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
    }
    ensure($allowed && !$last && !$conflicts && (int)$pdo->query('SELECT n FROM login_fails')->fetchColumn() === 1,
        'deadlocks in expiry and reservation retry without charging an extra slot');
    login_fails_reset();
    $note = str_repeat('😀',255);
    save_visit_note($pixel, $note);
    foreach ([$note.'x', "\xff", []] as $invalid) {
        try { save_visit_note($pixel, $invalid); throw new RuntimeException('Invalid note accepted'); }
        catch (InvalidArgumentException $e) {}
    }
    ensure($pdo->query("SELECT note FROM visits WHERE id=$pixel")->fetchColumn() === $note,
        'invalid UTF-8, structured and oversized notes cannot overwrite a valid Unicode note');
    save_visit_note($pixel, '');
    ensure($pdo->query("SELECT note FROM visits WHERE id=$pixel")->fetchColumn() === null, 'empty note is cleared');
    $city = geo_lookup('::ffff:81.2.69.160');
    $asn = geo_lookup('1.0.0.1');
    ensure($city['country_code'] === 'GB' && $asn['asn'] !== null && !array_filter(geo_lookup('10.0.0.1')),
        'synthetic GeoIP readers handle mapped IPv4, city, ASN and private addresses');
    echo "INTEGRATION PASS\n";
});
