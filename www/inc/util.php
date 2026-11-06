<?php
declare(strict_types=1);

function ip_in_cidr(string $ip, string $cidr): bool {
    if (strpos($cidr, '/') === false) {
        $cidr .= (strpos($ip, ':') !== false) ? '/128' : '/32';
    }
    [$subnet, $bits] = explode('/', $cidr, 2);
    $bits = (int)$bits;
    $ipb = @inet_pton($ip);
    $sub = @inet_pton($subnet);
    if ($ipb === false || $sub === false || strlen($ipb) !== strlen($sub)) return false;
    if ($bits < 0 || $bits > strlen($ipb) * 8) return false;

    $bytes = intdiv($bits, 8);
    $rem   = $bits % 8;
    if ($bytes > 0 && strncmp($ipb, $sub, $bytes) !== 0) return false;
    if ($rem > 0) {
        $mask = chr((0xff << (8 - $rem)) & 0xff);
        if ((ord($ipb[$bytes]) & ord($mask)) !== (ord($sub[$bytes]) & ord($mask))) return false;
    }
    return true;
}

function is_trusted_proxy(string $ip): bool {
    if ($ip === '') return false;
    $list = $GLOBALS['CFG']['trusted_proxies'] ?? [];
    foreach ($list as $cidr) {
        if (ip_in_cidr($ip, $cidr)) return true;
    }
    return false;
}

function client_ip(): string {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';

    // Forwarded headers (X-Forwarded-For / CF-Connecting-IP) are
    // attacker-controlled and only trustworthy when the direct peer is a known
    // reverse proxy. For any other (direct) connection, REMOTE_ADDR is the
    // only authoritative source — using it prevents IP spoofing.
    if (!is_trusted_proxy($remote)) {
        return $remote;
    }

    // Cloudflare sets a single authoritative client IP — but only trust it when
    // the deployment is actually fronted by Cloudflare (trust_cf_header = true).
    // Otherwise any client that can reach a trusted non-CF proxy (e.g. a plain
    // nginx) could inject a spoofed CF-Connecting-IP and override X-Forwarded-For.
    if (!empty($GLOBALS['CFG']['trust_cf_header'])) {
        $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
            return $cf;
        }
    }

    // X-Forwarded-For: client appends, each proxy adds its peer on the right.
    // Walk right-to-left, skipping our own trusted proxies; the first
    // non-trusted, valid IP is the real client. A spoofed left-most entry is
    // ignored because a trusted hop sits to its right.
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            $p = $parts[$i];
            if ($p === '' || !filter_var($p, FILTER_VALIDATE_IP)) continue;
            if (is_trusted_proxy($p)) continue;
            return $p;
        }
    }

    // No X-Real-IP fallback: unlike an appended XFF hop it is a plain header,
    // passed through from the client by any proxy that does not overwrite it,
    // so it would let the client pick its own IP (and dodge the login guard).
    return $remote;
}

function all_request_headers(): array {
    // Never capture credential-bearing headers: they would be persisted in the
    // DB (visits.headers_json) and could leak secrets sent to the endpoint.
    // A denylist can never be exhaustive, so query strings are additionally
    // scrubbed by redact_query() before storage — see that function.
    static $deny = [
        'cookie' => 1, 'authorization' => 1, 'proxy-authorization' => 1,
        'x-api-key' => 1, 'x-auth-token' => 1, 'x-amz-security-token' => 1,
        'x-csrf-token' => 1, 'x-xsrf-token' => 1, 'api-key' => 1,
    ];
    $h = [];
    foreach ($_SERVER as $k => $v) {
        if (strncmp($k, 'HTTP_', 5) === 0) {
            $name = strtolower(str_replace('_', '-', substr($k, 5)));
            if (isset($deny[$name])) continue;
            $h[$name] = $name === 'referer' ? redact_url((string)$v) : (string)$v;
        }
    }
    foreach (['CONTENT_TYPE', 'CONTENT_LENGTH'] as $k) {
        if (!empty($_SERVER[$k])) $h[strtolower(str_replace('_', '-', $k))] = (string)$_SERVER[$k];
    }
    if (!empty($_SERVER['SERVER_PROTOCOL'])) $h['_protocol'] = (string)$_SERVER['SERVER_PROTOCOL'];
    return $h;
}

function ch_unwrap(string $v): string {
    // Sec-CH-UA values come quoted: "Windows", "13.5.0", arm — strip quotes.
    return trim($v, " \"");
}

function redact_query(?string $qs): ?string {
    // The query string is attacker-controlled and ends up in the DB and in the
    // Telegram message. Tracking markers are opaque ids and stay intact, but a
    // caller may append a real secret (?token=...&api_key=...). Mask the VALUE
    // of known-sensitive keys so it is neither stored nor forwarded.
    if ($qs === null || $qs === '') return $qs;
    static $secret = '~^(token|key|secret|password|passwd|pwd|auth|apikey|api_key|access_token|session|sig|signature)$~i';
    $out = [];
    foreach (preg_split('~[&;]~', $qs) as $pair) {
        $kv = explode('=', $pair, 2);
        $root = explode('[', urldecode($kv[0]), 2)[0];
        if (count($kv) === 2 && preg_match($secret, $root)) {
            $kv[1] = 'REDACTED';
        }
        $out[] = implode('=', $kv);
    }
    return implode('&', $out);
}

function redact_url(?string $url): ?string {
    if ($url === null || $url === '') return $url;
    // Keep the URL structure intact; only stored/displayed copies are scrubbed.
    $parts = explode('#', $url, 2);
    $query = explode('?', $parts[0], 2);
    if (count($query) === 2) $parts[0] = $query[0] . '?' . redact_query($query[1]);
    return implode('#', $parts);
}

function log_db_error(string $context, Throwable $e): void {
    // PDO messages can contain SQL values (including URLs or fingerprints).
    // SQLSTATE and the driver code give diagnostics without retaining inputs.
    $driver = $e instanceof PDOException ? ($e->errorInfo[1] ?? 'unknown') : 'none';
    error_log($context . ': ' . get_class($e) . ' code=' . $e->getCode() . ' driver=' . $driver);
}

function local_target_slug(string $url, string $base): ?string {
    $u = parse_url($url);
    $b = parse_url($base);
    if (!$u || !$b || !isset($u['host'], $b['host'])) return null;
    if (strtolower(rtrim($u['host'], '.')) !== strtolower(rtrim($b['host'], '.'))) return null;
    if (!in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true)) return null;
    $port = $u['port'] ?? (strtolower($u['scheme']) === 'https' ? 443 : 80);
    $basePort = $b['port'] ?? (strtolower($b['scheme'] ?? '') === 'https' ? 443 : 80);
    // Default HTTP/HTTPS ports on the configured host both reach this service.
    if ($port !== $basePort && !(in_array($port, [80, 443], true) && in_array($basePort, [80, 443], true))) return null;
    // Browsers resolve dot segments before the next request, including %2e.
    $segments = [];
    foreach (explode('/', rawurldecode($u['path'] ?? '')) as $segment) {
        if ($segment === '..') { array_pop($segments); continue; }
        if ($segment !== '' && $segment !== '.') $segments[] = $segment;
    }
    $path = implode('/', $segments);
    return preg_match('~^[A-Za-z0-9_-]{3,32}$~', $path) ? strtolower($path) : null;
}

function slug_target_cycles(string $slug, string $target, string $base, array $rows): bool {
    // Slugs are ASCII and MariaDB's unicode_ci key comparison ignores case.
    $targets = [];
    foreach ($rows as $row) $targets[strtolower($row['slug'])] = $row['target_url'];
    $targets[strtolower($slug)] = $target;
    $seen = [strtolower($slug) => true];
    while (($next = local_target_slug($target, $base)) !== null) {
        if (isset($seen[$next])) return true;
        if (!isset($targets[$next])) return false;
        $seen[$next] = true;
        $target = $targets[$next];
    }
    return false;
}

function looks_like_proxy(array $headers): bool {
    $markers = ['via', 'forwarded', 'x-forwarded-for', 'x-real-ip', 'cf-connecting-ip', 'x-proxy-id'];
    foreach ($markers as $m) if (isset($headers[$m])) return true;
    return false;
}

function generate_slug(int $len = 6): string {
    $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $s = '';
    $n = strlen($alphabet);
    for ($i = 0; $i < $len; $i++) $s .= $alphabet[random_int(0, $n - 1)];
    return $s;
}

function ip_to_binary(string $ip): string {
    $b = @inet_pton($ip);
    return $b !== false ? $b : '';
}

function safe_url(string $url): bool {
    if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
    $scheme = parse_url($url, PHP_URL_SCHEME);
    return in_array(strtolower((string)$scheme), ['http', 'https'], true);
}

function parse_ua(string $ua): array {
    $out = ['browser' => '', 'browser_v' => '', 'os' => '', 'device' => 'desktop'];
    // iOS browsers reuse the Safari token, so match their own markers (EdgiOS,
    // OPiOS, FxiOS, CriOS) BEFORE the generic Version/…Safari branch.
    if     (preg_match('~(?:Edg|EdgA|EdgiOS)/([\d.]+)~', $ua, $m))   { $out['browser']='Edge';    $out['browser_v']=$m[1]; }
    elseif (preg_match('~(?:OPR|OPiOS|Opera)/([\d.]+)~', $ua, $m))   { $out['browser']='Opera';   $out['browser_v']=$m[1]; }
    elseif (preg_match('~(?:Firefox|FxiOS)/([\d.]+)~', $ua, $m))     { $out['browser']='Firefox'; $out['browser_v']=$m[1]; }
    elseif (preg_match('~(?:Chrome|CriOS)/([\d.]+)~', $ua, $m))      { $out['browser']='Chrome';  $out['browser_v']=$m[1]; }
    elseif (preg_match('~Version/([\d.]+).*Safari~', $ua, $m))       { $out['browser']='Safari';  $out['browser_v']=$m[1]; }
    elseif (preg_match('~(curl|wget|python|Go-http-client|Java)/([\d.]+)~i', $ua, $m)) { $out['browser']=$m[1]; $out['browser_v']=$m[2]; }

    if     (preg_match('~Windows NT 10\.0~', $ua))          $out['os']='Windows 10/11';
    elseif (preg_match('~Windows NT ([\d.]+)~', $ua, $m))   $out['os']='Windows '.$m[1];
    // iPhone "CPU iPhone OS 17_0" and iPad "CPU OS 18_0" — both before Mac OS X.
    elseif (preg_match('~CPU (?:iPhone )?OS ([\d_]+)~', $ua, $m)) $out['os']='iOS '.str_replace('_', '.', $m[1]);
    elseif (preg_match('~iPhone OS ([\d_.]+)~', $ua, $m))   $out['os']='iOS '.str_replace('_', '.', $m[1]);
    elseif (preg_match('~Mac OS X ([\d_.]+)~', $ua, $m))    $out['os']='macOS '.str_replace('_', '.', $m[1]);
    elseif (preg_match('~Android ([\d.]+)~', $ua, $m))      $out['os']='Android '.$m[1];
    elseif (preg_match('~Linux~', $ua))                     $out['os']='Linux';

    // Tablets first: iPad, explicit "Tablet", and Android without the "Mobile"
    // token (Android phones always carry "Mobile", tablets do not).
    if     (preg_match('~iPad|Tablet~', $ua))            $out['device']='tablet';
    elseif (preg_match('~Android(?!.*Mobile)~', $ua))    $out['device']='tablet';
    elseif (preg_match('~Mobile|Android|iPhone~', $ua))  $out['device']='mobile';

    // Version and OS strings are copied from the attacker-controlled UA with no
    // length bound ("Chrome/" + 100 digits). Cut them to the visits.browser_v /
    // visits.os sizes: strict-mode MariaDB rejects the whole row as "Data too
    // long". Both are ASCII here (digits, dots, fixed prefixes), so substr is safe.
    $out['browser_v'] = substr($out['browser_v'], 0, 40);
    $out['os']        = substr($out['os'], 0, 80);
    return $out;
}

function tg_escape(string $s): string {
    // Telegram's plain sendMessage HTML parser supports only &lt; &gt; &amp;
    // &quot; and numeric entities — NOT named ones like &apos;. ENT_HTML5 emits
    // &apos; for "'", which Telegram rejects, so use ENT_HTML401 (the default,
    // numeric &#039;) and substitute invalid UTF-8 instead of returning "".
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function transparent_gif(): string {
    return base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
}
