<?php
// Fast local smoke test for ip_logger. No DB, no network, no browser — those
// belong to manual integration checks (see README.md). Run:
//   php tests/smoke.php
// Exits non-zero on the first failure. Lives in the repo root, NOT in www/, so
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

// 1) php -l every tracked PHP file (would catch a syntax regression on deploy).
echo "[1] php -l\n";
$phpFiles = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($www, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && strtolower($f->getExtension()) === 'php'
        && strpos(str_replace('\\', '/', $f->getPathname()), '/vendor/') === false) {
        $phpFiles[] = $f->getPathname();
    }
}
sort($phpFiles);
foreach ($phpFiles as $f) {
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($f) . ' 2>&1', $o, $rc);
    check(substr($f, strlen($root) + 1), $rc === 0, $rc === 0 ? '' : implode(' ', $o));
    $o = [];
}

// 2) Pure-function contracts (util.php).
echo "[2] util.php / notify.php units\n";
$GLOBALS['CFG'] = ['trust_cf_header' => false, 'trusted_proxies' => []];
require $www . '/inc/util.php';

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
unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_X_FORWARDED_FOR']);
$GLOBALS['CFG']['trusted_proxies'] = [];

// Telegram rejects (400, notification lost) text over 4096 UTF-16 code units.
require $www . '/inc/notify.php';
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

// 3) Generated click JS must be syntactically valid (regression guard for the
//    unclosed-IIFE bug). Needs node; skipped with a warning if absent.
echo "[3] click JS syntax\n";
$src = (string)file_get_contents($www . '/index.php');
if (preg_match('~<script>(.*?)</script>~s', $src, $m)) {
    $js = str_replace(['<?= $vid ?>', '<?= $target_js ?>'], ['123', '"https://e.example/x"'], $m[1]);
    $tmp = sys_get_temp_dir() . '/iplog_click_' . getmypid() . '.js';
    file_put_contents($tmp, $js);
    exec('node --check ' . escapeshellarg($tmp) . ' 2>&1', $o, $rc);
    @unlink($tmp);
    if (stripos(implode(' ', $o), 'not found') !== false || $rc === 127) {
        echo "  skip  node not found — run `node --check` on the generated <script> manually\n";
    } else {
        check('node --check generated click <script>', $rc === 0, implode(' ', $o));
    }
} else {
    check('extract <script> from index.php', false, 'no <script> block found');
}

echo "[4] input and maintenance regressions\n";
exec(escapeshellarg(PHP_BINARY) . ' -d max_execution_time=30 '
    . escapeshellarg(__DIR__ . '/regressions.php') . ' 2>&1', $out, $rc);
check('input regressions', $rc === 0, implode("\n", $out));
$out = [];
$bash = PHP_OS_FAMILY === 'Windows' ? 'C:/Program Files/Git/bin/bash.exe' : '/bin/bash';
$maintenance = str_replace('\\', '/', __DIR__ . '/maintenance.sh');
exec(escapeshellarg($bash) . ' -c ' . escapeshellarg('timeout 30 /bin/bash ' . $maintenance)
    . ' 2>&1', $out, $rc);
check('maintenance regressions (30 s timeout)', $rc === 0, implode("\n", $out));

echo $fail === 0 ? "\nALL PASS\n" : "\n$fail FAILURE(S)\n";
exit($fail === 0 ? 0 : 1);
