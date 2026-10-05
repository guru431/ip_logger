#!/bin/bash
# Setup and post-deploy step: fix permissions, init DB schema. The admin
# password is set only on first install (config.php still holds the
# '<bcrypt-hash>' placeholder) or when ADMIN_PASS=... is passed, so re-running
# after a code deploy keeps the current password. Idempotent.
set -euo pipefail

ROOT=/var/www/ip_logger
ADMIN_USER=${ADMIN_USER:-admin}
ADMIN_PASS=${ADMIN_PASS:-}

if [ -z "$ADMIN_PASS" ] && grep -qF "'<bcrypt-hash>'" "$ROOT/inc/config.php"; then
    ADMIN_PASS=$(openssl rand -hex 16)
fi

if [ -n "$ADMIN_PASS" ]; then
    # Via env, not argv: argv is visible to every local user in `ps`.
    HASH=$(ADMIN_PASS="$ADMIN_PASS" php -r 'echo password_hash(getenv("ADMIN_PASS"), PASSWORD_BCRYPT);')

    # Write hash via PHP (handles shell-unsafe characters cleanly).
    # Source uses single-quoted PHP strings, so match those.
    ROOT="$ROOT" HASH="$HASH" ADMIN_USER="$ADMIN_USER" php -r '
$f = getenv("ROOT") . "/inc/config.php";
$c = file_get_contents($f);
$hash = getenv("HASH");
$user = getenv("ADMIN_USER");
// Escape a value for embedding inside a single-quoted PHP string literal.
$q = function($s){ return str_replace(array("\\", "\x27"), array("\\\\", "\\\x27"), $s); };
// preg_replace_callback inserts the replacement literally. A plain preg_replace
// would interpret the bcrypt hash ($2y$10$...) as backreferences ($1/$2/...)
// and corrupt it.
$c = preg_replace_callback(
    "~(.pass_hash.\\s*=>\\s*)\x27[^\x27]*\x27~",
    function($m) use ($hash, $q){ return $m[1] . "\x27" . $q($hash) . "\x27"; },
    $c, 1
);
$c = preg_replace_callback(
    "~(\\[\\s*.user.\\s*=>\\s*)\x27[^\x27]*\x27~U",
    function($m) use ($user, $q){ return $m[1] . "\x27" . $q($user) . "\x27"; },
    $c, 1
);
if (strpos($c, $hash) === false) { fwrite(STDERR, "ERROR: hash not written\n"); exit(1); }
file_put_contents($f, $c);
echo "config.php updated (hash len=" . strlen($hash) . ")\n";
'
fi

# permissions
chown -R www-data:www-data "$ROOT"
find "$ROOT" -type d -exec chmod 750 {} \;
find "$ROOT" -type f -name '*.php' -exec chmod 640 {} \;
chmod 644 "$ROOT/i.gif" "$ROOT/robots.txt" "$ROOT/.htaccess"
chmod 600 "$ROOT/.iplog_db_pass" "$ROOT/inc/config.php"
chmod +x "$ROOT/lib/"*.sh
chmod o+x /var/www "$ROOT"

# init schema
sudo -u www-data php -r 'require "/var/www/ip_logger/inc/bootstrap.php"; db_init_schema();'

if [ -n "$ADMIN_PASS" ]; then
    echo "============================================"
    echo "ADMIN URL:  https://links.example.com/admin/"
    echo "USER:       $ADMIN_USER"
    echo "PASSWORD:   $ADMIN_PASS"
    echo "============================================"
else
    echo "admin password unchanged (pass ADMIN_PASS=... to set a new one)"
fi
