#!/bin/bash
# Refresh dbip mmdb files. Run monthly via cron.
set -euo pipefail

GEO_DIR="/var/www/ip_logger/geoip"
M=$(date +%Y-%m)
LOG_TAG="ip_logger_mmdb"

cd "$GEO_DIR"

# city and asn are independent downloads: a failed one must not skip the other.
failed=0
for kind in city asn; do
    url="https://download.db-ip.com/free/dbip-${kind}-lite-${M}.mmdb.gz"
    tmp="${GEO_DIR}/dbip-${kind}.mmdb.tmp.$$"
    final="${GEO_DIR}/dbip-${kind}.mmdb"

    if curl -sfL -m 90 "$url" | gunzip > "$tmp"; then
        # A 200 + valid gzip does not mean valid content: a provider error page
        # gzipped would unpack fine and overwrite the working DB. Require the
        # MaxMind-DB metadata marker ("MaxMind.com") and a plausible size before
        # publishing, and set ownership/mode on the staging file so the atomic
        # mv exposes no wrong-permission window.
        if [ "$(stat -c%s "$tmp")" -ge 100000 ] && grep -qa 'MaxMind.com' "$tmp"; then
            chown www-data:www-data "$tmp"
            chmod 644 "$tmp"
            mv -f "$tmp" "$final"
            logger -t "$LOG_TAG" "ok ${kind} $(stat -c%s "$final") bytes"
        else
            rm -f "$tmp"
            logger -t "$LOG_TAG" "invalid ${kind} (not an MMDB or too small) — kept previous"
            failed=1
        fi
    else
        rm -f "$tmp"
        logger -t "$LOG_TAG" "fail ${kind} $url"
        failed=1
    fi
done
exit $failed
