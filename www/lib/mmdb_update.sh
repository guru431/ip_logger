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
    M=$(date -u +%Y-%m 9>&-)
else
    status=$?
    if [ "$status" -eq 75 ]; then exit 0; fi
    exit "$status"
fi

failed=0
report() {
    if ! logger -t "$LOG_TAG" "$1" 9>&-; then
        printf '%s: %s\n' "$LOG_TAG" "$1" >&2
        failed=1
    fi
}

# Recover from interrupted runs after acquiring the same lock used by writers.
# Do not follow links or remove nested and unexpected files.
if ! find -P "$GEO_DIR" -mindepth 1 -maxdepth 1 -type d -uid "$EUID" \
    -name '.update.??????????' -mmin +60 -exec "$BASH" -c '
        status=0
        for abandoned; do
            if ! find -P "$abandoned" -mindepth 1 -maxdepth 1 -type f \
                \( -name city.mmdb -o -name asn.mmdb -o -name month -o -name archive.gz -o -name error \) -delete ||
                ! rmdir -- "$abandoned"; then
                status=1
            fi
        done
        exit "$status"
    ' bash {} + 9>&-; then
    report 'failed to clean abandoned update staging'
    failed=1
fi

# Private, unpredictable staging on the destination filesystem keeps promotion
# atomic and prevents following a pre-created staging symlink.
umask 022
staging=$(mktemp -d "$GEO_DIR/.update.XXXXXXXXXX" 9>&-)
trap 'rm -f -- "$staging/city.mmdb" "$staging/asn.mmdb" "$staging/month" "$staging/archive.gz" "$staging/error" 9>&-; rmdir -- "$staging" 9>&-' EXIT
trap 'exit 1' HUP INT TERM

download_mmdb() {
    local limit=$((256 * 1024 * 1024)) unpack_status=0
    curl -q -fsSL --proto '=https' --proto-redir '=https' --max-redirs 5 \
        --max-filesize 134217728 --connect-timeout 15 --speed-time 30 --speed-limit 10240 \
        --max-time 300 --retry 2 --retry-delay 5 --output "$staging/archive.gz" "$url" || return 1
    # head can give gunzip SIGPIPE at the cap. Check size before handling pipefail.
    gunzip -c "$staging/archive.gz" | head -c "$((limit + 1))" > "$tmp" || unpack_status=$?
    bytes=$(wc -c < "$tmp") || return 1
    if [ "$bytes" -gt "$limit" ]; then
        printf 'Unpacked database exceeds size limit\n' >&2
        return 1
    fi
    [ "$unpack_status" -eq 0 ] || return 1
    php "$VALIDATOR" "$tmp" "$kind"
}

# city and asn are independent downloads: a failed one must not skip the other.
for kind in city asn; do
    url="https://download.db-ip.com/free/dbip-${kind}-lite-${M}.mmdb.gz"
    tmp="${staging}/${kind}.mmdb"
    final="${GEO_DIR}/dbip-${kind}.mmdb"
    stamp="${GEO_DIR}/.${kind}.month"
    if [ "$mode" = --scheduled ] && [ -s "$final" ] && [ -r "$stamp" ] && [ "$(< "$stamp")" = "$M" ]; then
        continue
    fi

    if ! download_mmdb 9>&- 2>"$staging/error"; then
        reason='download or validation failed'
        while IFS= read -r line; do
            if [ -n "$line" ]; then reason=$line; break; fi
        done < "$staging/error"
        report "fail $kind $M: ${reason:0:240}"
        failed=1
    elif ! printf '%s\n' "$M" > "$staging/month" || ! mv -fT -- "$tmp" "$final" 9>&-; then
        report "failed to publish $kind — kept previous"
        failed=1
    elif ! mv -fT -- "$staging/month" "$stamp" 9>&-; then
        report "failed to record successful $kind update"
        failed=1
    else
        report "ok $kind $bytes bytes"
    fi
done
if [ "$mode" = --scheduled ] && [ "$failed" -ne 0 ] && [ "$(date -u +%d 9>&-)" = 05 ]; then
    printf 'ip_logger: GeoIP update failed on the last scheduled attempt for %s. Check %s in syslog.\n' "$M" "$LOG_TAG" >&2
fi
exit $failed
