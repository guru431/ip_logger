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

$name = 'iplog_test_' . bin2hex(random_bytes(6));
$server = new PDO('mysql:host=127.0.0.1;port=33999;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $GLOBALS['CFG'] = ['db'=>['host'=>'127.0.0.1;port=33999','name'=>$name,'user'=>'root','pass'=>''], 'site'=>['base'=>'https://links.example.com']];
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
    echo "INTEGRATION PASS\n";
} finally {
    if (db()->inTransaction()) db()->rollBack();
    $server->exec("DROP DATABASE `$name`");
}
