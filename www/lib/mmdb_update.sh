#!/bin/bash
# Refresh dbip mmdb files. Run monthly as www-data, never as root.
set -euo pipefail

GEO_DIR="/var/www/ip_logger/geoip"
M=$(date +%Y-%m)
LOG_TAG="ip_logger_mmdb"

if [ "$(id -u)" -eq 0 ]; then
    printf '%s\n' 'Run this updater as www-data, not root.' >&2
    exit 1
fi

# Private, unpredictable staging on the destination filesystem keeps promotion
# atomic and prevents following a pre-created staging symlink.
umask 022
staging=$(mktemp -d "$GEO_DIR/.update.XXXXXXXXXX")
trap 'rm -f -- "$staging/city.mmdb" "$staging/asn.mmdb"; rmdir -- "$staging"' EXIT

# city and asn are independent downloads: a failed one must not skip the other.
failed=0
for kind in city asn; do
    url="https://download.db-ip.com/free/dbip-${kind}-lite-${M}.mmdb.gz"
    tmp="${staging}/${kind}.mmdb"
    final="${GEO_DIR}/dbip-${kind}.mmdb"

    if curl -sfL -m 90 "$url" | gunzip > "$tmp"; then
        # A 200 + valid gzip does not mean valid content: a provider error page
        # gzipped would unpack fine and overwrite the working DB. Require the
        # MaxMind-DB metadata marker ("MaxMind.com") and a plausible size before
        # publishing. Files are created as www-data:0644 inside the private
        # directory, so the atomic mv exposes no wrong-permission window.
        if [ "$(stat -c%s "$tmp")" -ge 100000 ] && grep -qa 'MaxMind.com' "$tmp"; then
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
