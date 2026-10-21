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
echo "[2] util.php units\n";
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

echo $fail === 0 ? "\nALL PASS\n" : "\n$fail FAILURE(S)\n";
exit($fail === 0 ? 0 : 1);
