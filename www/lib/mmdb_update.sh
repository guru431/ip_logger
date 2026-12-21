#!/bin/bash
# Refresh dbip mmdb files as www-data, never as root.
set -euo pipefail

LIB_DIR=$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")
GEO_DIR="${LIB_DIR%/*}/geoip"
VALIDATOR="$LIB_DIR/check_mmdb.php"
LOG_TAG="ip_logger_mmdb"
mode=${1:-manual}
if [ "$#" -gt 1 ] || { [ "$mode" != manual ] && [ "$mode" != --scheduled ]; }; then
    printf '%s\n' 'Usage: mmdb_update.sh [--scheduled]' >&2
    exit 2
fi

if [ "$(id -u)" -eq 0 ]; then
    printf '%s\n' 'Run this updater as www-data, not root.' >&2
    exit 1
fi

exec 9< "$GEO_DIR"
if flock -n -E 75 9; then
    M=$(date +%Y-%m)
else
    status=$?
    if [ "$status" -eq 75 ]; then exit 0; fi
    exit "$status"
fi

failed=0
report() {
    if ! logger -t "$LOG_TAG" "$1"; then
        printf '%s: %s\n' "$LOG_TAG" "$1" >&2
        failed=1
    fi
}

# Recover from interrupted runs after acquiring the same lock used by writers.
# Do not follow links or remove nested and unexpected files.
if ! find -P "$GEO_DIR" -mindepth 1 -maxdepth 1 -type d -uid "$EUID" \
    -name '.update.??????????' -mmin +1440 -exec "$BASH" -c '
        status=0
        for abandoned; do
            if ! find -P "$abandoned" -mindepth 1 -maxdepth 1 -type f \
                \( -name city.mmdb -o -name asn.mmdb -o -name month \) -delete ||
                ! rmdir -- "$abandoned"; then
                status=1
            fi
        done
        exit "$status"
    ' bash {} +; then
    report 'failed to clean abandoned update staging'
    failed=1
fi

# Private, unpredictable staging on the destination filesystem keeps promotion
# atomic and prevents following a pre-created staging symlink.
umask 022
staging=$(mktemp -d "$GEO_DIR/.update.XXXXXXXXXX")
trap 'rm -f -- "$staging/city.mmdb" "$staging/asn.mmdb" "$staging/month"; rmdir -- "$staging"' EXIT

# city and asn are independent downloads: a failed one must not skip the other.
for kind in city asn; do
    url="https://download.db-ip.com/free/dbip-${kind}-lite-${M}.mmdb.gz"
    tmp="${staging}/${kind}.mmdb"
    final="${GEO_DIR}/dbip-${kind}.mmdb"
    stamp="${GEO_DIR}/.${kind}.month"
    if [ "$mode" = --scheduled ] && [ -s "$final" ] && [ -r "$stamp" ] && [ "$(< "$stamp")" = "$M" ]; then
        continue
    fi

    if curl -sfL -m 90 "$url" | gunzip > "$tmp"; then
        if php "$VALIDATOR" "$tmp" "$kind"; then
            if bytes=$(wc -c < "$tmp") && printf '%s\n' "$M" > "$staging/month" && mv -fT -- "$tmp" "$final"; then
                if mv -fT -- "$staging/month" "$stamp"; then
                    report "ok ${kind} $bytes bytes"
                else
                    report "failed to record successful ${kind} update"
                    failed=1
                fi
            else
                report "failed to publish ${kind} — kept previous"
                failed=1
            fi
        else
            report "invalid ${kind} (Reader validation failed) — kept previous"
            failed=1
        fi
    else
        report "fail ${kind} $url"
        failed=1
    fi
done
exit $failed
