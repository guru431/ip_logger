#!/bin/bash
# Offline updater and setup regressions in separate temporary fixtures.
set -euo pipefail
mode=${1:-all}
updater_scenarios=(--updater-validation --updater-publication --updater-scheduled)
setup_scenarios=(--setup-replay --setup-failures --setup-credentials)
case "$mode" in
    --updater-validation|--updater-publication|--updater-scheduled|--setup-replay|--setup-failures|--setup-credentials) shift ;;
    *)
        case "$mode" in
            --updater) shift; scenarios=("${updater_scenarios[@]}") ;;
            --setup) shift; scenarios=("${setup_scenarios[@]}") ;;
            *) scenarios=("${updater_scenarios[@]}" "${setup_scenarios[@]}") ;;
        esac
        # Scenarios use private fixtures and can run concurrently.
        status=0
        pids=()
        for scenario in "${scenarios[@]}"; do
            timeout 30 "$BASH" "$0" "$scenario" "$@" &
            pids+=("$!")
        done
        for index in "${!pids[@]}"; do
            wait "${pids[index]}" || {
                printf 'FAIL: %s exited %s\n' "${scenarios[index]}" "$?" >&2
                status=1
            }
        done
        exit "$status" ;;
esac
project=$(dirname "$(dirname "$(realpath "$0")")")
tmp_parent=${TMPDIR:-/tmp}
if [[ "$OSTYPE" == msys* || "$OSTYPE" == cygwin* ]]; then tmp_parent=$(cygpath -u "$tmp_parent"); fi
fixture=$(mktemp -d "$tmp_parent/iplog-maintenance.XXXXXXXXXX")
trap 'rm -rf -- "$fixture"' EXIT
trap 'exit 1' HUP INT TERM
mkdir "$fixture/geoip" "$fixture/bin" "$fixture/lib"
export IPLOG_TEST_GEO="$fixture/geoip" IPLOG_TEST_CANARY="$fixture/canary"
export IPLOG_TEST_PAYLOAD="$fixture/payload" IPLOG_TEST_LOG="$fixture/log"
export IPLOG_TEST_MODE=ok
export IPLOG_TEST_DOWNLOADS="$fixture/downloads" IPLOG_TEST_INCOMPATIBLE="$fixture/incompatible.mmdb"
IPLOG_TEST_REAL_FLOCK=$(command -v flock || true)
export IPLOG_TEST_REAL_FLOCK
real_php=${PHP_BINARY:-$(command -v php)}
if [[ "$OSTYPE" == msys* || "$OSTYPE" == cygwin* ]]; then real_php=$(cygpath -u "$real_php"); fi
PATH="$(dirname "$real_php"):$PATH"
export PATH
if [ -z "$IPLOG_TEST_REAL_FLOCK" ]; then printf '  SKIP real flock unavailable, using lock fixture\n'; fi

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
--updater-*)
# Run under a fixture root, using the real MaxMind reader from the checkout.
script=$(< "${1:-$project/www/lib/mmdb_update.sh}")
validator_line='VALIDATOR="$LIB_DIR/check_mmdb.php"'
script=${script/"$validator_line"/"VALIDATOR=\"$project/www/lib/check_mmdb.php\""}
# Exercise the real gunzip | head pipeline without writing 256 MiB in smoke.
script=${script/'256 * 1024 * 1024'/'64 * 1024'}
printf '%s\n' "$script" > "$fixture/lib/mmdb_update.sh"
export IPLOG_TEST_SCRIPT="$fixture/lib/mmdb_update.sh"
export IPLOG_TEST_FIXTURES="$project/tests/fixtures"

curl() {
    printf '%s\n' "${@: -1}" >> "$IPLOG_TEST_DOWNLOADS"
    [[ "$*" == *"--proto =https --proto-redir =https"* && "$*" == *"--max-filesize "* && "$*" == *"--retry 2"* ]] || return 1
    local archive="${*: -2:1}"
    if [[ "$*" == *dbip-city-* ]]; then
        case "$IPLOG_TEST_MODE" in
            interrupt) kill -TERM "$BASHPID"; return 1 ;;
            fail) printf 'synthetic download failure\n' >&2; return 22 ;;
            badgzip) printf 'not gzip' > "$archive"; return 0 ;;
            truncated) gzip -c "$IPLOG_TEST_FIXTURES/city.mmdb" | head -c -8 > "$archive"; return ;;
            oversized) head -c 2097152 /dev/zero | gzip -1 > "$archive"; return ;;
            invalid) printf 'not an MMDB' | gzip > "$archive"; return 0 ;;
        esac
        gzip -c "$IPLOG_TEST_FIXTURES/city.mmdb" > "$archive"
    elif [ "$IPLOG_TEST_MODE" = incompatible ]; then
        gzip -c "$IPLOG_TEST_INCOMPATIBLE" > "$archive"
    else
        gzip -c "$IPLOG_TEST_FIXTURES/asn.mmdb" > "$archive"
    fi
}
logger() {
    if [[ "$IPLOG_TEST_MODE" = logfail && "$*" = *'ok city'* ]]; then return 44; fi
    printf '%s\n' "$*" >> "$IPLOG_TEST_LOG"
}
stat() { printf 'stat unavailable\n' >&2; return 1; }
id() { printf '%s\n' "${IPLOG_TEST_UID:-33}"; }
date() {
    case "$*" in
        '-u +%Y-%m') printf '2026-12\n' ;;
        '-u +%d') printf '%s\n' "${IPLOG_TEST_DAY:-02}" ;;
        *) return 1 ;;
    esac
}
export -f curl logger stat id date
    ;;
esac

case "$mode" in
--updater-validation)
printf 'MaxMind.com' > "$IPLOG_TEST_PAYLOAD"
head -c 100000 /dev/zero >> "$IPLOG_TEST_PAYLOAD"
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
if IPLOG_TEST_MODE=badgzip bash "$IPLOG_TEST_SCRIPT"; then exit 1; fi
grep -q 'fail city .*gzip' "$IPLOG_TEST_LOG"
grep -qx 'previous city' "$IPLOG_TEST_GEO/dbip-city.mmdb"
cmp "$IPLOG_TEST_FIXTURES/asn.mmdb" "$IPLOG_TEST_GEO/dbip-asn.mmdb"
printf '  ok   malformed and wrong-type bases fail validation and the updater keeps the working file\n'
# A missing gzip trailer can leave a complete, otherwise valid MMDB.
if IPLOG_TEST_MODE=truncated bash "$IPLOG_TEST_SCRIPT"; then exit 1; fi
grep -qx 'previous city' "$IPLOG_TEST_GEO/dbip-city.mmdb"
if IPLOG_TEST_MODE=oversized bash "$IPLOG_TEST_SCRIPT"; then exit 1; fi
grep -q 'fail city .*Unpacked database exceeds size limit' "$IPLOG_TEST_LOG" || {
    cat "$IPLOG_TEST_LOG" >&2
    exit 1
}
grep -qx 'previous city' "$IPLOG_TEST_GEO/dbip-city.mmdb"
printf '  ok   updater rejects truncated gzip and reports oversized databases despite SIGPIPE\n'
    ;;

--updater-publication)
"$real_php" -r 'file_put_contents($argv[2], str_replace("GeoLite2-ASN", "TestData-ASN", file_get_contents($argv[1])));' \
    "$IPLOG_TEST_FIXTURES/asn.mmdb" "$IPLOG_TEST_INCOMPATIBLE"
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
grep -q 'TestData-ASN' "$IPLOG_TEST_LOG" || { cat "$IPLOG_TEST_LOG" >&2; exit 1; }
printf '  ok   publishing, logger and app-incompatible MMDB failures preserve independent updates\n'
    ;;

--updater-scheduled)
printf 'previous city\n' > "$IPLOG_TEST_GEO/dbip-city.mmdb"
IPLOG_TEST_MODE=fail
if bash "$IPLOG_TEST_SCRIPT" --scheduled 2>"$fixture/update-error"; then exit 1; fi
[ ! -s "$fixture/update-error" ]
if IPLOG_TEST_DAY=05 bash "$IPLOG_TEST_SCRIPT" --scheduled 2>"$fixture/update-error"; then exit 1; fi
grep -q 'last scheduled attempt' "$fixture/update-error"
grep -q 'synthetic download failure' "$IPLOG_TEST_LOG"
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

if IPLOG_TEST_MODE=interrupt bash "$IPLOG_TEST_SCRIPT"; then exit 1; fi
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
printf 'partial archive\n' > "$abandoned/archive.gz"
touch -d '2 hours ago' "$abandoned" "$unrelated"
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
esac

case "$mode" in
--setup-*)
# Replay setup without privileges, DB access, or writes to actual /etc paths.
site="$fixture/site with space"
setup="$site/lib/setup.sh"
mkdir -p "$site/lib" "$site/inc" "$site/vendor" "$fixture/etc/cron.d" "$fixture/etc/logrotate.d"
: > "$site/vendor/autoload.php"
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
printf 'db password fixture\n' > "$site/.iplog_db_pass"
printf 'code fixture\n' > "$site/lib/mmdb_update.sh"
install() {
    printf 'install %s\n' "$*" >> "$IPLOG_TEST_LOG"
    mkdir -p "${@: -1}"
}
sudo() { return 127; }
runuser() {
    [ "$#" -eq 8 ] || return 1
    [ -z "${ADMIN_PASS:-}" ] && [ -z "${IPLOG_ADMIN_PASS:-}" ] || return 1
    if { : <&9; } 2>/dev/null || read -r; then return 1; fi
    [ "$1 $2 $3 $4" = '-u www-data -- php' ] || return 1
    shift 4
    [ "$1" = '-r' ] || return 1
    [[ "$2" == *'db_init_schema();'* ]] || return 1
    [ "$3" = "$IPLOG_TEST_SITE/inc/bootstrap.php" ] || return 1
    [ "$4" = "$IPLOG_TEST_LOG_DIR" ] || return 1
    if [ -f "$3" ]; then "$IPLOG_TEST_REAL_PHP" "$@"; return; fi
    printf 'schema init as www-data\n' >> "$IPLOG_TEST_LOG"
    return "${IPLOG_TEST_SCHEMA_FAIL:-0}"
}
php() {
    [ "$1" = "$IPLOG_TEST_SITE/lib/set_admin.php" ] || return 1
    if { : <&9; } 2>/dev/null; then return 1; fi
    if [ "${2:-}" != --status ]; then
        [ -n "$IPLOG_ADMIN_PASS" ] || return 1
        printf 'admin password set\n' >> "$IPLOG_TEST_LOG"
        if [ "${IPLOG_TEST_ADMIN_FAIL:-0}" = 1 ]; then return 1; fi
    fi
    "$IPLOG_TEST_REAL_PHP" "$@"
}
chmod() { printf '%s\n' "$*" >> "$IPLOG_TEST_LOG"; command chmod "$@"; }
export -f install sudo runuser php chmod
export IPLOG_TEST_SITE="$site" IPLOG_TEST_ETC="$fixture/etc" IPLOG_TEST_LOG_DIR="$fixture/logs" IPLOG_TEST_REAL_PHP="$real_php"
script=$(< "$project/www/lib/setup.sh")
script=${script/'ETC=/etc'/'ETC="$IPLOG_TEST_ETC"'}
script=${script/'LOG_DIR=/var/log/ip_logger'/'LOG_DIR="$IPLOG_TEST_LOG_DIR"'}
printf '%s\n' "$script" > "$setup"
    ;;
esac

case "$mode" in
--setup-replay)
if [[ "$OSTYPE" == linux* && "$EUID" -eq 0 ]]; then
    # Let the www-data subprocess traverse the fixture to read config.php.
    chmod 711 "$fixture"
    cp "$site/inc/config.php" "$site/inc/config.saved"
    cat > "$site/inc/config.php" <<'EOF'
<?php
if (posix_geteuid() === 0 || getenv('ADMIN_PASS') !== false || getenv('IPLOG_ADMIN_PASS') !== false
    || fgets(STDIN) !== false) exit(9);
fwrite(STDERR,"synthetic startup warning\n");
return require __DIR__.'/config.saved';
EOF
    [ "$(ADMIN_PASS=hidden IPLOG_ADMIN_PASS=hidden PATH="$fixture/bin" "$real_php" "$site/lib/set_admin.php" --status <<< 'hidden')" = configured ]
    mv "$site/inc/config.saved" "$site/inc/config.php"
    printf '  ok   set_admin reads config as www-data with a restricted PATH\n'
else
    printf '  SKIP set_admin privilege drop requires Linux root and www-data\n'
fi
: > "$IPLOG_TEST_LOG"
bash "$setup" > /dev/null
grep -qx 'schema init as www-data' "$IPLOG_TEST_LOG"
printf '  ok   setup initializes schema as www-data without sudo\n'
grep -Fqx "17 4 2-5 * * www-data /bin/bash '$site/lib/mmdb_update.sh' --scheduled" "$fixture/etc/cron.d/ip_logger_mmdb"
grep -Fqx "install -d -o www-data -g www-data -m 750 $site/geoip" "$IPLOG_TEST_LOG"
grep -q -- "-h root .*$site/lib/mmdb_update.sh" "$IPLOG_TEST_LOG"
if grep -E "^-h root .*$site/(inc/config\.php|\.iplog_db_pass|geoip)" "$IPLOG_TEST_LOG"; then exit 1; fi
grep -q 'maxsize 20M' "$fixture/etc/logrotate.d/ip_logger"
[ "$(grep -c '^644 .*\.iplog\..*/new$' "$IPLOG_TEST_LOG")" = 2 ]
if [[ "$OSTYPE" == linux* ]]; then
    for file in "$fixture/etc/cron.d/ip_logger_mmdb" "$fixture/etc/logrotate.d/ip_logger"; do
        [ "$(stat -c '%a' "$file")" = 644 ]
    done
    mv "$site/geoip" "$site/geo.original"
    ln -s "$site/geo.original" "$site/geoip"
    if bash "$setup" > "$fixture/setup-output" 2>&1; then exit 1; fi
    unlink "$site/geoip"
    mv "$site/geo.original" "$site/geoip"
    mv "$site/inc/config.php" "$site/inc/config.saved"
    ln -s "$site/inc/config.saved" "$site/inc/config.php"
    if bash "$setup" > "$fixture/setup-output" 2>&1; then exit 1; fi
    if "$real_php" "$site/lib/set_admin.php" --status > "$fixture/setup-output" 2>&1; then exit 1; fi
    unlink "$site/inc/config.php"
    mv "$site/inc/config.saved" "$site/inc/config.php"
else
    printf '  SKIP POSIX permissions and symlinks require Linux\n'
fi
bash "$setup" > /dev/null
grep -Fqx -- "-h www-data $site/geoip" "$IPLOG_TEST_LOG"
if ADMIN_USER=new bash "$setup" > "$fixture/setup-output" 2>&1; then exit 1; else [ "$?" = 2 ]; fi
printf '<?php function db_init_schema(){throw new RuntimeException("SENSITIVE", 123);}\n' > "$site/inc/bootstrap.php"
mkdir "$fixture/logs/error.log"
if bash "$setup" > "$fixture/setup-output" 2>&1; then exit 1; fi
grep -q 'Expected writable regular error.log' "$fixture/setup-output"
rmdir "$fixture/logs/error.log"
if bash "$setup" > "$fixture/setup-output" 2>&1; then exit 1; fi
grep -q 'Schema init failed: RuntimeException code=123' "$fixture/setup-output"
if grep -q SENSITIVE "$fixture/setup-output"; then exit 1; fi
rm "$site/inc/bootstrap.php"
if grep -E "(www-data.*$site/lib|^[0-9]{3} .*$site)" "$IPLOG_TEST_LOG"; then
    printf 'FAIL: setup made web code writable or changed shared-tree modes\n' >&2
    exit 1
fi
grep -q 'db password fixture' "$site/.iplog_db_pass"
grep -q installed "$site/inc/config.php"
[ ! -e "$fixture/etc/ip_logger/admin_pass" ]
if grep -qx 'admin password set' "$IPLOG_TEST_LOG"; then exit 1; fi
printf '  ok   setup installs an unprivileged cron and preserves secrets/shared modes\n'
    ;;

--setup-failures)
printf 'working cron\n' > "$fixture/etc/cron.d/ip_logger_mmdb"
printf 'working logrotate\n' > "$fixture/etc/logrotate.d/ip_logger"
if IPLOG_TEST_FAIL_JOB=1 bash "$setup" > "$fixture/setup-output" 2>&1; then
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
if bash "$setup" > "$fixture/setup-output" 2>&1; then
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
        IPLOG_TEST_SCHEMA_FAIL=1 bash "$setup" > "$fixture/setup-output" 2>&1 || result=$?
    else
        ADMIN_PASS=fixture-pass IPLOG_TEST_ADMIN_FAIL=1 bash "$setup" > "$fixture/setup-output" 2>&1 || result=$?
    fi
    [ "$result" -ne 0 ]
    [ ! -e "$fixture/etc/cron.d/ip_logger_mmdb" ]
    [ ! -e "$fixture/etc/logrotate.d/ip_logger" ]
    printf '  ok   %s failure leaves recurring jobs uninstalled\n' "$failure"
done
    ;;

--setup-credentials)
# An explicit password removes any obsolete generated password file.
mkdir -- "$fixture/etc/ip_logger"
: > "$IPLOG_TEST_LOG"
printf 'obsolete\n' > "$fixture/etc/ip_logger/admin_pass"
ADMIN_PASS=fixture-pass IPLOG_ADMIN_PASS=secret bash "$setup" > "$fixture/setup-output" 2>&1 <<< 'stdin-secret'
[ ! -e "$fixture/etc/ip_logger/admin_pass" ]
if IPLOG_ADMIN_PASS="$(printf '%073d' 1)" "$real_php" "$site/lib/set_admin.php" > "$fixture/setup-output" 2>&1; then exit 1; fi
grep -q '72 bytes' "$fixture/setup-output"
"$real_php" -r '$c = require $argv[1]; exit(!($c["admin"]["user"] === "owner" && password_verify("fixture-pass", $c["admin"]["pass_hash"]) && $c["metadata"]["pass_hash"] === "unrelated"));' "$site/inc/config.php"
grep -Fq "// 'pass_hash' => '<bcrypt-hash>'" "$site/inc/config.php"
printf 'fixture-new\n' | "$real_php" "$site/lib/set_admin.php" -- "O'Brien" > "$fixture/setup-output" 2>&1
"$real_php" -r '$c = require $argv[1]; exit(!($c["admin"]["user"] === "O\x27Brien" && password_verify("fixture-new", $c["admin"]["pass_hash"])));' "$site/inc/config.php"
printf "<?php return ['admin' => ['user' => 'owner', 'pass_hash' => 'first', 'pass_hash' => 'second']];\n" > "$site/inc/config.php"
cp "$site/inc/config.php" "$fixture/ambiguous-config"
if IPLOG_ADMIN_PASS=fixture-new "$real_php" "$site/lib/set_admin.php" > "$fixture/setup-output" 2>&1; then exit 1; fi
cmp "$fixture/ambiguous-config" "$site/inc/config.php"
printf '  ok   active admin credentials change, commented values stay intact, and login changes only when explicit\n'

# First install saves the generated password privately before applying its hash.
printf "<?php return ['admin' => ['user' => 'owner', 'pass_hash' => '<bcrypt-hash>']];\n" > "$site/inc/config.php"
: > "$IPLOG_TEST_LOG"
bash "$setup" > "$fixture/setup-output" 2>&1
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
