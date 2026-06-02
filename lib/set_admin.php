<?php
// Usage: php set_admin.php <user> <password>
// Updates /var/www/ip_logger/inc/config.php in-place.
$cfgFile = '/var/www/ip_logger/inc/config.php';
$user = $argv[1] ?? null;
$pass = $argv[2] ?? null;
if (!$user || !$pass) { fwrite(STDERR, "usage: set_admin.php <user> <password>\n"); exit(1); }

$hash = password_hash($pass, PASSWORD_BCRYPT);
$src = file_get_contents($cfgFile);
if ($src === false) { fwrite(STDERR, "cannot read $cfgFile\n"); exit(1); }

$cnt1 = $cnt2 = 0;
$out = preg_replace_callback(
    "/'pass_hash'\s*=>\s*'[^']*'/m",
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
            "/'user'\s*=>\s*'[^']*'/",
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

if (file_put_contents($cfgFile, $out) === false) { fwrite(STDERR, "cannot write $cfgFile\n"); exit(1); }

echo "OK: admin=$user pass set, hash=" . substr($hash, 0, 18) . "...\n";
