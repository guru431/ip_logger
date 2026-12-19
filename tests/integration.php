<?php
// Manual integration against an isolated local MariaDB on port 33999.
// Creates and drops only a fresh iplog_test_* database; never loads config.php.
declare(strict_types=1);
ob_start();
require dirname(__DIR__) . '/www/inc/util.php';
require dirname(__DIR__) . '/www/inc/db.php';
function admin_auth_or_login(): void {}
function header_html(string $title): void {}
function footer_html(): void {}
function flag_emoji(?string $country): string { return ''; }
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
        'site'=>['base'=>'https://links.example.com']];
}

if (($argv[1] ?? '') === '--create-slug') {
    if (!preg_match('/\Aiplog_test_[0-9a-f]{12}\z/', $argv[2])) exit(2);
    configure($argv[2]);
    echo create_slug($argv[3], 'https://links.example.com/' . $argv[4], '', '', '') ? 'created' : 'cycle';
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

function simultaneous_creates(PDO $server, string $name): void {
    $lock = 'iplog:slugs:' . substr(hash('sha256', $name), 0, 48);
    $server->query("SELECT GET_LOCK('$lock', 5)")->fetchColumn();
    $workers = [];
    try {
        foreach ([['one', 'two'], ['two', 'one']] as [$slug, $target]) {
            $process = proc_open([PHP_BINARY, '-d', 'max_execution_time=20', __FILE__, '--create-slug', $name, $slug, $target],
                [1=>['pipe', 'w'], 2=>['redirect', 1]], $pipes);
            if (!is_resource($process)) throw new RuntimeException('Could not start slug creation worker');
            $workers[] = [$process, $pipes[1]];
        }
    } finally {
        $server->exec("DO RELEASE_LOCK('$lock')");
    }
    $results = [];
    foreach ($workers as [$process, $pipe]) {
        $results[] = stream_get_contents($pipe);
        fclose($pipe);
        if (proc_close($process) !== 0) throw new RuntimeException('Slug creation worker failed');
    }
    sort($results);
    ensure($results === ['created', 'cycle'], 'concurrent administrators cannot save mutual links');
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
    date_default_timezone_set('Europe/Moscow');
    $clock = new DateTimeImmutable('2026-12-12 00:15:00 Europe/Moscow');
    $pdo->exec('SET timestamp = ' . $clock->getTimestamp());
    // Model the old installation, then exercise the production migration twice.
    db()->exec('CREATE TABLE slugs (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(32) UNIQUE NOT NULL, target_url TEXT NOT NULL, label VARCHAR(255), enabled TINYINT DEFAULT 1, expires_at TIMESTAMP NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, visits_count INT DEFAULT 0) COLLATE=utf8mb4_unicode_ci');
    db()->exec("INSERT INTO slugs (slug,target_url,label) VALUES ('old','https://example.com','internal label')");
    db_init_schema();
    db_init_schema();
    $old = find_slug('OLD');
    ensure($old && $old['label'] === 'internal label' && $old['public_title'] === null, 'schema upgrade is idempotent and keeps existing slugs');
    db()->prepare('INSERT INTO slugs (slug,target_url,public_title,public_description) VALUES (?,?,?,?)')
        ->execute(['preview','https://example.com','Public "name" <test>','Public & description']);
    ensure(find_slug('preview')['public_description'] === 'Public & description', 'public metadata survives database round trip');
    db()->exec("INSERT INTO slugs (slug,target_url,enabled) VALUES ('middle','https://links.example.com/LOOP',0)");
    ensure(slug_has_cycle('loop','https://links.example.com/MIDDLE'), 'cycle detection includes disabled links and database case rules');
    ensure(!slug_has_cycle('new','https://links.example.com/old'), 'acyclic local redirect chains remain allowed');
    simultaneous_creates($server, $name);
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
    ensure(change_slug($chain3, 0) === 'updated' && change_slug($chain3, 0) === 'unchanged'
        && change_slug($chain3, null) === 'deleted' && change_slug($chain3, 1) === 'missing'
        && change_slug($chain3, null) === 'missing', 'stale or repeated slug mutations are distinguished');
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
    $_GET = ['slug'=>'OLD','days'=>0];
    $page = (string)file_get_contents(dirname(__DIR__) . '/www/admin/index.php');
    $page = str_replace("require __DIR__ . '/_common.php';", '', $page);
    $page = str_replace(['<?php', 'declare(strict_types=1);'], ['', ''], substr($page, 0, strpos($page, '?>')))
        . substr($page, strpos($page, '?>'));
    ob_start();
    eval($page);
    $html = ob_get_clean();
    ensure(str_contains($html, 'matched: <b>650</b>') && str_contains($html, 'shown: <b>500</b>')
        && str_contains($html, 'total (all): <b>671</b>'), 'filtered count remains exact above the 500-row display cap');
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
    $click = insert_visit(['user_agent'=>"Acc\xe9nt", 'target_url'=>$target] + $visit);
    db_init_schema();
    db_init_schema();
    $stored = $pdo->query("SELECT * FROM visits WHERE id IN ($pixel, $click) ORDER BY id")->fetchAll();
    ensure($stored[0]['kind'] === 'pixel' && $stored[0]['query_string'] === '0' && $stored[0]['referer'] === $clean
        && json_decode($stored[0]['headers_json'], true) === ['referer'=>$clean, 'other'=>'keep']
        && $stored[1]['target_url'] === $clean && mb_check_encoding($stored[0]['user_agent'], 'UTF-8')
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
    echo "INTEGRATION PASS\n";
});
