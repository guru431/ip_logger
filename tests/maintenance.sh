#!/bin/bash
# Offline updater regressions. All writes/downloads stay in a temporary fixture.
set -euo pipefail
project=$(dirname "$(dirname "$(realpath "$0")")")
fixture=$(mktemp -d)
trap 'rm -rf -- "$fixture"' EXIT
mkdir "$fixture/geoip" "$fixture/bin"
export IPLOG_TEST_GEO="$fixture/geoip" IPLOG_TEST_CANARY="$fixture/canary"
export IPLOG_TEST_PAYLOAD="$fixture/payload" IPLOG_TEST_LOG="$fixture/log"
export IPLOG_TEST_MODE=ok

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

cat > "$fixture/bin/curl" <<'EOF'
#!/bin/bash
if [[ "$*" == *dbip-city-* ]]; then
    case "$IPLOG_TEST_MODE" in
        fail) exit 22 ;;
        invalid) printf 'not an MMDB'; exit 0 ;;
        garbage) cat "$IPLOG_TEST_PAYLOAD"; exit 0 ;;
        wrongtype) cat "$IPLOG_TEST_FIXTURES/asn.mmdb"; exit 0 ;;
    esac
    cat "$IPLOG_TEST_FIXTURES/city.mmdb"
else
    cat "$IPLOG_TEST_FIXTURES/asn.mmdb"
fi
EOF
cat > "$fixture/bin/gunzip" <<'EOF'
#!/bin/bash
cat
EOF
cat > "$fixture/bin/logger" <<'EOF'
#!/bin/bash
printf '%s\n' "$*" >> "$IPLOG_TEST_LOG"
EOF
cat > "$fixture/bin/stat" <<'EOF'
#!/bin/bash
printf 'stat unavailable\n' >&2
exit 1
EOF
cat > "$fixture/bin/id" <<'EOF'
#!/bin/bash
# The fixture never performs privileged operations, including on a root runner.
printf '%s\n' "${IPLOG_TEST_UID:-33}"
EOF
cat > "$fixture/bin/chown" <<'EOF'
#!/bin/bash
# Permit running the old updater to reproduce the original staging overwrite.
printf '%s\n' "$*" >> "$IPLOG_TEST_LOG"
exit 0
EOF
chmod +x "$fixture/bin/"*
export PATH="$fixture/bin:$PATH"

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

for IPLOG_TEST_MODE in fail invalid garbage wrongtype; do
    export IPLOG_TEST_MODE
    printf 'previous city\n' > "$IPLOG_TEST_GEO/dbip-city.mmdb"
    printf 'previous ASN\n' > "$IPLOG_TEST_GEO/dbip-asn.mmdb"
    if bash "$IPLOG_TEST_SCRIPT"; then
        printf 'FAIL: %s city download returned success\n' "$IPLOG_TEST_MODE" >&2
        exit 1
    fi
    [ "$(< "$IPLOG_TEST_GEO/dbip-city.mmdb")" = 'previous city' ]
    cmp "$IPLOG_TEST_FIXTURES/asn.mmdb" "$IPLOG_TEST_GEO/dbip-asn.mmdb"
    printf '  ok   %s city keeps previous DB and still updates ASN\n' "$IPLOG_TEST_MODE"
done
if compgen -G "$IPLOG_TEST_GEO/.update.*" > /dev/null; then
    printf 'FAIL: staging directory was not cleaned\n' >&2
    exit 1
fi
printf '  ok   updater cleans private staging after success and failures\n'
if IPLOG_TEST_UID=0 bash "$IPLOG_TEST_SCRIPT" > "$fixture/root-output" 2>&1; then
    printf 'FAIL: updater accepted execution as root\n' >&2
    exit 1
fi
grep -q 'Run this updater as www-data, not root' "$fixture/root-output"
printf '  ok   updater refuses privileged execution\n'

# Replay setup without privileges, DB access, or writes to actual /etc paths.
site="$fixture/site"
mkdir -p "$site/lib" "$site/inc" "$fixture/etc/cron.d" "$fixture/etc/logrotate.d"
printf "<?php return ['admin' => ['pass_hash' => 'installed']];\n" > "$site/inc/config.php"
printf 'db password fixture\n' > "$site/.iplog_db_pass"
printf 'code fixture\n' > "$site/lib/mmdb_update.sh"
cat > "$fixture/bin/install" <<'EOF'
#!/bin/bash
printf 'install %s\n' "$*" >> "$IPLOG_TEST_LOG"
mkdir -p "${@: -1}"
EOF
cat > "$fixture/bin/sudo" <<'EOF'
#!/bin/bash
# Model a minimal Debian host with no sudo, without falling through to the host.
exit 127
EOF
cat > "$fixture/bin/runuser" <<'EOF'
#!/bin/bash
set -euo pipefail
[ "$1 $2 $3 $4" = '-u www-data -- php' ]
shift 4
[ "$#" -eq 2 ] && [ "$1" = '-r' ]
[ "$2" = 'require "/var/www/ip_logger/inc/bootstrap.php"; db_init_schema();' ]
printf 'schema init as www-data\n' >> "$IPLOG_TEST_LOG"
exit "${IPLOG_TEST_SCHEMA_FAIL:-0}"
EOF
cat > "$fixture/bin/php" <<'EOF'
#!/bin/bash
set -euo pipefail
[ "$1" = "$IPLOG_TEST_SITE/lib/set_admin.php" ] && [ "$2" = 'admin' ]
[ -n "$IPLOG_ADMIN_PASS" ]
printf 'admin password set\n' >> "$IPLOG_TEST_LOG"
exit "${IPLOG_TEST_ADMIN_FAIL:-0}"
EOF
cat > "$fixture/bin/chmod" <<'EOF'
#!/bin/bash
printf '%s\n' "$*" >> "$IPLOG_TEST_LOG"
EOF
/usr/bin/chmod +x "$fixture/bin/"*
export IPLOG_TEST_SITE="$site"
script=$(< "$project/www/lib/setup.sh")
script=${script/'ROOT=/var/www/ip_logger'/"ROOT=$site"}
script=${script//\/etc\//"$fixture/etc/"}
script=${script//\/var\/log\//"$fixture/logs/"}
printf '%s\n' "$script" > "$fixture/setup.sh"
: > "$IPLOG_TEST_LOG"
bash "$fixture/setup.sh" > /dev/null
grep -qx 'schema init as www-data' "$IPLOG_TEST_LOG"
printf '  ok   setup initializes schema as www-data without sudo\n'
grep -qx '17 4 2 \* \* www-data /bin/bash /var/www/ip_logger/lib/mmdb_update.sh' "$fixture/etc/cron.d/ip_logger_mmdb"
grep -q -- "-h root .*$site/lib/mmdb_update.sh" "$IPLOG_TEST_LOG"
if grep -E "(www-data.*$site/lib|^[0-9]{3} .*$site)" "$IPLOG_TEST_LOG"; then
    printf 'FAIL: setup made web code writable or changed shared-tree modes\n' >&2
    exit 1
fi
grep -q 'db password fixture' "$site/.iplog_db_pass"
grep -q installed "$site/inc/config.php"
printf '  ok   setup installs an unprivileged cron and preserves secrets/shared modes\n'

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
printf "<?php return ['admin' => ['pass_hash' => '<bcrypt-hash>']];\n" > "$site/inc/config.php"
: > "$IPLOG_TEST_LOG"
bash "$fixture/setup.sh" > "$fixture/setup-output" 2>&1
grep -qx "install -d -o root -g root -m 700 $fixture/etc/ip_logger" "$IPLOG_TEST_LOG"
[ -s "$fixture/etc/ip_logger/admin_pass" ]
if grep -qF "$(< "$fixture/etc/ip_logger/admin_pass")" "$fixture/setup-output"; then
    printf 'FAIL: setup printed the generated password\n' >&2
    exit 1
fi
schema_line=$(grep -n '^schema init as www-data$' "$IPLOG_TEST_LOG" | cut -d: -f1)
admin_line=$(grep -n '^admin password set$' "$IPLOG_TEST_LOG" | cut -d: -f1)
cron_line=$(grep -n "^root:root $fixture/etc/cron.d/ip_logger_mmdb$" "$IPLOG_TEST_LOG" | cut -d: -f1)
[ "$schema_line" -lt "$admin_line" ] && [ "$admin_line" -lt "$cron_line" ]
printf '  ok   successful setup secures the password directory before installing recurring jobs\n'
