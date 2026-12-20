#!/bin/bash
# Offline updater and setup regressions in separate temporary fixtures.
set -euo pipefail
mode=${1:-all}
if [[ "$mode" == --updater || "$mode" == --setup ]]; then
    shift
else
    status=0
    timeout 30 "$BASH" "$0" --updater "$@" || status=1
    timeout 30 "$BASH" "$0" --setup || status=1
    exit "$status"
fi
project=$(dirname "$(dirname "$(realpath "$0")")")
tmp_parent=${TMPDIR:-/tmp}
if [[ "$OSTYPE" == msys* || "$OSTYPE" == cygwin* ]]; then tmp_parent=$(cygpath -u "$tmp_parent"); fi
fixture=$(mktemp -d "$tmp_parent/iplog-maintenance.XXXXXXXXXX")
trap 'rm -rf -- "$fixture"' EXIT
mkdir "$fixture/geoip" "$fixture/bin"
export IPLOG_TEST_GEO="$fixture/geoip" IPLOG_TEST_CANARY="$fixture/canary"
export IPLOG_TEST_PAYLOAD="$fixture/payload" IPLOG_TEST_LOG="$fixture/log"
export IPLOG_TEST_MODE=ok
export IPLOG_TEST_DOWNLOADS="$fixture/downloads" IPLOG_TEST_INCOMPATIBLE="$fixture/incompatible.mmdb"
IPLOG_TEST_REAL_FLOCK=$(command -v flock || true)
export IPLOG_TEST_REAL_FLOCK
real_php=$(command -v php)

flock() {
    if [ "$IPLOG_TEST_MODE" = locked ]; then return 75; fi
    if [ -n "$IPLOG_TEST_REAL_FLOCK" ]; then "$IPLOG_TEST_REAL_FLOCK" "$@"; fi
}
mv() {
    if [[ "$IPLOG_TEST_MODE" = publishfail && "${*: -1}" = */dbip-city.mmdb ]]; then return 45; fi
    if [[ "${IPLOG_TEST_FAIL_JOB:-0}" = 1 && "${3:-}" = */new && "${4:-}" = */logrotate.d/ip_logger ]]; then return 46; fi
    if [[ "${3:-}" = */new ]]; then printf 'publish %s\n' "$4" >> "$IPLOG_TEST_LOG"; fi
    /usr/bin/mv "$@"
}
export -f flock mv
cat > "$fixture/bin/chown" <<'EOF'
#!/bin/bash
printf '%s\n' "$*" >> "$IPLOG_TEST_LOG"
EOF
chmod +x "$fixture/bin/chown"
export PATH="$fixture/bin:$PATH"

case "$mode" in
--updater)
# Substitute only the fixed deployment path, leaving the production body intact.
script=$(< "${1:-$project/www/lib/mmdb_update.sh}")
script=${script/'GEO_DIR="/var/www/ip_logger/geoip"'/'GEO_DIR="$IPLOG_TEST_GEO"'}
validator_line='VALIDATOR="$(dirname "$(realpath "$0")")/check_mmdb.php"'
script=${script/"$validator_line"/"VALIDATOR=\"$project/www/lib/check_mmdb.php\""}
printf '%s\n' "$script" > "$fixture/updater.sh"
export IPLOG_TEST_SCRIPT="$fixture/updater.sh"
printf 'MaxMind.com' > "$IPLOG_TEST_PAYLOAD"
head -c 100000 /dev/zero >> "$IPLOG_TEST_PAYLOAD"
export IPLOG_TEST_FIXTURES="$project/tests/fixtures"
"$real_php" -r 'file_put_contents($argv[2], str_replace("GeoLite2-ASN", "TestData-ASN", file_get_contents($argv[1])));' \
    "$project/tests/fixtures/asn.mmdb" "$IPLOG_TEST_INCOMPATIBLE"

curl() {
    printf '%s\n' "${@: -1}" >> "$IPLOG_TEST_DOWNLOADS"
    if [[ "$*" == *dbip-city-* ]]; then
        case "$IPLOG_TEST_MODE" in
            fail) return 22 ;;
            invalid) printf 'not an MMDB'; return 0 ;;
        esac
        cat "$IPLOG_TEST_FIXTURES/city.mmdb"
    elif [ "$IPLOG_TEST_MODE" = incompatible ]; then
        cat "$IPLOG_TEST_INCOMPATIBLE"
    else
        cat "$IPLOG_TEST_FIXTURES/asn.mmdb"
    fi
}
gunzip() { cat; }
logger() {
    if [[ "$IPLOG_TEST_MODE" = logfail && "$*" = *'ok city'* ]]; then return 44; fi
    printf '%s\n' "$*" >> "$IPLOG_TEST_LOG"
}
stat() { printf 'stat unavailable\n' >&2; return 1; }
id() { printf '%s\n' "${IPLOG_TEST_UID:-33}"; }
date() { [ "$*" = '+%Y-%m' ] && printf '2026-12\n'; }
export -f curl gunzip logger stat id date

printf 'untouched\n' > "$IPLOG_TEST_CANARY"
# Source in the same shell whose $$ is used for the old predictable filename.
result=0
bash -c '
    for kind in city asn; do
        link="$IPLOG_TEST_GEO/dbip-${kind}.mmdb.tmp.$$"
        if [[ "$OSTYPE" == msys* || "$OSTYPE" == cygwin* ]]; then
            # Windows may copy instead of symlinking. Hard links are available
            # without elevation and reproduce the same staging overwrite.
            ln "$IPLOG_TEST_CANARY" "$link"
        else
            ln -s "$IPLOG_TEST_CANARY" "$link"
        fi
        test "$IPLOG_TEST_CANARY" -ef "$link" || exit 1
    done
    source "$IPLOG_TEST_SCRIPT"
' || result=$?
if ! printf 'untouched\n' | cmp -s - "$IPLOG_TEST_CANARY"; then
    printf 'FAIL: predictable staging link overwrote the canary\n' >&2
    exit 1
fi
[ "$result" -eq 0 ] || { printf 'FAIL: updater exited %s\n' "$result" >&2; exit 1; }
cmp "$IPLOG_TEST_FIXTURES/city.mmdb" "$IPLOG_TEST_GEO/dbip-city.mmdb"
cmp "$IPLOG_TEST_FIXTURES/asn.mmdb" "$IPLOG_TEST_GEO/dbip-asn.mmdb"
printf '  ok   staging links cannot overwrite another file\n'
for kind in city asn; do
    bytes=$(wc -c < "$IPLOG_TEST_GEO/dbip-${kind}.mmdb")
    grep -Eq "ok ${kind} +${bytes//[[:space:]]/} bytes$" "$IPLOG_TEST_LOG"
done
printf '  ok   updater logs exact byte counts without GNU stat\n'

for malformed in "$IPLOG_TEST_PAYLOAD" "$IPLOG_TEST_FIXTURES/asn.mmdb"; do
    if "$real_php" "$project/www/lib/check_mmdb.php" "$malformed" city 2> "$fixture/update-error"; then
        printf 'FAIL: validator accepted %s as City\n' "$malformed" >&2
        exit 1
    fi
done
printf 'previous city\n' > "$IPLOG_TEST_GEO/dbip-city.mmdb"
printf 'previous ASN\n' > "$IPLOG_TEST_GEO/dbip-asn.mmdb"
if IPLOG_TEST_MODE=invalid bash "$IPLOG_TEST_SCRIPT" 2> "$fixture/update-error"; then
    printf '%s\n' 'FAIL: invalid City download returned success' >&2
    exit 1
fi
[ "$(< "$IPLOG_TEST_GEO/dbip-city.mmdb")" = 'previous city' ]
cmp "$IPLOG_TEST_FIXTURES/asn.mmdb" "$IPLOG_TEST_GEO/dbip-asn.mmdb"
printf '  ok   malformed and wrong-type bases fail validation and the updater keeps the working file\n'
for IPLOG_TEST_MODE in publishfail logfail; do
    printf 'previous city\n' > "$IPLOG_TEST_GEO/dbip-city.mmdb"
    : > "$IPLOG_TEST_DOWNLOADS"
    if bash "$IPLOG_TEST_SCRIPT" 2> "$fixture/update-error"; then
        printf 'FAIL: %s returned success\n' "$IPLOG_TEST_MODE" >&2
        exit 1
    fi
    if ! grep -q 'dbip-asn-' "$IPLOG_TEST_DOWNLOADS"; then
        printf 'FAIL: %s did not attempt ASN\n' "$IPLOG_TEST_MODE" >&2
        cat "$fixture/update-error" "$IPLOG_TEST_DOWNLOADS" >&2
        exit 1
    fi
    if [ "$IPLOG_TEST_MODE" = publishfail ]; then
        grep -qx 'previous city' "$IPLOG_TEST_GEO/dbip-city.mmdb" || { printf '%s\n' 'FAIL: publication changed City' >&2; exit 1; }
    else
        if ! grep -q 'ip_logger_mmdb: ok city' "$fixture/update-error"; then
            printf '%s\n' 'FAIL: logger fallback produced no City status' >&2
            cat "$fixture/update-error" "$IPLOG_TEST_LOG" >&2
            exit 1
        fi
    fi
done
IPLOG_TEST_MODE=incompatible
printf 'previous ASN\n' > "$IPLOG_TEST_GEO/dbip-asn.mmdb"
if bash "$IPLOG_TEST_SCRIPT" 2> "$fixture/update-error"; then
    printf '%s\n' 'FAIL: updater accepted an incompatible ASN database' >&2
    cat "$fixture/update-error" "$IPLOG_TEST_LOG" >&2
    exit 1
fi
grep -qx 'previous ASN' "$IPLOG_TEST_GEO/dbip-asn.mmdb" || { cat "$fixture/update-error" >&2; exit 1; }
grep -q 'TestData-ASN' "$fixture/update-error" || { cat "$fixture/update-error" >&2; exit 1; }
printf '  ok   publishing, logger and app-incompatible MMDB failures preserve independent updates\n'

rm -f -- "$IPLOG_TEST_GEO/.city.month" "$IPLOG_TEST_GEO/.asn.month"
printf 'previous city\n' > "$IPLOG_TEST_GEO/dbip-city.mmdb"
IPLOG_TEST_MODE=fail
if bash "$IPLOG_TEST_SCRIPT" --scheduled; then exit 1; fi
[ "$(< "$IPLOG_TEST_GEO/dbip-city.mmdb")" = 'previous city' ]
[ ! -e "$IPLOG_TEST_GEO/.city.month" ]
[ -s "$IPLOG_TEST_GEO/.asn.month" ]
: > "$IPLOG_TEST_DOWNLOADS"
IPLOG_TEST_MODE=ok bash "$IPLOG_TEST_SCRIPT" --scheduled
[ "$(wc -l < "$IPLOG_TEST_DOWNLOADS")" -eq 1 ]
grep -q 'dbip-city-' "$IPLOG_TEST_DOWNLOADS"
cmp "$IPLOG_TEST_FIXTURES/asn.mmdb" "$IPLOG_TEST_GEO/dbip-asn.mmdb"
: > "$IPLOG_TEST_DOWNLOADS"
IPLOG_TEST_MODE=ok bash "$IPLOG_TEST_SCRIPT" --scheduled
IPLOG_TEST_MODE=locked bash "$IPLOG_TEST_SCRIPT"
[ ! -s "$IPLOG_TEST_DOWNLOADS" ]
export IPLOG_TEST_MODE=ok
printf '  ok   scheduled retry fetches only the missing monthly database and skips a busy updater\n'

if compgen -G "$IPLOG_TEST_GEO/.update.*" > /dev/null; then
    printf 'FAIL: staging directory was not cleaned\n' >&2
    exit 1
fi
printf '  ok   updater cleans private staging after success and failures\n'

abandoned="$IPLOG_TEST_GEO/.update.a123456789"
recent="$IPLOG_TEST_GEO/.update.b123456789"
unrelated="$IPLOG_TEST_GEO/.update-not-staging"
mkdir -- "$abandoned" "$recent" "$unrelated"
printf 'partial data\n' > "$abandoned/city.mmdb"
touch -d '2 days ago' "$abandoned" "$unrelated"
IPLOG_TEST_MODE=locked bash "$IPLOG_TEST_SCRIPT" --scheduled
[ -f "$abandoned/city.mmdb" ]
bash "$IPLOG_TEST_SCRIPT" --scheduled
if [ -e "$abandoned" ] || [ ! -d "$recent" ] || [ ! -d "$unrelated" ]; then
    printf 'FAIL: updater did not limit recovery to abandoned staging\n' >&2
    exit 1
fi
printf '  ok   updater reclaims abandoned staging only after acquiring the lock\n'

if IPLOG_TEST_UID=0 bash "$IPLOG_TEST_SCRIPT" > "$fixture/root-output" 2>&1; then
    printf 'FAIL: updater accepted execution as root\n' >&2
    exit 1
fi
grep -q 'Run this updater as www-data, not root' "$fixture/root-output"
printf '  ok   updater refuses privileged execution\n'
    ;;

--setup)
# Replay setup without privileges, DB access, or writes to actual /etc paths.
site="$fixture/site with space"
mkdir -p "$site/lib" "$site/inc" "$fixture/etc/cron.d" "$fixture/etc/logrotate.d"
cat > "$site/inc/config.php" <<'EOF'
<?php
return [
    'metadata' => ['pass_hash' => 'unrelated'],
    'admin' => [
        // 'pass_hash' => '<bcrypt-hash>',
        'user' => 'owner',
        'pass_hash' => 'installed',
    ],
];
EOF
cp "$project/www/lib/set_admin.php" "$site/lib/set_admin.php"
if [[ "$OSTYPE" == linux* && "$EUID" -eq 0 ]]; then
    # Let the www-data subprocess traverse the fixture to read config.php.
    chmod 711 "$fixture"
    [ "$(PATH="$fixture/bin" "$real_php" "$site/lib/set_admin.php" --status)" = configured ]
    printf '  ok   set_admin reads config as www-data with a restricted PATH\n'
fi
printf 'db password fixture\n' > "$site/.iplog_db_pass"
printf 'code fixture\n' > "$site/lib/mmdb_update.sh"
install() {
    printf 'install %s\n' "$*" >> "$IPLOG_TEST_LOG"
    mkdir -p "${@: -1}"
}
sudo() { return 127; }
runuser() {
    [ "$#" -eq 7 ] || return 1
    [ "$1 $2 $3 $4" = '-u www-data -- php' ] || return 1
    shift 4
    [ "$1" = '-r' ] || return 1
    [ "$2" = 'require $argv[1]; db_init_schema();' ] || return 1
    [ "$3" = "$IPLOG_TEST_SITE/inc/bootstrap.php" ] || return 1
    printf 'schema init as www-data\n' >> "$IPLOG_TEST_LOG"
    return "${IPLOG_TEST_SCHEMA_FAIL:-0}"
}
php() {
    [ "$1" = "$IPLOG_TEST_SITE/lib/set_admin.php" ] || return 1
    if [ "${2:-}" != --status ]; then
        [ -n "$IPLOG_ADMIN_PASS" ] || return 1
        printf 'admin password set\n' >> "$IPLOG_TEST_LOG"
        if [ "${IPLOG_TEST_ADMIN_FAIL:-0}" = 1 ]; then return 1; fi
    fi
    "$IPLOG_TEST_REAL_PHP" "$@"
}
chmod() { printf '%s\n' "$*" >> "$IPLOG_TEST_LOG"; }
export -f install sudo runuser php chmod
export IPLOG_TEST_SITE="$site" IPLOG_TEST_ETC="$fixture/etc" IPLOG_TEST_LOG_DIR="$fixture/logs" IPLOG_TEST_REAL_PHP="$real_php"
script=$(< "$project/www/lib/setup.sh")
script=${script/'ROOT=/var/www/ip_logger'/'ROOT="$IPLOG_TEST_SITE"'}
script=${script/'ETC=/etc'/'ETC="$IPLOG_TEST_ETC"'}
script=${script/'LOG_DIR=/var/log/ip_logger'/'LOG_DIR="$IPLOG_TEST_LOG_DIR"'}
printf '%s\n' "$script" > "$fixture/setup.sh"
: > "$IPLOG_TEST_LOG"
bash "$fixture/setup.sh" > /dev/null
grep -qx 'schema init as www-data' "$IPLOG_TEST_LOG"
printf '  ok   setup initializes schema as www-data without sudo\n'
grep -Fqx '17 4 2-5 * * www-data /bin/bash /var/www/ip_logger/lib/mmdb_update.sh --scheduled' "$fixture/etc/cron.d/ip_logger_mmdb"
grep -q -- "-h root .*$site/lib/mmdb_update.sh" "$IPLOG_TEST_LOG"
if grep -E "(www-data.*$site/lib|^[0-9]{3} .*$site)" "$IPLOG_TEST_LOG"; then
    printf 'FAIL: setup made web code writable or changed application file modes\n' >&2
    exit 1
fi
grep -q 'db password fixture' "$site/.iplog_db_pass"
grep -q installed "$site/inc/config.php"
[ ! -e "$fixture/etc/ip_logger/admin_pass" ]
if grep -qx 'admin password set' "$IPLOG_TEST_LOG"; then exit 1; fi
printf '  ok   setup installs an unprivileged cron and preserves secrets and application file modes\n'

printf 'working cron\n' > "$fixture/etc/cron.d/ip_logger_mmdb"
printf 'working logrotate\n' > "$fixture/etc/logrotate.d/ip_logger"
if IPLOG_TEST_FAIL_JOB=1 bash "$fixture/setup.sh" > "$fixture/setup-output" 2>&1; then
    printf '%s\n' 'FAIL: setup accepted the second job publication failure' >&2
    cat "$fixture/setup-output" "$IPLOG_TEST_LOG" >&2
    exit 1
fi
grep -qx 'working cron' "$fixture/etc/cron.d/ip_logger_mmdb"
grep -qx 'working logrotate' "$fixture/etc/logrotate.d/ip_logger"
if compgen -G "$fixture/etc/*/.iplog.*" >/dev/null; then exit 1; fi
printf '  ok   publication failure restores existing cron and logrotate files\n'

rm "$fixture/etc/cron.d/ip_logger_mmdb" "$fixture/etc/logrotate.d/ip_logger"
mv "$site/inc/config.php" "$site/inc/config.saved"
: > "$IPLOG_TEST_LOG"
if bash "$fixture/setup.sh" > "$fixture/setup-output" 2>&1; then
    printf 'FAIL: setup accepted a missing config\n' >&2
    exit 1
fi
[ ! -s "$IPLOG_TEST_LOG" ]
[ ! -e "$fixture/etc/cron.d/ip_logger_mmdb" ]
[ ! -e "$fixture/etc/logrotate.d/ip_logger" ]
mv "$site/inc/config.saved" "$site/inc/config.php"
printf '  ok   missing config aborts setup before system changes\n'

for failure in schema admin; do
    : > "$IPLOG_TEST_LOG"
    result=0
    if [ "$failure" = schema ]; then
        IPLOG_TEST_SCHEMA_FAIL=1 bash "$fixture/setup.sh" > "$fixture/setup-output" 2>&1 || result=$?
    else
        ADMIN_PASS=fixture-pass IPLOG_TEST_ADMIN_FAIL=1 bash "$fixture/setup.sh" > "$fixture/setup-output" 2>&1 || result=$?
    fi
    [ "$result" -ne 0 ]
    [ ! -e "$fixture/etc/cron.d/ip_logger_mmdb" ]
    [ ! -e "$fixture/etc/logrotate.d/ip_logger" ]
    printf '  ok   %s failure leaves recurring jobs uninstalled\n' "$failure"
done

# First install saves the generated password privately before applying its hash.
ADMIN_PASS=fixture-pass bash "$fixture/setup.sh" > "$fixture/setup-output" 2>&1
"$real_php" -r '$c = require $argv[1]; exit(!($c["admin"]["user"] === "owner" && password_verify("fixture-pass", $c["admin"]["pass_hash"]) && $c["metadata"]["pass_hash"] === "unrelated"));' "$site/inc/config.php"
grep -Fq "// 'pass_hash' => '<bcrypt-hash>'" "$site/inc/config.php"
IPLOG_ADMIN_PASS=fixture-new "$real_php" "$site/lib/set_admin.php" -- "O'Brien" > "$fixture/setup-output" 2>&1
"$real_php" -r '$c = require $argv[1]; exit(!($c["admin"]["user"] === "O\x27Brien" && password_verify("fixture-new", $c["admin"]["pass_hash"])));' "$site/inc/config.php"
printf "<?php return ['admin' => ['user' => 'owner', 'pass_hash' => 'first', 'pass_hash' => 'second']];\n" > "$site/inc/config.php"
cp "$site/inc/config.php" "$fixture/ambiguous-config"
if IPLOG_ADMIN_PASS=fixture-new "$real_php" "$site/lib/set_admin.php" > "$fixture/setup-output" 2>&1; then exit 1; fi
cmp "$fixture/ambiguous-config" "$site/inc/config.php"
printf '  ok   active admin credentials change, commented values stay intact, and login changes only when explicit\n'

printf "<?php return ['admin' => ['user' => 'owner', 'pass_hash' => '<bcrypt-hash>']];\n" > "$site/inc/config.php"
: > "$IPLOG_TEST_LOG"
bash "$fixture/setup.sh" > "$fixture/setup-output" 2>&1
grep -qx "install -d -o root -g root -m 700 $fixture/etc/ip_logger" "$IPLOG_TEST_LOG"
[ -s "$fixture/etc/ip_logger/admin_pass" ]
"$real_php" -r '$c = require $argv[1]; exit(!password_verify(trim(file_get_contents($argv[2])), $c["admin"]["pass_hash"]));' \
    "$site/inc/config.php" "$fixture/etc/ip_logger/admin_pass"
if grep -qF "$(< "$fixture/etc/ip_logger/admin_pass")" "$fixture/setup-output"; then
    printf 'FAIL: setup printed the generated password\n' >&2
    exit 1
fi
schema_line=$(grep -n '^schema init as www-data$' "$IPLOG_TEST_LOG" | cut -d: -f1)
admin_line=$(grep -n '^admin password set$' "$IPLOG_TEST_LOG" | cut -d: -f1)
cron_line=$(grep -nF "publish $fixture/etc/cron.d/ip_logger_mmdb" "$IPLOG_TEST_LOG" | cut -d: -f1)
assert_order() {
    [ "$1" -lt "$2" ] || return 1
    [ "$2" -lt "$3" ]
}
assert_order "$schema_line" "$admin_line" "$cron_line"
if assert_order "$admin_line" "$schema_line" "$cron_line"; then exit 1; fi
printf '  ok   successful setup secures the password directory before installing recurring jobs\n'
    ;;
esac
