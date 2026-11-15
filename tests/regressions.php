<?php
// Offline regressions for untrusted fingerprint/query input and legacy visits.
declare(strict_types=1);
namespace IpLoggerRegression;
ob_start();

require_once dirname(__DIR__) . '/www/inc/util.php';
require_once dirname(__DIR__) . '/www/inc/notify.php';

// Exercise the production writer with a recording PDO, without a MySQL server.
class RecordingStatement extends \PDOStatement {
    public function __construct(private RecordingPDO $pdo, private string $sql) {}
    public function execute(?array $params = null): bool {
        if ($this->pdo->failWrite && str_starts_with($this->sql, 'INSERT')) {
            $error = new \PDOException('private payload must not enter logs');
            $error->errorInfo = ['HY000', 1234, 'private payload'];
            throw $error;
        }
        $this->pdo->writes[] = [$this->sql, $params];
        return true;
    }
    public function fetch(int $mode = \PDO::FETCH_DEFAULT, int $cursorOrientation = \PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        return ['id' => 7, 'age' => 1, 'fingerprint_id' => null];
    }
    public function fetchColumn(int $column = 0): mixed { return null; }
    public function rowCount(): int { return 1; }
}
class RecordingPDO extends \PDO {
    public array $writes = [];
    public bool $failWrite = false;
    private bool $transaction = false;
    public function __construct() {}
    public function prepare(string $query, array $options = []): \PDOStatement|false {
        return new RecordingStatement($this, $query);
    }
    public function lastInsertId(?string $name = null): string|false { return '42'; }
    public function beginTransaction(): bool { $this->transaction = true; return true; }
    public function commit(): bool { $this->transaction = false; return true; }
    public function rollBack(): bool { $this->transaction = false; return true; }
    public function inTransaction(): bool { return $this->transaction; }
}
function db(): \PDO { return $GLOBALS['regression_pdo']; }
if (($argv[1] ?? '') !== '--login') {
    function admin_auth_or_login(): void {}
    function csrf_verify(): bool { return true; }
}
function find_slug(string $slug): ?array { throw new \PDOException('private lookup failure'); }
function slug_has_cycle(string $slug, string $target): bool { return false; }
$src = (string)file_get_contents(dirname(__DIR__) . '/www/inc/db.php');
eval('namespace IpLoggerRegression; ' . substr($src, strpos($src, 'function attach_fingerprint(')));

// Run the real login flow and session storage in a child, since it redirects/exits.
if (($argv[1] ?? '') === '--login') {
    $GLOBALS['regression_pdo'] = new RecordingPDO();
    $GLOBALS['CFG'] = ['admin' => ['user' => 'admin', 'pass_hash' => password_hash('fixture-pass', PASSWORD_BCRYPT)]];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $admin = (string)file_get_contents(dirname(__DIR__) . '/www/admin/_common.php');
    $admin = str_replace(["require __DIR__ . '/../inc/bootstrap.php';", '<?php', 'declare(strict_types=1);'], '', $admin);
    eval('namespace IpLoggerRegression; ' . $admin);
    $before = csrf_token();
    $sessionBefore = session_id();
    $mode = $argv[2] ?? 'success';
    $_POST = ['login' => '1', 'user' => 'admin', 'pass' => $mode === 'bad-password' ? 'wrong' : 'fixture-pass',
        'csrf' => $mode === 'bad-csrf' ? 'wrong' : $before];
    register_shutdown_function(function () use ($before, $sessionBefore): void {
        $after = csrf_token();
        $_POST['csrf'] = $before;
        $oldAccepted = csrf_verify();
        $_POST['csrf'] = $after;
        ob_clean();
        $result = ['authenticated' => isset($_SESSION['admin']), 'rotated' => $after !== $before,
            'sessionRotated' => session_id() !== $sessionBefore, 'oldAccepted' => $oldAccepted,
            'newAccepted' => csrf_verify()];
        session_destroy();
        echo json_encode($result);
    });
    admin_auth_or_login();
    exit;
}

// Replay the actual endpoint in a child; replace bootstrap and input transport.
if (in_array($argv[1] ?? '', ['--endpoint', '--slug-error'], true)) {
    $GLOBALS['regression_pdo'] = new RecordingPDO();
    $GLOBALS['regression_pdo']->failWrite = true;
    register_shutdown_function(function (): void { echo '\nSTATUS=' . http_response_code(); });
    $slug_error = $argv[1] === '--slug-error';
    $endpoint = (string)file_get_contents(dirname(__DIR__) . ($slug_error ? '/www/admin/slugs.php' : '/www/fp.php'));
    $endpoint = str_replace("require __DIR__ . '/inc/bootstrap.php';", '', $endpoint);
    $endpoint = str_replace("require __DIR__ . '/_common.php';", '', $endpoint);
    $endpoint = str_replace("file_get_contents('php://input')", "getenv('IPLOG_TEST_BODY')", $endpoint);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['action'=>'create','slug'=>'test','url'=>'https://target.example'];
    $endpoint = str_replace(['<?php', 'declare(strict_types=1);'], '', $endpoint);
    eval('namespace IpLoggerRegression; ' . $endpoint);
    exit;
}

$failed = 0;
function check(string $name, callable $test): void {
    global $failed;
    try {
        if (!$test()) throw new \RuntimeException('unexpected result');
        echo "  ok   $name\n";
    } catch (\Throwable $e) {
        $failed++;
        echo "  FAIL $name — {$e->getMessage()}\n";
    }
}
set_error_handler(function (int $level, string $message, string $file, int $line): never {
    throw new \ErrorException($message, 0, $level, $file, $line);
});

check('login rotates session and CSRF only after valid credentials and CSRF', function (): bool {
    foreach (['success', 'bad-password', 'bad-csrf'] as $mode) {
        $cmd = escapeshellarg(PHP_BINARY) . ' -d max_execution_time=30 -d session.save_path='
            . escapeshellarg(sys_get_temp_dir()) . ' ' . escapeshellarg(__FILE__) . ' --login ' . $mode;
        exec($cmd . ' 2>&1', $out, $rc);
        $result = json_decode(implode('', $out), true);
        $out = [];
        $success = $mode === 'success';
        if ($rc !== 0 || $result !== ['authenticated' => $success, 'rotated' => $success,
            'sessionRotated' => $success, 'oldAccepted' => !$success, 'newAccepted' => true]) return false;
    }
    return true;
});

check('fingerprint ignores nested list values and preserves valid fields', function (): bool {
    $pdo = $GLOBALS['regression_pdo'] = new RecordingPDO();
    $id = attach_fingerprint(7, [
        'fonts' => ['Arial', ['bad'], (object)['bad' => 1], 'Mono'],
        'langs' => ['ru', ['bad'], 'en'], 'hlSig' => [['bad'], 'webdriver'],
        'canvas' => '0123456789abcdef0123456789abcdef', 'cores' => 8,
        'tz' => ['bad'], 'plat' => ['bad'], 'dnt' => ['bad'], 'gpu' => [['bad'], ['bad']],
    ]);
    [$sql, $values] = $pdo->writes[0];
    preg_match('~INSERT INTO fingerprints \(([^)]+)\)~', $sql, $match);
    $row = array_combine(explode(',', $match[1]), $values);
    return $id === 42 && $row['fonts'] === 'Arial,Mono' && $row['languages'] === 'ru,en'
        && $row['headless_signals'] === 'webdriver' && $row['cpu_cores'] === 8
        && $row['timezone'] === '' && $row['platform'] === '' && $row['do_not_track'] === ''
        && $row['webgl_vendor'] === '' && $row['webgl_renderer'] === ''
        && $row['canvas_hash'] === '0123456789abcdef' && $pdo->writes[1][1] === [42, 7];
});
check('fingerprint accepts legacy scalar lists and missing optional fields', function (): bool {
    $pdo = $GLOBALS['regression_pdo'] = new RecordingPDO();
    attach_fingerprint(8, ['fonts' => 'Arial', 'langs' => 'ru', 'hlSig' => null]);
    [$sql, $values] = $pdo->writes[0];
    preg_match('~INSERT INTO fingerprints \(([^)]+)\)~', $sql, $match);
    $row = array_combine(explode(',', $match[1]), $values);
    return $row['fonts'] === 'Arial' && $row['languages'] === 'ru' && $row['headless_signals'] === null;
});
check('fingerprint keeps invalid negative measurements NULL and preserves the raw input', function (): bool {
    $pdo = $GLOBALS['regression_pdo'] = new RecordingPDO();
    $fp = ['scr'=>[-1, -0.5, '-1920', -1080, -24], 'cores'=>-8, 'touch'=>-1, 'hl'=>-1];
    attach_fingerprint(7, $fp);
    [$sql, $values] = $pdo->writes[0];
    preg_match('~INSERT INTO fingerprints \(([^)]+)\)~', $sql, $match);
    $row = array_combine(explode(',', $match[1]), $values);
    foreach (['screen_w', 'screen_h', 'avail_w', 'avail_h', 'color_depth', 'cpu_cores', 'touch_points', 'headless_score'] as $field) {
        if ($row[$field] !== null) return false;
    }
    return json_decode($row['raw_json'], true) === $fp && $pdo->writes[1][1] === [42, 7];
});
check('fingerprint preserves measured zero, signed timezone offsets, and upper column bounds', function (): bool {
    $pdo = $GLOBALS['regression_pdo'] = new RecordingPDO();
    attach_fingerprint(7, ['scr'=>[0, '0', 0, 0, 24], 'cores'=>'1e20', 'touch'=>0, 'hl'=>999, 'tzOff'=>-180]);
    [$sql, $values] = $pdo->writes[0];
    preg_match('~INSERT INTO fingerprints \(([^)]+)\)~', $sql, $match);
    $row = array_combine(explode(',', $match[1]), $values);
    return $row['screen_w'] === 0 && $row['screen_h'] === 0 && $row['avail_w'] === 0 && $row['avail_h'] === 0
        && $row['touch_points'] === 0 && $row['color_depth'] === 24 && $row['timezone_offset'] === -180
        && $row['cpu_cores'] === 2147483647 && $row['headless_score'] === 127;
});
$admin_src = (string)file_get_contents(dirname(__DIR__) . '/www/admin/_common.php');
eval('namespace IpLoggerRegression; ' . substr($admin_src, strpos($admin_src, 'function flag_emoji(')));
check('flag emoji accepts ASCII country letters and rejects malformed codes', function (): bool {
    foreach ([null, '', 'R', 'RUS', '01', 'R1', '!?', "R\n", 'é'] as $cc) {
        if (flag_emoji($cc) !== '') return false;
    }
    return flag_emoji('RU') === '🇷🇺' && flag_emoji('ru') === '🇷🇺'
        && flag_emoji('EU') === '🇪🇺' && flag_emoji('XK') === '🇽🇰';
});
check('redact_query masks mixed legacy separators and encoded keys', fn(): bool =>
    \redact_query('msg=user42;token=secret&%61pi_key=secret;lang=ru')
        === 'msg=user42&token=REDACTED&%61pi_key=REDACTED&lang=ru');
check('redact_query preserves encoded punctuation in marker values', fn(): bool =>
    \redact_query('msg=a%3Bb%26c&key=secret') === 'msg=a%3Bb%26c&key=REDACTED');
check('compound query keys and both Referer copies redact secrets', function (): bool {
    $ref = 'https://sender.example/page?token[]=SENTINEL&%61pi_key%5Bvalue%5D=SENTINEL&msg=ok#part';
    $_SERVER['HTTP_REFERER'] = $ref;
    $headers = \all_request_headers();
    unset($_SERVER['HTTP_REFERER']);
    return !str_contains(\redact_url($ref), 'SENTINEL')
        && !str_contains($headers['referer'], 'SENTINEL')
        && str_contains($headers['referer'], 'msg=ok#part');
});
check('redirect graph rejects case/encoded self-links and indirect cycles, permits finite chains', function (): bool {
    $base = 'https://links.example.com';
    $rows = [['slug'=>'Middle', 'target_url'=>$base.'/Loop']];
    return \slug_target_cycles('loop', $base.'/LOOP/?x=1#top', $base, [])
        && \slug_target_cycles('loop', 'http://links.example.com:80/%6coop', $base, [])
        && \slug_target_cycles('loop', $base.'/other/%2e%2e/loop', $base, [])
        && \slug_target_cycles('loop', $base.'/middle', $base, $rows)
        && !\slug_target_cycles('loop', $base.'/end', $base, [['slug'=>'end', 'target_url'=>'https://example.com']])
        && !\slug_target_cycles('loop', 'https://links.example.com:444/loop', $base, [])
        && !\slug_target_cycles('loop', 'https://other.example/loop', $base, []);
});
check('fingerprint rejects non-finite JSON before a write; numeric strings normalize safely', function (): bool {
    $pdo = $GLOBALS['regression_pdo'] = new RecordingPDO();
    try {
        attach_fingerprint(7, json_decode('{"mem":1e400}', true));
        return false;
    } catch (\JsonException $e) {
        if ($pdo->writes !== []) return false;
    }
    attach_fingerprint(7, ['mem'=>'1e400', 'cores'=>'1e400']);
    [$sql,$values] = $pdo->writes[0];
    preg_match('~INSERT INTO fingerprints \(([^)]+)\)~', $sql, $match);
    $row = array_combine(explode(',', $match[1]), $values);
    return $row['memory_gb'] === null && $row['cpu_cores'] === null && is_string($row['raw_json']);
});
check('endpoint rejects exponent overflow with 400 and logs write errors without private payload', function (): bool {
    $log = tempnam(sys_get_temp_dir(), 'iplog_error_');
    try {
        putenv('IPLOG_TEST_BODY={"v":7,"fp":{"mem":1e400}}');
        $cmd = escapeshellarg(PHP_BINARY) . ' -d max_execution_time=30 -d error_log=' . escapeshellarg($log)
            . ' ' . escapeshellarg(__FILE__) . ' --endpoint';
        exec($cmd . ' 2>&1', $out, $rc);
        if ($rc !== 0 || !str_contains(implode('', $out), 'STATUS=400') || filesize($log) !== 0) return false;
        putenv('IPLOG_TEST_BODY={"v":7,"fp":{"cores":8}}');
        $out = [];
        exec($cmd . ' 2>&1', $out, $rc);
        $logged = (string)file_get_contents($log);
        if (!($rc === 0 && str_contains(implode('', $out), 'STATUS=500')
            && str_contains($logged, 'fingerprint write failed') && str_contains($logged, '1234')
            && !str_contains($logged, 'private payload'))) return false;
        $out = [];
        exec(str_replace('--endpoint', '--slug-error', $cmd) . ' 2>&1', $out, $rc);
        $logged = (string)file_get_contents($log);
        return $rc === 0 && str_contains(implode('', $out), 'STATUS=303')
            && str_contains($logged, 'slug create failed') && !str_contains($logged, 'private payload');
    } finally {
        putenv('IPLOG_TEST_BODY');
        unlink($log);
    }
});
check('legacy browser with NULL version formats without a PHP warning', function (): bool {
    $visit = array_fill_keys(['slug', 'country_code', 'city', 'region', 'country_name',
        'asn_org', 'asn', 'is_proxy', 'browser_v', 'os', 'device', 'accept_lang'], null)
        + ['kind' => 'pixel', 'browser' => 'Chrome', 'ip_str' => '203.0.113.7'];
    return str_contains(\format_visit_message($visit), '🌐 Chrome');
});

$src = (string)file_get_contents(dirname(__DIR__) . '/www/index.php');
eval('namespace IpLoggerRegression; ' . substr($src, strpos($src, 'function serve_click_html(')));
eval('namespace IpLoggerRegression; ' . substr($src, strpos($src, 'function handle_click('), strpos($src, 'function serve_pixel(') - strpos($src, 'function handle_click(')));
check('initial target lookup failure returns 503 before rendering and logs no private data', function (): bool {
    $log = tempnam(sys_get_temp_dir(), 'iplog_lookup_');
    $old = ini_set('error_log', $log);
    try {
        ob_start();
        handle_click('test', '');
        $html = ob_get_clean();
        $logged = (string)file_get_contents($log);
        return http_response_code() === 503 && $html === '' && str_contains($logged, 'click target lookup failed')
            && !str_contains($logged, 'private lookup');
    } finally {
        ini_set('error_log', $old);
        http_response_code(200);
        unlink($log);
    }
});
check('public preview escapes HTML, separates internal markers, and defaults to Loading', function (): bool {
    ob_start();
    serve_click_html(7, 'https://target.example/?token=TARGET_SECRET', 'Public <name> "quoted"', 'Description & <script>');
    $html = ob_get_clean();
    preg_match('~<head>(.*?)</head>~s', $html, $head);
    if (!str_contains($head[1], 'og:title') || !str_contains($head[1], 'og:description')
        || !str_contains($head[1], '&lt;name&gt; &quot;quoted&quot;')
        || str_contains($head[1], 'TARGET_SECRET') || str_contains($head[1], '<script>')
        || !str_contains($html, '<noscript><meta http-equiv="refresh"')
        || !str_contains($head[1], 'noindex,nofollow')) return false;
    ob_start();
    serve_click_html(8, 'https://second.example');
    $default = ob_get_clean();
    ob_start();
    serve_click_html(9, 'https://third.example', '0', '0');
    $zero = ob_get_clean();
    return str_contains($default, '<title>Loading…</title>') && !str_contains($default, 'og:title')
        && str_contains($zero, '<title>0</title>') && str_contains($zero, 'property="og:description" content="0"');
});
check('generated click JS keeps partial results through audio and hash timeout', function (): bool {
    ob_start();
    serve_click_html(7, 'https://target.example/?token=TARGET_SECRET');
    $html = ob_get_clean();
    $tmp = tempnam(sys_get_temp_dir(), 'iplog_click_');
    try {
        file_put_contents($tmp, $html);
        exec('node ' . escapeshellarg(__DIR__ . '/click.js') . ' ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
        if ($rc !== 0) throw new \RuntimeException(implode("\n", $out));
        return true;
    } finally { unlink($tmp); }
});
check('each screen measurement keeps NULL distinct from a measured zero', function (): bool {
    $src = (string)file_get_contents(dirname(__DIR__) . '/www/admin/visit.php');
    preg_match('~<tr><th>screen</th><td>(.*?)</td></tr>~s', $src, $match);
    $dash = static fn($v): string => $v === null ? '—' : (string)$v;
    $fields = ['screen_w','screen_h','avail_w','avail_h'];
    for ($mask=0; $mask<16; $mask++) {
        $r = ['pixel_ratio'=>null, 'color_depth'=>null];
        foreach ($fields as $i=>$key) $r[$key] = $mask & (1 << $i) ? 0 : null;
        ob_start();
        eval('?>' . $match[1]);
        $actual = ob_get_clean();
        $expected = $dash($r['screen_w']).'×'.$dash($r['screen_h']).' (avail '.$dash($r['avail_w']).'×'.$dash($r['avail_h']).') @—x · depth —';
        if ($actual !== $expected) return false;
    }
    return true;
});
restore_error_handler();
exit($failed === 0 ? 0 : 1);
