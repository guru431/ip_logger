<?php
// Usage: IPLOG_ADMIN_PASS=secret php set_admin.php <user>
//   (or omit the env var and the password is read interactively from STDIN)
// The password is NEVER taken as a CLI argument, which would leak it via
// `ps aux` and shell history. Updates /var/www/ip_logger/inc/config.php in-place.
$cfgFile = '/var/www/ip_logger/inc/config.php';
$user = $argv[1] ?? null;
if (!$user) { fwrite(STDERR, "usage: IPLOG_ADMIN_PASS=... php set_admin.php <user>\n"); exit(1); }
$pass = getenv('IPLOG_ADMIN_PASS');
if ($pass === false || $pass === '') {
    fwrite(STDERR, "password: ");
    $pass = rtrim((string)fgets(STDIN), "\r\n");
}
if ($pass === '') { fwrite(STDERR, "empty password\n"); exit(1); }

$hash = password_hash($pass, PASSWORD_BCRYPT);
$src = file_get_contents($cfgFile);
if ($src === false) { fwrite(STDERR, "cannot read $cfgFile\n"); exit(1); }

$cnt1 = $cnt2 = 0;
// The value pattern (?:[^'\\]|\\.)* matches an escaped apostrophe (\') inside a
// single-quoted PHP literal, so re-running with a value that contains a quote
// (e.g. a prior user O\'Brien) does not stop at the escaped quote and corrupt
// the file. [^']* alone would leave a stray fragment and produce invalid PHP.
$out = preg_replace_callback(
    "/'pass_hash'\s*=>\s*'(?:[^'\\\\]|\\\\.)*'/m",
    function () use ($hash) { return "'pass_hash' => '" . $hash . "'"; },
    $src, 1, $cnt1
);
// Only replace the FIRST 'user' => '...' inside the 'admin' block.
// Find 'admin' => [ ... ] and patch within.
$out = preg_replace_callback(
    "/('admin'\s*=>\s*\[)([^\]]*)/s",
    function ($m) use ($user, &$cnt2) {
        $body = $m[2];
        // Escape for a single-quoted PHP string literal, then insert via a
        // callback so the value is taken literally (a plain preg_replace would
        // treat $1/\1 in the value as backreferences).
        $uq = str_replace(['\\', "'"], ['\\\\', "\\'"], $user);
        $body = preg_replace_callback(
            "/'user'\s*=>\s*'(?:[^'\\\\]|\\\\.)*'/",
            function () use ($uq) { return "'user' => '" . $uq . "'"; },
            $body, 1, $local
        );
        $cnt2 += $local;
        return $m[1] . $body;
    },
    $out, 1
);

if ($cnt1 !== 1) { fwrite(STDERR, "ERROR: pass_hash not replaced (matches=$cnt1)\n"); exit(2); }
if ($cnt2 !== 1) { fwrite(STDERR, "ERROR: admin user not replaced (matches=$cnt2)\n"); exit(3); }

// Write a temp file next to config.php and rename it over: an interrupted
// write must not leave the site with a truncated config. The new file keeps
// the old owner and mode (www-data, 600) — this script usually runs as root.
umask(077);
$tmp = $cfgFile . '.tmp';
if (file_put_contents($tmp, $out) === false) {
    @unlink($tmp);
    fwrite(STDERR, "cannot write $tmp\n");
    exit(1);
}

// Never publish a config that does not parse: validate the temp file with the
// PHP linter before the atomic rename, so a bad rewrite can't break bootstrap.
exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $lintOut, $lintRc);
if ($lintRc !== 0) {
    @unlink($tmp);
    fwrite(STDERR, "ERROR: generated config failed php -l:\n" . implode("\n", $lintOut) . "\n");
    exit(4);
}

if (!chown($tmp, fileowner($cfgFile)) || !chgrp($tmp, filegroup($cfgFile))
    || !chmod($tmp, fileperms($cfgFile) & 0777)
    || !rename($tmp, $cfgFile)) {
    @unlink($tmp);
    fwrite(STDERR, "cannot write $cfgFile\n");
    exit(1);
}

echo "OK: admin=$user pass set, hash=" . substr($hash, 0, 18) . "...\n";
