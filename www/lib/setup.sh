#!/bin/bash
# Setup and post-deploy step: fix permissions, init DB schema. The admin
# password is set only on first install (config.php still holds the
# '<bcrypt-hash>' placeholder) or when ADMIN_PASS=... is passed, so re-running
# after a code deploy keeps the current password. Idempotent.
set -euo pipefail

ROOT=/var/www/ip_logger
ADMIN_USER=${ADMIN_USER:-admin}
ADMIN_PASS=${ADMIN_PASS:-}
GENERATED=

if [ -z "$ADMIN_PASS" ] && grep -qF "'<bcrypt-hash>'" "$ROOT/inc/config.php"; then
    ADMIN_PASS=$(openssl rand -hex 16)
    GENERATED=1
fi

# Persist a generated password BEFORE its hash is written to config. With
# `set -e` any later failure (chmod, schema init) aborts the script; saving the
# only copy of the secret first means an aborted run can never leave the owner
# with a new hash they have no password for. A stale file from a run that failed
# before the hash was applied is harmless: the placeholder is still in place, so
# the next run regenerates and overwrites it.
if [ -n "$GENERATED" ]; then
    install -d -m 700 /etc/ip_logger
    (umask 077; printf '%s\n' "$ADMIN_PASS" > /etc/ip_logger/admin_pass)
fi

if [ -n "$ADMIN_PASS" ]; then
    # Via env, not argv: argv is visible to every local user in `ps`.
    IPLOG_ADMIN_PASS="$ADMIN_PASS" php "$ROOT/lib/set_admin.php" "$ADMIN_USER"
fi

# permissions
chown -R www-data:www-data "$ROOT"
find "$ROOT" -type d -exec chmod 750 {} \;
find "$ROOT" -type f -name '*.php' -exec chmod 640 {} \;
chmod 644 "$ROOT/i.gif" "$ROOT/robots.txt" "$ROOT/.htaccess"
chmod 600 "$ROOT/.iplog_db_pass" "$ROOT/inc/config.php"
chmod +x "$ROOT/lib/"*.sh
chmod o+x /var/www "$ROOT"

# PHP error log (inc/bootstrap.php). Outside /var/log/apache2, where www-data
# cannot create files; `su` is required by logrotate for a non-root-owned dir.
install -d -o www-data -g adm -m 750 /var/log/ip_logger
cat > /etc/logrotate.d/ip_logger <<'EOF'
/var/log/ip_logger/*.log {
    weekly
    rotate 8
    compress
    delaycompress
    missingok
    notifempty
    su www-data adm
    create 0640 www-data adm
}
EOF

# init schema
sudo -u www-data php -r 'require "/var/www/ip_logger/inc/bootstrap.php"; db_init_schema();'

if [ -n "$GENERATED" ]; then
    # Password already saved above (before the hash was applied); never to stdout:
    # deploy output ends up in logs and session transcripts.
    echo "admin '$ADMIN_USER' created at https://links.example.com/admin/ — password: sudo cat /etc/ip_logger/admin_pass"
elif [ -n "$ADMIN_PASS" ]; then
    echo "admin '$ADMIN_USER' password set from ADMIN_PASS"
else
    echo "admin password unchanged (pass ADMIN_PASS=... to set a new one)"
fi
