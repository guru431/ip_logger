<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
// A file of our own (created by lib/setup.sh): www-data cannot create files in
// /var/log/apache2, and PHP then falls back to the FastCGI stderr stream, which
// is gone after fastcgi_finish_request() — tg_send failures were silently lost.
ini_set('error_log', '/var/log/ip_logger/error.log');

$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';

$cfg = require __DIR__ . '/config.php';
date_default_timezone_set($cfg['site']['tz']);

if (file_exists($cfg['db']['pass_file']) && is_readable($cfg['db']['pass_file'])) {
    $cfg['db']['pass'] = trim((string)file_get_contents($cfg['db']['pass_file']));
} else {
    $cfg['db']['pass'] = '';
}

require_once __DIR__ . '/util.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/geo.php';
require_once __DIR__ . '/notify.php';

$GLOBALS['CFG'] = $cfg;
