<?php
declare(strict_types=1);

require __DIR__ . '/../inc/bootstrap.php';

session_set_cookie_params(['lifetime' => 0, 'httponly' => true, 'secure' => true, 'samesite' => 'Lax']);
session_name('IPLOGADM');
session_start();

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES) . '">';
}

function csrf_verify(): bool {
    $t = $_POST['csrf'] ?? '';
    return is_string($t) && $t !== '' && !empty($_SESSION['csrf']) && hash_equals((string)$_SESSION['csrf'], $t);
}

// Brute-force guard: after LOGIN_MAX_FAILS failed logins from one IP, further
// attempts are refused until LOGIN_LOCK_SEC pass since the last failure.
// Kept in the DB: not the session (an attacker simply drops the cookie) and
// not /tmp (php-fpm shares it with local users, who could plant a symlink
// at a predictable file name).
const LOGIN_MAX_FAILS = 5;
const LOGIN_LOCK_SEC  = 900;

// Session lifetime, enforced by the app (the cookie itself is a session cookie,
// whose expiry the browser controls). A session is dropped once it is older than
// SESSION_ABS_TTL since login, or idle longer than SESSION_IDLE_TTL.
const SESSION_ABS_TTL  = 86400; // 24 h since login
const SESSION_IDLE_TTL = 7200;  // 2 h since last request

// Takes an attempt slot BEFORE the password is checked. The slot is a single
// conditional UPDATE, so parallel requests cannot all slip under the limit.
function login_attempt_allowed(): bool {
    $ip = ip_to_binary(client_ip());
    // Drop expired counters of ALL IPs: a row is otherwise removed only by a
    // successful login, so IPs that never log in (scanners) would pile up.
    db()->prepare("DELETE FROM login_fails WHERE t <= UNIX_TIMESTAMP() - ?")->execute([LOGIN_LOCK_SEC]);
    // Create the counter, or zero it once the lock has expired.
    db()->prepare(
        "INSERT INTO login_fails (ip, n, t) VALUES (?, 0, UNIX_TIMESTAMP())
         ON DUPLICATE KEY UPDATE n = IF(UNIX_TIMESTAMP() - t >= ?, 0, n)"
    )->execute([$ip, LOGIN_LOCK_SEC]);
    $st = db()->prepare("UPDATE login_fails SET n = n + 1, t = UNIX_TIMESTAMP() WHERE ip = ? AND n < ?");
    $st->execute([$ip, LOGIN_MAX_FAILS]);
    return $st->rowCount() === 1;
}

function login_fails_reset(): void {
    db()->prepare("DELETE FROM login_fails WHERE ip = ?")->execute([ip_to_binary(client_ip())]);
}

function admin_auth_or_login(): void {
    $cfg = $GLOBALS['CFG']['admin'];

    // POST with the CSRF token: a foreign page must not log the admin out.
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['logout'])) {
        if (csrf_verify()) {
            $_SESSION = [];
            $p = session_get_cookie_params();
            unset($p['lifetime']);   // not a setcookie() option
            setcookie(session_name(), '', ['expires' => 1] + $p);
            session_destroy();
        }
        header('Location: /admin/');
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['login'])) {
        $u = (string)($_POST['user'] ?? '');
        $p = (string)($_POST['pass'] ?? '');
        // password_verify() runs before the name check: short-circuiting on a
        // wrong name would answer faster and confirm the admin name by timing.
        if (!csrf_verify()) {
            http_response_code(400);
            $err = 'Session expired — try again';
        } elseif (!login_attempt_allowed()) {
            http_response_code(429);
            $err = 'Too many failed logins — try again later';
        } elseif (password_verify($p, $cfg['pass_hash']) && hash_equals($cfg['user'], $u)) {
            login_fails_reset();
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            $_SESSION['admin'] = ['user' => $u, 'ts' => time(), 'seen' => time(), 'ip' => client_ip()];
            $next = (string)($_POST['next'] ?? '/admin/');
            if (!preg_match('~^/[^/\\\\]~', $next)) { $next = '/admin/'; }
            header('Location: ' . $next);
            exit;
        } else {
            $err = 'Invalid login';
        }
    } else { $err = ''; }

    if (!empty($_SESSION['admin']) && $_SESSION['admin']['ip'] === client_ip()) {
        // Enforce absolute and idle lifetime: an abandoned session must not stay
        // valid indefinitely just because the browser keeps the cookie.
        $now  = time();
        $ts   = (int)($_SESSION['admin']['ts'] ?? 0);
        $seen = (int)($_SESSION['admin']['seen'] ?? $ts);
        if ($ts > 0 && ($now - $ts) <= SESSION_ABS_TTL && ($now - $seen) <= SESSION_IDLE_TTL) {
            $_SESSION['admin']['seen'] = $now;
            return;
        }
        $_SESSION = []; // expired — fall through to the login form
    }

    render_login($err);
    exit;
}

// Tab icon for the admin pages only, inlined as a data URI: the public
// /favicon.ico must stay the blank GIF that click pages show.
const ADMIN_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">'
    . '<rect width="32" height="32" rx="7" fill="#0050a0"/><circle cx="16" cy="16" r="2.6" fill="#fff"/>'
    . '<path d="M19.9 12.1a5.5 5.5 0 0 1 0 7.8M12.1 12.1a5.5 5.5 0 0 0 0 7.8M23.1 8.9a10 10 0 0 1 0 14.2M8.9 8.9a10 10 0 0 0 0 14.2"'
    . ' fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/></svg>';

function admin_icon_link(): string {
    return '<link rel="icon" type="image/svg+xml" href="data:image/svg+xml;base64,' . base64_encode(ADMIN_ICON_SVG) . '">';
}

function render_login(string $err = ''): void {
    header('Content-Type: text/html; charset=utf-8');
    $next = htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? '/admin/'), ENT_QUOTES, 'UTF-8');
    $err_html = $err ? '<p class="err">' . htmlspecialchars($err) . '</p>' : '';
    $csrf = csrf_field();
    $icon = admin_icon_link();
    echo <<<HTML
<!DOCTYPE html><html><head><meta charset="utf-8"><title>ip_logger admin</title>$icon
<style>body{font:14px system-ui;background:#222;color:#ddd;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}
form{background:#333;padding:24px;border-radius:6px;width:300px}
input{width:100%;padding:8px;margin:6px 0;background:#222;color:#ddd;border:1px solid #555;border-radius:3px;box-sizing:border-box}
button{width:100%;padding:8px;margin-top:6px;background:#06f;color:#fff;border:0;border-radius:3px;cursor:pointer}
.err{color:#f55;margin:0 0 8px}h2{margin:0 0 12px}</style>
</head><body><form method="post"><h2>ip_logger</h2>$err_html
<input name="user" placeholder="user" autofocus>
<input name="pass" type="password" placeholder="password">
<input type="hidden" name="next" value="$next">$csrf
<button name="login" value="1">Login</button></form></body></html>
HTML;
}

function header_html(string $title): void {
    $u = htmlspecialchars((string)($_SESSION['admin']['user'] ?? ''), ENT_QUOTES, 'UTF-8');
    $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $csrf = csrf_field();
    $icon = admin_icon_link();
    header('Content-Type: text/html; charset=utf-8');
    echo <<<HTML
<!DOCTYPE html><html><head><meta charset="utf-8"><title>$t — ip_logger</title>$icon
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
*{box-sizing:border-box}body{font:13px/1.4 system-ui,sans-serif;background:#1c1c1c;color:#e0e0e0;margin:0}
header{background:#0d0d0d;padding:10px 16px;border-bottom:1px solid #333;display:flex;align-items:center;gap:14px}
header h1{font-size:14px;margin:0;color:#fff}
header nav{flex:1;display:flex;gap:14px}
header a{color:#aaa;text-decoration:none}header a:hover,header a.act{color:#fff}
header .me{color:#888;font-size:12px}
header .link{background:none;border:0;padding:0;color:#aaa;font:inherit}header .link:hover{background:none;color:#fff}
main{padding:16px;max-width:1400px;margin:0 auto}
table{width:100%;border-collapse:collapse;font-size:12px}
th,td{padding:6px 8px;text-align:left;border-bottom:1px solid #2a2a2a;vertical-align:top}
th{background:#252525;font-weight:600;color:#aaa;font-size:11px;text-transform:uppercase}
tr:hover td{background:#222}
code{background:#000;padding:1px 4px;border-radius:3px;font-size:11px}
.flag{font-size:14px}
.kind-pixel{color:#7af}.kind-click{color:#fa7}
.dim{color:#777}.warn{color:#f80}.bad{color:#f44}
input,select,button,textarea{background:#252525;color:#e0e0e0;border:1px solid #444;padding:5px 8px;border-radius:3px;font:inherit}
button,.btn{cursor:pointer;background:#0050a0;border-color:#0050a0;color:#fff}
button:hover{background:#06c}
.btn-danger{background:#a00}.btn-danger:hover{background:#c20}
form.inline{display:inline}
.toolbar{margin-bottom:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.card{background:#252525;border-radius:4px;padding:12px;margin-bottom:12px}
a{color:#6cf}
.url{max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:inline-block;vertical-align:middle}
details{margin:4px 0}details summary{cursor:pointer;color:#888}
pre{background:#000;padding:8px;border-radius:3px;overflow:auto;font-size:11px;max-height:400px}
.pill{display:inline-block;padding:1px 6px;border-radius:8px;font-size:10px;background:#333;margin:0 3px}
</style></head><body>
<header><h1>📡 ip_logger</h1>
<nav><a href="/admin/">visits</a><a href="/admin/slugs.php">slugs</a></nav>
<span class="me">$u <form class="inline" method="post" action="/admin/"><input type="hidden" name="logout" value="1">$csrf<button class="link">[exit]</button></form></span></header><main>
HTML;
}

function footer_html(): void {
    // DB-IP Lite is distributed under CC BY 4.0, which requires visible
    // attribution on pages that present its geolocation data.
    echo '<footer style="margin:24px 0 8px;color:#666;font-size:11px">'
       . 'GeoIP data: <a href="https://db-ip.com" rel="noreferrer" target="_blank" style="color:#789">IP Geolocation by DB-IP</a> (CC BY 4.0)'
       . '</footer></main></body></html>';
}

function flag_emoji(?string $cc): string {
    if (!$cc || !preg_match('~^[A-Za-z]{2}$~D', $cc)) return '';
    $cc = strtoupper($cc);
    $a = mb_chr(0x1F1E6 + ord($cc[0]) - 65);
    $b = mb_chr(0x1F1E6 + ord($cc[1]) - 65);
    return $a . $b;
}
