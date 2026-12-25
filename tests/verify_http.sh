#!/bin/bash
# No pixel or slug requests. A rejected body cannot claim a visit or send Telegram.
set -euo pipefail
base=${1:-}
base=${base%/}
if [ "$#" -ne 1 ] || ! [[ "$base" =~ ^https://[a-zA-Z0-9.-]+(:[0-9]+)?$ ]]; then
    printf 'Usage: verify_http.sh https://links.example.org\n' >&2
    exit 2
fi
failed=0
tls=()
if [ -n "${CURL_CA_BUNDLE:-}" ]; then tls=(--cacert "$CURL_CA_BUNDLE"); fi
check_http() {
    local path=$1 expected=$2 actual
    shift 2
    if ! actual=$(curl -q -sS "${tls[@]}" --proto '=https' --connect-timeout 4 --max-time 10 \
          -o /dev/null -w '%{http_code}' "$@" "$base$path") || [ "$actual" != "$expected" ]; then
        printf 'FAIL %s: got %s, expected %s\n' "$path" "$actual" "$expected" >&2
        failed=1
    else
        printf '  ok   %s %s\n' "$actual" "$path"
    fi
}
for path in /admin/ /favicon.ico /robots.txt; do check_http "$path" 200; done
check_http /fp.php 405
check_http /fp.php 400 -H 'Content-Type: application/json' --data '{}'
for path in /inc/config.php /geoip/dbip-city.mmdb /vendor/autoload.php /lib/setup.sh \
    /.htaccess /.git/config /composer.json /admin/_common.php /error.log; do
    check_http "$path" 403
done
if [ "$failed" -ne 0 ]; then exit 1; fi
printf 'HTTP PASS\n'
