#!/bin/bash
# Read-only Debian release checks. No schema setup, message delivery or updates.
set -euo pipefail
trap 'printf "Host check failed at line %s\n" "$LINENO" >&2' ERR
ROOT=$(dirname -- "$(dirname -- "$(realpath -- "$0")")")
if [ "$EUID" -ne 0 ]; then
    printf 'Run as root to check the www-data account and logrotate.\n' >&2
    exit 2
fi
for unit in apache2 php8.4-fpm mariadb cron; do systemctl is-active --quiet "$unit"; done
apache2ctl configtest
runuser -u www-data -- php -d display_errors=0 -d log_errors=0 -r '
    $root = $argv[1];
    try {
        $deps = json_decode(file_get_contents("$root/composer.json"), true, flags: JSON_THROW_ON_ERROR);
        foreach ($deps["require"] as $name => $constraint) {
            if (str_starts_with($name, "ext-") && !extension_loaded(substr($name, 4))) {
                fwrite(STDERR, "Missing $name\n");
                exit(1);
            }
        }
        foreach (["$root/inc/config.php", "$root/vendor/autoload.php"] as $file) {
            if (is_link($file) || !is_readable($file)) throw new RuntimeException("files");
        }
        require "$root/vendor/autoload.php";
        $GLOBALS["CFG"] = require "$root/inc/config.php";
        require "$root/inc/connection.php";
        $db = db();
        $db->exec("START TRANSACTION READ ONLY");
        foreach (["visits", "slugs", "fingerprints", "login_fails"] as $table) {
            $db->query("SELECT 1 FROM $table LIMIT 1")->closeCursor();
        }
        $db->rollBack();
        echo "PHP, config, dependencies and MariaDB OK\n";
    } catch (Throwable $e) {
        fprintf(STDERR, "Host check failed: %s code=%s\n", get_class($e), $e->getCode());
        exit(1);
    }
' "$ROOT"
for dir in "$ROOT/geoip" /var/log/ip_logger; do
    [ ! -L "$dir" ] && [ -d "$dir" ] && runuser -u www-data -- test -w "$dir" || {
        printf 'Expected writable directory: %s\n' "$dir" >&2
        exit 1
    }
done
log=/var/log/ip_logger/error.log
if [ -L "$log" ] || [ -e "$log" ]; then
    [ ! -L "$log" ] && [ -f "$log" ] && runuser -u www-data -- test -w "$log" || {
        printf 'Expected writable error.log for www-data\n' >&2
        exit 1
    }
fi
for kind in city asn; do
    runuser -u www-data -- php "$ROOT/lib/check_mmdb.php" "$ROOT/geoip/dbip-$kind.mmdb" "$kind"
done
cron=/etc/cron.d/ip_logger_mmdb
rotate=/etc/logrotate.d/ip_logger
for file in "$cron" "$rotate"; do
    [ ! -L "$file" ] && [ "$(stat -c '%u:%g:%a' "$file")" = 0:0:644 ] || {
        printf 'Expected root:root 0644 on %s\n' "$file" >&2
        exit 1
    }
done
updater="$ROOT/lib/mmdb_update.sh"
runuser -u www-data -- test -r "$updater"
updater=${updater//\'/\'\\\'\'}
updater=${updater//%/\\%}
grep -Fxq "17 4 2-5 * * www-data /bin/bash '$updater' --scheduled" "$cron"
logrotate -d "$rotate"
printf 'HOST PASS\n'
