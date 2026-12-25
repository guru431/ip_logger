<?php
// Fast local smoke test for ip_logger. No DB, no network, no browser — those
// belong to manual integration checks (see docs/operations.ru.md#тесты). Run:
//   php tests/smoke.php
// Exits non-zero if any check fails. Lives under tests/, outside www/, so
// it is never deployed to the web root.
declare(strict_types=1);

$root = dirname(__DIR__);
$www  = $root . '/www';
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $fail;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($detail ? " — $detail" : '') . "\n";
    if (!$ok) $fail++;
}

function run(array $command): array {
    $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($process)) return [1, 'Could not start ' . $command[0]];
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($process), trim($output)];
}

$bash = PHP_OS_FAMILY === 'Windows' ? 'C:/Program Files/Git/bin/bash.exe' : '/bin/bash';
[$nodeStatus] = run(['node', '--version']);
$missing = [];
if ($nodeStatus !== 0) $missing[] = 'Node.js in PATH';
if (!is_file($bash)) $missing[] = $bash;
else {
    [$bashStatus, $bashOutput] = run([$bash, '-c', 'hash timeout openssl gzip gunzip']);
    if ($bashStatus !== 0) $missing[] = 'Bash tools timeout, openssl, gzip and gunzip' . ($bashOutput === '' ? '' : "\n" . $bashOutput);
}
if (!is_file($www . '/vendor/autoload.php')) $missing[] = 'Composer dependencies (composer install --working-dir=www)';
foreach (['curl', 'mbstring', 'pdo_mysql', 'session', 'tokenizer'] as $extension) {
    if (!extension_loaded($extension)) $missing[] = 'PHP ' . $extension . ' extension';
}
if ($missing) {
    fwrite(STDERR, 'Missing smoke dependencies: ' . implode(', ', $missing) . "\n");
    exit(1);
}

// 1) Check all production and test sources, excluding Composer dependencies.
echo "[1] php -l\n";
$phpFiles = glob(__DIR__ . '/*.php');
$phpFiles[] = $www . '/inc/config.php.example';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($www, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && strtolower($f->getExtension()) === 'php'
        && strpos(str_replace('\\', '/', $f->getPathname()), '/vendor/') === false) {
        $phpFiles[] = $f->getPathname();
    }
}
sort($phpFiles);
foreach ($phpFiles as $f) {
    [$rc, $out] = run([PHP_BINARY, '-l', $f]);
    check(substr($f, strlen($root) + 1), $rc === 0, $rc === 0 ? '' : $out);
}
foreach (array_merge(glob(__DIR__ . '/*.sh'), glob($www . '/lib/*.sh')) as $file) {
    [$rc, $out] = run([$bash, '-n', str_replace('\\', '/', $file)]);
    check('bash -n + LF ' . basename($file), $rc === 0 && !str_contains(file_get_contents($file), "\r"), $out);
}

// 2) Pure-function contracts (util.php).
echo "[2] util.php / notify.php units\n";
$GLOBALS['CFG'] = ['trust_cf_header' => false, 'trusted_proxies' => []];
require $www . '/inc/util.php';
require $www . '/inc/connection.php';

$rules = file_get_contents($www . '/.htaccess');
preg_match('~<FilesMatch "([^"]+)">[ \r\n]+Require all denied~', $rules, $fileRule);
preg_match_all('~^RewriteRule (\S+) (\S+) \[([^]]+)\]~m', $rules, $rewrite, PREG_SET_ORDER);
check('Apache requires mod_rewrite and independently denies inc and lib', !str_contains($rules, '<IfModule')
    && trim(file_get_contents($www . '/inc/.htaccess')) === 'Require all denied'
    && trim(file_get_contents($www . '/lib/.htaccess')) === 'Require all denied');
foreach (['README'=>'deny','README.md'=>'deny','README_may'=>'slug','_promo'=>'slug','i.GIF'=>'pixel',
    'i.gif'=>'pixel','favicon.ico'=>'file','inc/config.php'=>'deny','geoip/dbip-city.mmdb'=>'deny',
    'lib/setup.sh'=>'deny','vendor/autoload.php'=>'deny','.htaccess'=>'deny','composer.json'=>'deny',
    'error.log'=>'deny','admin/_common.php'=>'deny','admin/'=>'file','fp.php'=>'file','robots.txt'=>'file'] as $path=>$expected) {
    $route = preg_match('~' . $fileRule[1] . '~', basename($path)) ? 'deny' : 'file';
    if ($route === 'file') {
        foreach ($rewrite as [, $pattern, $target, $flags]) {
            if (!preg_match('~' . $pattern . '~' . (str_contains($flags, 'NC') ? 'i' : ''), $path)) continue;
            if (in_array('F', explode(',', $flags), true)) $route = 'deny';
            elseif ($target === 'index.php') $route = request_slug('/'.$path) === null ? 'pixel' : 'slug';
            break;
        }
    }
    $slug = request_slug('/'.$path);
    check('Apache /'.$path.' → '.$expected, $route === $expected && ($slug === null
        || in_array(strtolower($slug), RESERVED_SLUGS, true) === ($expected !== 'slug')));
}
$passFile = tempnam(sys_get_temp_dir(), 'iplog_pass_');
file_put_contents($passFile, " with spaces \r\n");
check('DB password preserves spaces', db_password(['pass_file'=>$passFile]) === ' with spaces ');
unlink($passFile);
$log = tempnam(sys_get_temp_dir(), 'iplog_db_');
$old = ini_set('error_log', $log);
try {
    db_password(['pass_file'=>$passFile]);
    check('missing pass_file rejected', false);
} catch (RuntimeException $e) {
    check('missing pass_file rejected with safe diagnostic', str_contains(file_get_contents($log), 'db pass_file missing'));
} finally {
    ini_set('error_log', $old);
    unlink($log);
}

check('tg_escape apostrophe → &#039; (Telegram-safe), not &apos;',
    tg_escape("O'Brien") === 'O&#039;Brien');
check('redact_query masks secret value, keeps marker',
    redact_query('msg=user42&token=sekret') === 'msg=user42&token=REDACTED');
$ipad = parse_ua('Mozilla/5.0 (iPad; CPU OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1');
check('parse_ua iPad → tablet + iOS', $ipad['device'] === 'tablet' && str_starts_with($ipad['os'], 'iOS'), json_encode($ipad));
$atab = parse_ua('Mozilla/5.0 (Linux; Android 13; SM-X710) Chrome/122.0 Safari/537.36');
check('parse_ua Android tablet (no "Mobile") → tablet', $atab['device'] === 'tablet');
$long = parse_ua('Mozilla/5.0 (Windows NT ' . str_repeat('1', 200) . ') Chrome/' . str_repeat('9', 200));
check('parse_ua cuts UA-copied browser_v/os to the visits columns (40/80)',
    strlen($long['browser_v']) <= 40 && strlen($long['os']) <= 80, json_encode($long));

$GLOBALS['CFG']['trusted_proxies'] = ['10.0.0.0/8'];
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_X_REAL_IP'] = '6.6.6.6';
check('client_ip ignores client-spoofable X-Real-IP behind a trusted proxy', client_ip() === '10.0.0.1', client_ip());
$_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 203.0.113.7';
check('client_ip takes the right-most untrusted XFF hop', client_ip() === '203.0.113.7', client_ip());
check('outside proxy hop still flagged', looks_like_proxy(all_request_headers()));
foreach (['', 'foo', '0x', '+1', '00', ' 0', '8/2', '33', "8\n"] as $mask) {
    check('reject malformed mask ' . json_encode($mask), !ip_in_cidr('10.0.0.1', '10.0.0.0/'.$mask));
}
check('exact, IPv6, non-byte prefixes and mapped networks', ip_in_cidr('::ffff:10.0.0.1', '10.0.0.1')
    && ip_in_cidr('10.0.0.1', '::ffff:10.0.0.0/104') && !ip_in_cidr('10.0.0.1','::ffff:10.0.0.0/95')
    && ip_in_cidr('2001:db8:0:1::1','2001:db8::/63') && !ip_in_cidr('2001:db8:0:2::1','2001:db8::/63'));
foreach (['bad', '', 'unknown'] as $part) {
    $_SERVER['HTTP_X_FORWARDED_FOR'] = "203.0.113.7, $part, 10.1.2.3";
    check('unparseable XFF stops trust traversal', client_ip() === '10.0.0.1');
}
$_SERVER['HTTP_X_FORWARDED_FOR'] = '::ffff:203.0.113.7, 10.1.2.3';
check('trusted proxies alone are not a proxy signal', client_ip() === '203.0.113.7' && !looks_like_proxy(all_request_headers()));
$_SERVER['HTTP_CF_CONNECTING_IP'] = '2001:db8::7';
check('CF must be explicitly trusted', client_ip() === '203.0.113.7');
$GLOBALS['CFG']['trust_cf_header'] = true;
check('trusted CF value wins', client_ip() === '2001:db8::7');
$_SERVER['REMOTE_ADDR'] = '::ffff:192.0.2.1';
check('direct peer ignores forwarded identities', client_ip() === '192.0.2.1' && looks_like_proxy(all_request_headers()));
unset($_SERVER['HTTP_CF_CONNECTING_IP']);
unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_X_FORWARDED_FOR']);
$GLOBALS['CFG']['trusted_proxies'] = [];
foreach (['cookie','authorization','proxy-authorization','x-api-key','x-auth-token','x-amz-security-token',
    'x-csrf-token','x-xsrf-token','api-key','x-access-token','x-session-token','x-api-token','private-token',
    'cf-access-jwt-assertion','cf-access-client-secret','x-forwarded-authorization'] as $header) {
    $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $header))] = 'SECRET';
}
$_SERVER['HTTP_SEC_CH_UA'] = 'test';
check('credential headers excluded, normal hints retained', !in_array('SECRET', all_request_headers(), true)
    && all_request_headers()['sec-ch-ua'] === 'test');
foreach (['X-Amz-Signature','X-Amz-Credential','X-Goog-Signature','refresh_token','id_token','auth_token',
    'api-key','client_secret','phpsessid','jwt','rlkey','user[password]','+token','%20token','a%255Bkey%255D'] as $key) {
    check('mask ' . $key, redact_query($key . '=SECRET') === $key . '=REDACTED');
}
check('leading space userinfo removed, ordinary markers retained',
    redact_url(' https://name:SECRET@example.com?lang=ru&sid=1&issue=may&monkey=2') === 'https://example.com?lang=ru&sid=1&issue=may&monkey=2');
check('proxy/CLI and unknown UA are not desktop visits', parse_ua('Firefox/11 GoogleImageProxy')['browser'] === 'GoogleImageProxy'
    && parse_ua('python-requests/2.0')['browser'] === 'python-requests' && parse_ua('curl/8.1')['device'] === ''
    && strlen(parse_ua('python-' . str_repeat('a',100) . '/1.0')['browser']) === 40
    && parse_ua('')['device'] === '' && parse_ua('Linux Chrome/123 bot')['device'] === '');
check('URL grammar handles UTF-8 paths, IDNs, backslashes, IPv6 and forbidden schemes',
    normalized_url('https://example.org/я?q=ю#б') === 'https://example.org/%D1%8F?q=%D1%8E#%D0%B1'
    && safe_url('https://пример.рф/') === function_exists('idn_to_ascii')
    && !safe_url('javascript:alert(1)') && !safe_url('https://example.org/a b') && !safe_url('http://test.org/a\b')
    && local_target_slug('https://links.example.com/other\..\loop','https://links.example.com') === 'loop'
    && local_target_slug('https://[2001:0db8::1]/loop','https://[2001:db8::1]') === 'loop');

// Telegram rejects (400, notification lost) text over 4096 UTF-16 code units.
require $www . '/inc/notify.php';
$checkDisabledTelegram = <<<'PHP'
require $argv[1];
foreach ([['token' => '', 'chat_id' => 'example'], ['token' => 'example', 'chat_id' => '']] as $settings) {
    $GLOBALS['CFG']['tg'] = $settings;
    if (tg_send('test') !== false) exit(1);
}
PHP;
[$rc, $out] = run([PHP_BINARY, '-d', 'disable_functions=curl_init', '-r', $checkDisabledTelegram, $www . '/inc/notify.php']);
check('skip Telegram without making a network request if either setting is empty', $rc === 0, $out);
$u16 = fn(string $s): int => intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
$visit = array_fill_keys(['slug', 'request_path', 'query_string', 'headers_json', 'country_code', 'city',
    'region', 'country_name', 'asn_org', 'asn', 'is_proxy', 'browser', 'browser_v', 'os', 'device',
    'accept_lang', 'referer', 'target_url'], null) + ['kind' => 'pixel', 'ip_str' => '203.0.113.7'];
$msg = format_visit_message(['accept_lang' => str_repeat('😀', 2100)] + $visit);
check('TG message ≤ 4096 UTF-16 units with emoji (2 units each)', $u16($msg) <= 4096, $u16($msg) . ' units');
$msg = format_visit_message(['request_path' => '/' . str_repeat('a', 5000) . '.gif'] + $visit);
check('TG message ≤ 4096 UTF-16 units with a huge pixel path', $u16($msg) <= 4096, $u16($msg) . ' units');
$msg = format_fingerprint_followup(1, ['headless_score' => 1, 'headless_signals' => str_repeat('x', 60000),
    'cpu_cores' => null, 'memory_gb' => null]);
check('fp follow-up ≤ 4096 UTF-16 units with huge headless_signals', $u16($msg) <= 4096, $u16($msg) . ' units');
$msg = format_fingerprint_followup(1, ['cpu_cores' => null, 'memory_gb' => null],
    ['sec-ch-ua-arch' => '"x86"', 'sec-ch-ua-bitness' => '"64"']);
check('fp follow-up arch joins bitness with "/" like the visit message', str_contains($msg, 'arch=x86/64'), $msg);

echo "[3] input and maintenance regressions\n";
[$rc, $out] = run([PHP_BINARY, '-d', 'max_execution_time=30', __DIR__ . '/regressions.php']);
check('input regressions (including generated click JavaScript)', $rc === 0, $out);
$maintenance = str_replace('\\', '/', __DIR__ . '/maintenance.sh');
putenv('PHP_BINARY=' . str_replace('\\', '/', PHP_BINARY));
[$rc, $out] = run([$bash, $maintenance]);
check('maintenance regressions (30 s per scenario)', $rc === 0, $out);

echo $fail === 0 ? "\nALL PASS\n" : "\n$fail FAILURE(S)\n";
exit($fail === 0 ? 0 : 1);
