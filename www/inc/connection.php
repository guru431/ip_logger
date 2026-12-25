<?php
declare(strict_types=1);

function db_password(array $cfg): string {
    $file = $cfg['pass_file'] ?? '';
    if ($file === '') return $cfg['pass'] ?? '';
    $raw = is_file($file) && is_readable($file) ? @file_get_contents($file) : false;
    if ($raw === false) {
        error_log('db pass_file missing or unreadable');
        throw new RuntimeException('Cannot read database credentials');
    }
    return rtrim($raw, "\r\n");
}

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $cfg = $GLOBALS['CFG']['db'];
        $dsn = "mysql:host={$cfg['host']};dbname={$cfg['name']};charset=utf8mb4";
        $conn = new PDO($dsn, $cfg['user'], db_password($cfg), [
            PDO::ATTR_TIMEOUT            => 3,
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $conn->exec("SET time_zone = '+00:00'");
        $pdo = $conn;
    }
    return $pdo;
}
