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

    // Forwarded headers (X-Forwarded-For / X-Real-IP / CF-Connecting-IP) are
    // attacker-controlled and only trustworthy when the direct peer is a known
    // reverse proxy. For any other (direct) connection, REMOTE_ADDR is the
    // only authoritative source — using it prevents IP spoofing.
    if (!is_trusted_proxy($remote)) {
        return $remote;
    }

    // Cloudflare sets a single authoritative client IP.
    $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
        return $cf;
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

    $xr = $_SERVER['HTTP_X_REAL_IP'] ?? '';
    if ($xr !== '' && filter_var($xr, FILTER_VALIDATE_IP)) {
        return $xr;
    }

    return $remote;
}

function all_request_headers(): array {
    // Never capture credential-bearing headers: they would be persisted in the
    // DB (visits.headers_json) and could leak secrets sent to the endpoint.
    static $deny = ['cookie' => 1, 'authorization' => 1, 'proxy-authorization' => 1];
    $h = [];
    foreach ($_SERVER as $k => $v) {
        if (strncmp($k, 'HTTP_', 5) === 0) {
            $name = strtolower(str_replace('_', '-', substr($k, 5)));
            if (isset($deny[$name])) continue;
            $h[$name] = (string)$v;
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
    if (preg_match('~(Edg|EdgA)/([\d.]+)~', $ua, $m))         { $out['browser']='Edge';     $out['browser_v']=$m[2]; }
    elseif (preg_match('~(OPR|Opera)/([\d.]+)~', $ua, $m))    { $out['browser']='Opera';    $out['browser_v']=$m[2]; }
    elseif (preg_match('~Firefox/([\d.]+)~', $ua, $m))        { $out['browser']='Firefox';  $out['browser_v']=$m[1]; }
    elseif (preg_match('~Chrome/([\d.]+)~', $ua, $m))         { $out['browser']='Chrome';   $out['browser_v']=$m[1]; }
    elseif (preg_match('~Version/([\d.]+).*Safari~', $ua, $m)){ $out['browser']='Safari';   $out['browser_v']=$m[1]; }
    elseif (preg_match('~(curl|wget|python|Go-http-client|Java)/([\d.]+)~i', $ua, $m)) { $out['browser']=$m[1]; $out['browser_v']=$m[2]; }

    if     (preg_match('~Windows NT 10\.0~', $ua))    $out['os']='Windows 10/11';
    elseif (preg_match('~Windows NT ([\d.]+)~', $ua, $m)) $out['os']='Windows '.$m[1];
    elseif (preg_match('~Mac OS X ([\d_.]+)~', $ua, $m))  $out['os']='macOS '.str_replace('_', '.', $m[1]);
    elseif (preg_match('~Android ([\d.]+)~', $ua, $m))    $out['os']='Android '.$m[1];
    elseif (preg_match('~iPhone OS ([\d_.]+)~', $ua, $m)) $out['os']='iOS '.str_replace('_', '.', $m[1]);
    elseif (preg_match('~Linux~', $ua))                   $out['os']='Linux';

    if (preg_match('~Mobile|Android|iPhone~', $ua)) $out['device']='mobile';
    elseif (preg_match('~iPad|Tablet~', $ua))      $out['device']='tablet';
    return $out;
}

function tg_escape(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function transparent_gif(): string {
    return base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
}
