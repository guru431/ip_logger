<?php
declare(strict_types=1);

function normalize_ip(string $ip): string {
    $bytes = inet_pton($ip);
    if ($bytes === false) return $ip;
    if (strlen($bytes) === 16 && str_starts_with($bytes, str_repeat("\0", 10) . "\xff\xff")) {
        $bytes = substr($bytes, 12);
    }
    return inet_ntop($bytes);
}

function ip_in_cidr(string $ip, string $cidr): bool {
    [$subnet, $mask] = array_pad(explode('/', $cidr, 2), 2, null);
    if ($mask !== null && !preg_match('~\A(?:0|[1-9][0-9]{0,2})\z~', $mask)) return false;
    $ipb = inet_pton(normalize_ip($ip));
    $sub = inet_pton(normalize_ip($subnet));
    if ($ipb === false || $sub === false || strlen($ipb) !== strlen($sub)) return false;
    $bits = $mask === null ? strlen($sub) * 8 : (int)$mask;
    if ($mask !== null && strlen($sub) === 4 && str_contains($subnet, ':')) $bits -= 96;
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
    $remote = normalize_ip($_SERVER['REMOTE_ADDR'] ?? '');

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
            return normalize_ip($cf);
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
            if ($p === '' || !filter_var($p, FILTER_VALIDATE_IP)) break;
            if (is_trusted_proxy($p)) continue;
            return normalize_ip($p);
        }
    }

    // No X-Real-IP fallback: unlike an appended XFF hop it is a plain header,
    // passed through from the client by any proxy that does not overwrite it,
    // so it would let the client pick its own IP (and dodge the login guard).
    return $remote;
}

function sensitive_key(string $name): bool {
    return (bool)preg_match('~(?:^|[\s._\[\]-])(?:token|key|apikey|secret|clientsecret|pass(?:word|wd)?|pwd|auth(?:orization|key)?|session(?:id)?|(?:php)?sessid|sig(?:nature)?|credentials?|jwt|bearer|rlkey|cookie)(?:$|[\s._\[\]-])~i', trim($name));
}

function redact_headers(array $headers): array {
    foreach ($headers as $name => $value) {
        if (sensitive_key((string)$name)) unset($headers[$name]);
        elseif (strcasecmp((string)$name, 'referer') === 0 && is_string($value)) $headers[$name] = redact_url($value);
    }
    return $headers;
}

function all_request_headers(): array {
    $h = [];
    foreach ($_SERVER as $k => $v) {
        if (strncmp($k, 'HTTP_', 5) === 0) {
            $name = strtolower(str_replace('_', '-', substr($k, 5)));
            $h[$name] = (string)$v;
        }
    }
    foreach (['CONTENT_TYPE', 'CONTENT_LENGTH'] as $k) {
        if (!empty($_SERVER[$k])) $h[strtolower(str_replace('_', '-', $k))] = (string)$_SERVER[$k];
    }
    if (!empty($_SERVER['SERVER_PROTOCOL'])) $h['_protocol'] = (string)$_SERVER['SERVER_PROTOCOL'];
    return redact_headers($h);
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
    $parts = preg_split('~([&;])~', $qs, -1, PREG_SPLIT_DELIM_CAPTURE);
    for ($i = 0; $i < count($parts); $i += 2) {
        $pair = $parts[$i];
        $kv = explode('=', $pair, 2);
        if (count($kv) === 2 && sensitive_key(urldecode(urldecode($kv[0])))) {
            $parts[$i] = $kv[0] . '=REDACTED';
        }
    }
    return implode('', $parts);
}

function redact_url(?string $url): ?string {
    if ($url === null || $url === '') return $url;
    [$address, $fragment] = array_pad(explode('#', ltrim($url), 2), 2, '');
    [$path, $query] = array_pad(explode('?', $address, 2), 2, null);
    $path = preg_replace('~^((?:[a-z][a-z0-9+.-]*:)?//)[^/]*@~i', '$1', $path);
    // Preserve short named anchors, drop fragments that can contain route data.
    $anchor = preg_match('~\A[A-Za-z][A-Za-z0-9_-]{0,31}\z~', $fragment) ? '#' . $fragment : '';
    return $path . ($query === null ? '' : '?' . redact_query($query)) . $anchor;
}

function has_value(mixed $value): bool {
    return $value !== null && $value !== '';
}

function site_timestamp(?string $utc, string $format = 'Y-m-d H:i:s T'): string {
    if ($utc === null || $utc === '') return '';
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone(date_default_timezone_get()))->format($format);
}

function log_db_error(string $context, Throwable $e): void {
    // PDO messages can contain SQL values (including URLs or fingerprints).
    // SQLSTATE and the driver code give diagnostics without retaining inputs.
    $driver = $e instanceof PDOException ? ($e->errorInfo[1] ?? 'unknown') : 'none';
    error_log($context . ': ' . get_class($e) . ' code=' . $e->getCode() . ' driver=' . $driver);
}

const RESERVED_SLUGS = ['admin', 'inc', 'lib', 'vendor', 'geoip', 'fp', 'index', 'robots', 'favicon', 'i', 'readme'];

function request_slug(string $path): ?string {
    if (!preg_match('~\A/([^/]+)/?\z~', $path, $match)) return null;
    $slug = rawurldecode($match[1]);
    return preg_match('~\A[A-Za-z0-9_-]{3,32}\z~', $slug) ? $slug : null;
}

function canonical_host(string $host): string {
    if (str_starts_with($host, '[')) return normalize_ip(trim($host, '[]'));
    return strtolower(rtrim($host, '.'));
}

function local_target_slug(string $url, string $base): ?string {
    $u = parse_url(str_replace('\\', '/', $url));
    $b = parse_url($base);
    if (!$u || !$b || !isset($u['host'], $b['host'])) return null;
    if (canonical_host($u['host']) !== canonical_host($b['host'])) return null;
    if (!in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true)) return null;
    $port = $u['port'] ?? (strtolower($u['scheme']) === 'https' ? 443 : 80);
    $basePort = $b['port'] ?? (strtolower($b['scheme'] ?? '') === 'https' ? 443 : 80);
    // Default HTTP/HTTPS ports on the configured host both reach this service.
    if ($port !== $basePort && !(in_array($port, [80, 443], true) && in_array($basePort, [80, 443], true))) return null;
    // Browsers resolve dot segments before the next request, including %2e.
    $segments = [];
    foreach (explode('/', substr($u['path'] ?? '', 1)) as $segment) {
        $decoded = rawurldecode($segment);
        if ($decoded === '..') { array_pop($segments); continue; }
        if ($decoded !== '.') $segments[] = $segment;
    }
    $slug = request_slug('/' . implode('/', $segments));
    return $slug === null ? null : strtolower($slug);
}

function target_has_cycle(string $slug, string $target, string $base, callable $lookup): bool {
    $seen = [strtolower($slug) => true];
    while (($next = local_target_slug($target, $base)) !== null) {
        if (isset($seen[$next])) return true;
        $target = $lookup($next);
        if ($target === null) return false;
        $seen[$next] = true;
    }
    return false;
}

function inspect_slug(string $slug, string $base, array $rows): array {
    $bySlug = $incoming = [];
    foreach ($rows as $row) {
        $key = strtolower($row['slug']);
        $bySlug[$key] = $row;
        $target = local_target_slug($row['target_url'], $base);
        if ($target !== null) $incoming[$target][] = $key;
    }
    $key = strtolower($slug);
    $path = $seen = [];
    $status = 'external destination';
    for ($next = $key; $next !== null; $next = local_target_slug($bySlug[$next]['target_url'], $base)) {
        $path[] = $bySlug[$next]['slug'] ?? $next;
        if (isset($seen[$next])) { $status = 'cycle'; break; }
        if (!isset($bySlug[$next])) { $status = 'missing link'; break; }
        if (!$bySlug[$next]['enabled']) { $status = 'disabled link'; break; }
        if ($bySlug[$next]['expired']) { $status = 'expired link'; break; }
        $seen[$next] = true;
    }

    $queue = [$key];
    $seen = [$key => true];
    $direct = $indirect = [];
    for ($i = 0; $i < count($queue); $i++) {
        foreach ($incoming[$queue[$i]] ?? [] as $parent) {
            if (isset($seen[$parent])) continue;
            $queue[] = $parent;
            $seen[$parent] = true;
            if ($i === 0) $direct[] = $bySlug[$parent]['slug'];
            else $indirect[] = $bySlug[$parent]['slug'];
        }
    }
    return [$path, $status, $direct, $indirect];
}

function looks_like_proxy(array $headers): bool {
    if (isset($headers['via']) || isset($headers['x-proxy-id']) || isset($headers['forwarded'])) return true;
    if (!is_trusted_proxy($_SERVER['REMOTE_ADDR'] ?? '')) {
        return isset($headers['x-forwarded-for']) || isset($headers['x-real-ip']) || isset($headers['cf-connecting-ip']);
    }
    if (isset($headers['cf-connecting-ip']) && empty($GLOBALS['CFG']['trust_cf_header'])) return true;
    $client = client_ip();
    foreach (array_reverse(explode(',', $headers['x-forwarded-for'] ?? '')) as $part) {
        $ip = normalize_ip(trim($part));
        if (!filter_var($ip, FILTER_VALIDATE_IP)) break;
        if (!is_trusted_proxy($ip) && $ip !== $client) return true;
    }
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
    $b = inet_pton(normalize_ip($ip));
    return $b !== false ? $b : '';
}

function normalized_url(string $url, ?string &$error = null): ?string {
    $error = 'Enter a valid http(s) URL without spaces, controls or backslashes';
    if (!mb_check_encoding($url, 'UTF-8') || preg_match('~[\x00-\x20\x7f\\\\]~', $url)
        || !preg_match('~\A(https?://(?:[^/?#@]*@)?)(\[[^]]+\]|[^/?#:@]+)(.*)\z~i', $url, $parts)) return null;
    [, $prefix, $host, $rest] = $parts;
    if (preg_match('/[^\x00-\x7f]/', $host)) {
        if (!function_exists('idn_to_ascii')) {
            $error = 'Enter the domain in Punycode (xn--…) or install PHP intl';
            return null;
        }
        $host = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII);
        if ($host === false) return null;
    }
    $url = $prefix . $host . preg_replace_callback('/[\x80-\xff]+/', fn($m) => rawurlencode($m[0]), $rest);
    if (strlen($url) > 65535 || !filter_var($url, FILTER_VALIDATE_URL)) return null;
    $error = null;
    return $url;
}

function safe_url(string $url): bool {
    return normalized_url($url) !== null;
}

function html_headers(): string {
    $nonce = base64_encode(random_bytes(16));
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: script-src 'nonce-$nonce'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'");
    return $nonce;
}

const MUTE_COOKIE = 'IPLOGMUTE';

function mute_token(int $expires): string {
    $key = $GLOBALS['CFG']['admin']['pass_hash'] ?? '';
    if ($key === '' || $key === '<bcrypt-hash>') return '';
    return $expires . '.' . hash_hmac('sha256', 'mute:' . $expires, $key);
}

function browser_muted(int $now): bool {
    $cookie = $_COOKIE[MUTE_COOKIE] ?? null;
    if (!is_string($cookie) || !preg_match('/\A(\d{10})\.[0-9a-f]{64}\z/', $cookie, $m)) return false;
    $expires = (int)$m[1];
    return $expires > $now && $expires <= $now + 3600 && hash_equals(mute_token($expires), $cookie);
}

function parse_ua(string $ua): array {
    $out = ['browser' => '', 'browser_v' => '', 'os' => '', 'device' => ''];
    if (stripos($ua, 'GoogleImageProxy') !== false) return ['browser'=>'GoogleImageProxy'] + $out;
    if (preg_match('~\b(curl|wget|python(?:-[a-z0-9]+)?|Go-http-client|Java)/([\d.]+)~i', $ua, $m)) {
        return ['browser'=>substr($m[1], 0, 40), 'browser_v'=>substr($m[2], 0, 40)] + $out;
    }
    // iOS browsers reuse the Safari token, so match their own markers (EdgiOS,
    // OPiOS, FxiOS, CriOS) BEFORE the generic Version/…Safari branch.
    if     (preg_match('~(?:Edg|EdgA|EdgiOS)/([\d.]+)~', $ua, $m))   { $out['browser']='Edge';    $out['browser_v']=$m[1]; }
    elseif (preg_match('~(?:OPR|OPiOS|Opera)/([\d.]+)~', $ua, $m))   { $out['browser']='Opera';   $out['browser_v']=$m[1]; }
    elseif (preg_match('~(?:Firefox|FxiOS)/([\d.]+)~', $ua, $m))     { $out['browser']='Firefox'; $out['browser_v']=$m[1]; }
    elseif (preg_match('~(?:Chrome|CriOS)/([\d.]+)~', $ua, $m))      { $out['browser']='Chrome';  $out['browser_v']=$m[1]; }
    elseif (preg_match('~Version/([\d.]+).*Safari~', $ua, $m))       { $out['browser']='Safari';  $out['browser_v']=$m[1]; }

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
    elseif (($out['browser'] !== '' || $out['os'] !== '') && !preg_match('~bot|spider|crawler|preview~i', $ua)) $out['device']='desktop';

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

function fastcgi_finish_request_safe(): void {
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
}
