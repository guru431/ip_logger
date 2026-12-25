<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function use_web_user(): bool {
    if (PHP_OS_FAMILY !== 'Linux') return false;
    if (!function_exists('posix_geteuid')) throw new RuntimeException('PHP POSIX is required on Linux');
    return posix_geteuid() === 0;
}

function admin_config(string $file): array {
    if (use_web_user()) {
        // config.php is readable and can be writable by the web account.
        // Evaluate PHP configuration with the same privileges as the site.
        $reader = <<<'PHP'
        $cfg = require $argv[1];
        echo json_encode($cfg['admin'] ?? null, JSON_THROW_ON_ERROR);
        PHP;
        $env = getenv();
        unset($env['ADMIN_PASS'], $env['IPLOG_ADMIN_PASS']);
        $child = proc_open(['/usr/bin/timeout', '--kill-after=2s', '10s', '/usr/sbin/runuser', '-u', 'www-data', '--', PHP_BINARY,
            '-d', 'display_errors=0', '-d', 'display_startup_errors=0', '-d', 'log_errors=0', '-r', $reader, $file],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
        if (!is_resource($child)) throw new RuntimeException('Cannot read config.php as www-data');
        $result = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($child) !== 0) throw new RuntimeException('Cannot read config.php as www-data');
        $admin = json_decode($result, true);
    } else {
        $cfg = (static fn(string $path) => require $path)($file);
        $admin = is_array($cfg) ? ($cfg['admin'] ?? null) : null;
    }
    if (!is_string($admin['user'] ?? null) || $admin['user'] === ''
        || !is_string($admin['pass_hash'] ?? null) || $admin['pass_hash'] === '') {
        throw new RuntimeException('Expected an admin user and pass_hash in config.php');
    }
    return $admin;
}

// Find static keys directly inside a short array, keeping original token offsets.
function array_value_token(array $tokens, int $open, string $key): int {
    $matches = [];
    $depth = 1;
    for ($i = $open + 1; isset($tokens[$i]) && $depth > 0; $i++) {
        $token = $tokens[$i];
        if ($depth === 1 && $token->is(T_CONSTANT_ENCAPSED_STRING)
            && in_array($token->text, ["'$key'", '"' . $key . '"'], true)
            && $tokens[$i - 1]->is(['[', ',']) && $tokens[$i + 1]->is(T_DOUBLE_ARROW)) {
            $matches[] = $i + 2;
        }
        if ($token->is(['[', '(', '{', T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) $depth++;
        if ($token->is([']', ')', '}'])) $depth--;
    }
    if (count($matches) !== 1) throw new RuntimeException("Expected one literal '$key' key in config.php");
    return $matches[0];
}

function rewrite_admin_config(string $source, string $user, string $hash): string {
    $tokens = array_values(array_filter(PhpToken::tokenize($source, TOKEN_PARSE),
        static fn(PhpToken $t): bool => !$t->isIgnorable()));
    $root = null;
    foreach ($tokens as $i => $token) {
        if (!$token->is(T_RETURN) || !($tokens[$i + 1] ?? null)?->is('[')) continue;
        if ($root !== null) throw new RuntimeException('Multiple returned arrays in config.php');
        $root = $i + 1;
    }
    if ($root === null) throw new RuntimeException('Expected a returned config array');
    $admin = array_value_token($tokens, $root, 'admin');
    if (!$tokens[$admin]->is('[')) throw new RuntimeException('Expected a literal admin array');
    $edits = [];
    foreach (['user' => $user, 'pass_hash' => $hash] as $key => $value) {
        $i = array_value_token($tokens, $admin, $key);
        $token = $tokens[$i];
        if (!$token->is(T_CONSTANT_ENCAPSED_STRING) || !$tokens[$i + 1]->is([',', ']'])) {
            throw new RuntimeException("Expected a literal '$key' value in config.php");
        }
        $edits[$token->pos] = [strlen($token->text), var_export($value, true)];
    }
    krsort($edits);
    foreach ($edits as $offset => [$length, $replacement]) {
        $source = substr_replace($source, $replacement, $offset, $length);
    }
    return $source;
}

function set_admin_password(string $file, string $user, string $pass): void {
    if (is_link($file)) throw new RuntimeException('Refusing a config.php symlink');
    $source = file_get_contents($file);
    if ($source === false) throw new RuntimeException('Cannot read config.php');
    $hash = password_hash($pass, PASSWORD_BCRYPT);
    $updated = rewrite_admin_config($source, $user, $hash);

    umask(077);
    $tmp = dirname($file) . '/.admin-' . bin2hex(random_bytes(12));
    $staged = fopen($tmp, 'xb');
    if ($staged === false) throw new RuntimeException('Cannot stage config.php');
    try {
        $written = fwrite($staged, $updated);
        if (!fclose($staged) || $written !== strlen($updated)) {
            throw new RuntimeException('Cannot write staged config.php');
        }
        if (use_web_user() && (!chgrp($tmp, 'www-data') || !chmod($tmp, 0640))) {
            throw new RuntimeException('Cannot make the staged config readable by www-data');
        }
        $admin = admin_config($tmp);
        if ($admin['user'] !== $user || $admin['pass_hash'] !== $hash || !password_verify($pass, $admin['pass_hash'])) {
            throw new RuntimeException('Staged admin credentials failed verification');
        }
        $original = stat($file);
        $stage = stat($tmp);
        if ($original === false || $stage === false
            || ($original['uid'] !== $stage['uid'] && !chown($tmp, $original['uid']))
            || ($original['gid'] !== $stage['gid'] && !chgrp($tmp, $original['gid']))
            || !chmod($tmp, $original['mode'] & 0777) || !rename($tmp, $file)) {
            throw new RuntimeException('Cannot publish config.php');
        }
    } finally {
        if (is_resource($staged)) fclose($staged);
        if (is_file($tmp)) unlink($tmp);
    }
}

function read_admin_password(): string {
    $pass = getenv('IPLOG_ADMIN_PASS');
    if ($pass !== false && $pass !== '') return $pass;
    if (!stream_isatty(STDIN)) return rtrim((string)fgets(STDIN), "\r\n");
    $mode = exec('stty -g', $status);
    if ($status !== 0 || !$mode) throw new RuntimeException('Cannot read terminal settings');
    try {
        exec('stty -echo', $status);
        if ($status !== 0) throw new RuntimeException('Cannot disable terminal echo');
        fwrite(STDERR, 'Admin password: ');
        $pass = rtrim((string)fgets(STDIN), "\r\n");
        fwrite(STDERR, "\nRepeat password: ");
        if (!hash_equals($pass, rtrim((string)fgets(STDIN), "\r\n"))) throw new RuntimeException('Passwords differ');
        return $pass;
    } finally {
        exec('stty ' . escapeshellarg($mode), $status);
        fwrite(STDERR, "\n");
        if ($status !== 0) throw new RuntimeException('Could not restore terminal settings');
    }
}

// IPLOG_ADMIN_PASS=... php set_admin.php [user]. With no argument the login stays the same.
$cfgFile = dirname(__DIR__) . '/inc/config.php';
try {
    if (is_link($cfgFile)) throw new RuntimeException('Refusing a config.php symlink');
    if (($argv[1] ?? '') === '--status') {
        $admin = admin_config($cfgFile);
        echo $admin['pass_hash'] === '<bcrypt-hash>' ? "placeholder\n" : "configured\n";
        exit;
    }
    $pass = read_admin_password();
    if (strlen($pass) > 72) throw new RuntimeException('bcrypt passwords must be at most 72 bytes');
    $admin = admin_config($cfgFile);
    $user = ($argv[1] ?? '') === '--' ? ($argv[2] ?? '') : ($argv[1] ?? $admin['user']);
    if ($user === '' || $pass === '') throw new RuntimeException('Empty user or password');
    set_admin_password($cfgFile, $user, $pass);
    echo "Admin password updated\n";
} catch (RuntimeException $e) {
    fwrite(STDERR, 'Admin configuration failed: ' . $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, "Admin configuration failed while reading or updating config.php\n");
    exit(1);
}
