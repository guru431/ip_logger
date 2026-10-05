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
        if [ -s "$tmp" ]; then
            mv -f "$tmp" "$final"
            chown www-data:www-data "$final"
            chmod 644 "$final"
            logger -t "$LOG_TAG" "ok ${kind} $(stat -c%s "$final") bytes"
        else
            rm -f "$tmp"
            logger -t "$LOG_TAG" "empty ${kind}"
            failed=1
        fi
    else
        rm -f "$tmp"
        logger -t "$LOG_TAG" "fail ${kind} $url"
        failed=1
    fi
done
exit $failed
