#!/bin/bash
# Setup and post-deploy step: fix permissions, init DB schema. The admin
# password is set only on first install (config.php still holds the
# '<bcrypt-hash>' placeholder) or when ADMIN_PASS=... is passed, so re-running
# after a code deploy keeps the current password. Idempotent.
set -euo pipefail

ROOT=$(dirname -- "$(dirname -- "$(realpath -- "$0")")")
ETC=/etc
LOG_DIR=/var/log/ip_logger
ADMIN_PASS=${ADMIN_PASS:-}
admin_args=()
if [ -n "${ADMIN_USER:-}" ]; then admin_args+=(-- "$ADMIN_USER"); fi
GENERATED=

updater="$ROOT/lib/mmdb_update.sh"
if [[ "$updater" == *$'\n'* || "$updater" == *$'\r'* ]]; then
    printf '%s\n' 'The application path must fit on one cron line.' >&2
    exit 1
fi
cron_updater=${updater//\'/\'\\\'\'}
cron_updater=${cron_updater//%/\\%}

if [ ! -r "$ROOT/inc/config.php" ]; then
    printf 'Missing or unreadable config: %s/inc/config.php\n' "$ROOT" >&2
    exit 1
fi

install -d -o root -g root -m 700 "$ETC/ip_logger"
exec 9< "$ETC/ip_logger"
flock -x -w 30 9

# Code deployed by root must not be handed back to the web account. Preserve
# modes and groups, and leave secrets and the GeoIP data untouched.
find "$ROOT" \( -path "$ROOT/geoip" -o -path "$ROOT/inc/config.php" -o -path "$ROOT/.iplog_db_pass" \) \
    -prune -o -exec chown -h root {} +
if [ -L "$ROOT/geoip" ]; then
    printf '%s\n' 'Refusing a symlink for the writable GeoIP directory.' >&2
    exit 1
fi
if [ -d "$ROOT/geoip" ]; then
    chown -h www-data "$ROOT/geoip"
else
    install -d -o www-data -g www-data -m 750 "$ROOT/geoip"
fi

# Bootstrap needs a writable error log even when schema initialization fails.
install -d -o www-data -g adm -m 750 "$LOG_DIR"
runuser -u www-data -- php -r 'require $argv[1]; db_init_schema();' "$ROOT/inc/bootstrap.php"

if [ -z "$ADMIN_PASS" ]; then
    status=$(php "$ROOT/lib/set_admin.php" --status)
    if [ "$status" = placeholder ]; then
        ADMIN_PASS=$(openssl rand -hex 16)
        GENERATED=1
    elif [ "$status" != configured ]; then
        printf '%s\n' 'Could not determine the effective admin password status.' >&2
        exit 1
    fi
fi

# Persist a generated password BEFORE its hash is written to config. With
# `set -e` any later failure aborts the script; saving the
# only copy of the secret first means an aborted run can never leave the owner
# with a new hash they have no password for. A stale file from a run that failed
# before the hash was applied is harmless: the placeholder is still in place, so
# the next run regenerates and overwrites it.
if [ -n "$GENERATED" ]; then
    (umask 077; printf '%s\n' "$ADMIN_PASS" > "$ETC/ip_logger/admin_pass")
fi

if [ -n "$ADMIN_PASS" ]; then
    # Via env, not argv: argv is visible to every local user in `ps`.
    IPLOG_ADMIN_PASS="$ADMIN_PASS" php "$ROOT/lib/set_admin.php" "${admin_args[@]}"
fi

cron="$ETC/cron.d/ip_logger_mmdb"
logrotate="$ETC/logrotate.d/ip_logger"
stages=()
destinations=("$cron" "$logrotate")
publishing=0
cleanup_jobs() {
    local result=$? i stage dest
    for i in "${!stages[@]}"; do
        stage=${stages[i]}
        dest=${destinations[i]}
        if [ "$publishing" -eq 1 ]; then
            if [ -f "$stage/previous" ]; then
                if ! mv -fT -- "$stage/previous" "$dest"; then
                    printf 'Could not restore %s; backup kept at %s/previous\n' "$dest" "$stage" >&2
                    continue
                fi
            else
                rm -f -- "$dest" || result=1
            fi
        fi
        rm -f -- "$stage/new" "$stage/previous" || result=1
        rmdir -- "$stage" || result=1
    done
    exit "$result"
}
trap cleanup_jobs EXIT
trap 'exit 1' HUP INT TERM

# Prepare files on their destination filesystems before publishing either one.
for dest in "${destinations[@]}"; do
    if [ -L "$dest" ] || { [ -e "$dest" ] && [ ! -f "$dest" ]; }; then
        printf 'Expected a regular file at %s\n' "$dest" >&2
        exit 1
    fi
    stage=$(mktemp -d "${dest%/*}/.iplog.XXXXXXXXXX")
    stages+=("$stage")
    if [ -f "$dest" ]; then cp -p -- "$dest" "$stage/previous"; fi
done
printf '%s\n' '# Refresh on the 2nd and retry missing monthly databases on days 3–5.' \
    "17 4 2-5 * * www-data /bin/bash '$cron_updater' --scheduled" > "${stages[0]}/new"

# PHP error log (inc/bootstrap.php). Outside /var/log/apache2, where www-data
# cannot create files; `su` is required by logrotate for a non-root-owned dir.
cat > "${stages[1]}/new" <<'EOF'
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
for stage in "${stages[@]}"; do
    chown root:root "$stage/new"
    chmod 644 "$stage/new"
done
publishing=1
mv -fT -- "${stages[0]}/new" "$cron"
mv -fT -- "${stages[1]}/new" "$logrotate"
publishing=0

if [ -n "$GENERATED" ]; then
    # Password already saved above (before the hash was applied); never to stdout:
    # deploy output ends up in logs and session transcripts.
    echo 'Admin login initialized. Initial password file: /etc/ip_logger/admin_pass'
elif [ -n "$ADMIN_PASS" ]; then
    echo 'Admin password set from ADMIN_PASS'
else
    echo "admin password unchanged (pass ADMIN_PASS=... to set a new one)"
fi
