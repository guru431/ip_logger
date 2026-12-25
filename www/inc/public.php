<?php
declare(strict_types=1);

function handle_pixel(string $path, string $qs): void {
    // Respond first: unlike a click, the response does not depend on the visit
    // row, while the geo lookup, the DB insert (a connect timeout when MariaDB
    // is down) and tg_send() (up to 6 s when Telegram is slow) would all delay
    // the <img>. An image that never loads is worse than a lost log row.
    serve_pixel($path);
    fastcgi_finish_request_safe();
    if (isset($_COOKIE[MUTE_COOKIE]) && browser_muted($_SERVER['REQUEST_TIME'])) return;

    $ip = client_ip();
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $headers = all_request_headers();
    $geo = geo_lookup($ip);
    $uap = parse_ua($ua);

    $visit = [
        'kind'          => 'pixel',
        'slug'          => null,
        'target_url'    => null,
        'ip'            => ip_to_binary($ip),
        'ip_str'        => $ip,
        'forwarded_for' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
        'user_agent'    => $ua,
        'accept_lang'   => $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null,
        'referer'       => redact_url($_SERVER['HTTP_REFERER'] ?? null),
        'request_path'  => '/' . $path,
        'query_string'  => $qs !== '' ? redact_query($qs) : null,
        'headers_json'  => json_encode($headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        'is_proxy'      => looks_like_proxy($headers) ? 1 : 0,
        'browser'       => $uap['browser']   ?: null,
        'browser_v'     => $uap['browser_v'] ?: null,
        'os'            => $uap['os']        ?: null,
        'device'        => $uap['device'],
    ] + $geo;

    // A failed insert (full disk, DB down) must not cost the notification.
    try {
        insert_visit($visit);
    } catch (\Throwable $e) {
        log_db_error('pixel insert_visit failed', $e);
    }

    try {
        tg_send(format_visit_message($visit));
    } catch (\Throwable $e) {
        error_log('pixel tg_send failed: ' . $e->getMessage());
    }
}

function handle_click(string $slug, string $qs): void {
    try {
        $row = find_slug($slug);
        if ($row) {
            $row['target_url'] = normalized_url($row['target_url']);
            if ($row['target_url'] === null || slug_has_cycle($row['slug'], $row['target_url'], true)) {
                http_response_code(409);
                return;
            }
        }
    } catch (\Throwable $e) {
        log_db_error('click target lookup failed', $e);
        http_response_code(503);
        return;
    }
    if (!$row) { http_response_code(404); return; }
    if (isset($_COOKIE[MUTE_COOKIE]) && browser_muted($_SERVER['REQUEST_TIME'])) {
        serve_click_html(0, $row['target_url'], $row['public_title'], $row['public_description']);
        return;
    }

    $ip = client_ip();
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $headers = all_request_headers();
    $geo = geo_lookup($ip);
    $uap = parse_ua($ua);

    $visit = [
        'kind'          => 'click',
        'slug'          => $slug,
        'target_url'    => redact_url($row['target_url']),
        'ip'            => ip_to_binary($ip),
        'ip_str'        => $ip,
        'forwarded_for' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
        'user_agent'    => $ua,
        'accept_lang'   => $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null,
        'referer'       => redact_url($_SERVER['HTTP_REFERER'] ?? null),
        'request_path'  => '/' . $slug,
        'query_string'  => $qs !== '' ? redact_query($qs) : null,
        'headers_json'  => json_encode($headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        'is_proxy'      => looks_like_proxy($headers) ? 1 : 0,
        'browser'       => $uap['browser']   ?: null,
        'browser_v'     => $uap['browser_v'] ?: null,
        'os'            => $uap['os']        ?: null,
        'device'        => $uap['device'],
    ] + $geo;

    // The redirect is the primary function and must happen even if the visit
    // row cannot be written. With no visit ID, the page skips fingerprinting.
    $id = 0;
    try {
        $id = insert_visit($visit);
    } catch (\Throwable $e) {
        log_db_error('click insert_visit failed', $e);
    }
    if ($id > 0) {
        try {
            increment_slug_visits((int)$row['id']);
        } catch (\Throwable $e) {
            log_db_error('click increment failed', $e);
        }
    }

    serve_click_html($id, $row['target_url'], $row['public_title'] ?? null, $row['public_description'] ?? null);
    fastcgi_finish_request_safe();

    try {
        tg_send(format_visit_message($visit, $row));
    } catch (\Throwable $e) {
        error_log('click tg_send failed: ' . $e->getMessage());
    }
}

function serve_pixel(string $path): void {
    // Only image files may come from disk: /index.php is a pixel URL too,
    // and reading it here would serve the raw PHP source.
    static $types = ['gif' => 'image/gif', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];
    $local = dirname(__DIR__) . '/' . basename($path);
    $type = $types[strtolower(pathinfo($local, PATHINFO_EXTENSION))] ?? null;
    if ($type !== null && is_file($local) && filesize($local) > 0) {
        $bin = (string)file_get_contents($local);
    } else {
        $bin = transparent_gif();
        $type = 'image/gif';
    }

    header('Content-Type: ' . $type);
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
    header('Content-Length: ' . strlen($bin));
    // Ask Chromium browsers to send richer client hints on the NEXT request to this origin.
    // No effect on the first hit; useful when the same browser opens another pixel/page later.
    header('Accept-CH: Sec-CH-UA-Platform-Version, Sec-CH-UA-Arch, Sec-CH-UA-Bitness, Sec-CH-UA-Model, Sec-CH-UA-Mobile, Sec-CH-UA-Full-Version-List, Sec-CH-UA-Platform');
    header('Permissions-Policy: ch-ua-platform-version=(self), ch-ua-arch=(self), ch-ua-bitness=(self), ch-ua-model=(self), ch-ua-mobile=(self), ch-ua-full-version-list=(self), ch-ua-platform=(self)');
    echo $bin;
}

function serve_click_html(int $visit_id, string $target, ?string $public_title = null, ?string $public_description = null): void {
    $nonce = html_headers();
    // Accept-CH — Chrome attaches hints to subsequent requests to this origin (e.g. /fp.php).
    // NOT using Critical-CH: it would make Chrome re-fetch this URL with hints, triggering a duplicate visit row.
    header('Accept-CH: Sec-CH-UA-Platform-Version, Sec-CH-UA-Arch, Sec-CH-UA-Bitness, Sec-CH-UA-Model, Sec-CH-UA-Mobile, Sec-CH-UA-Full-Version-List, Sec-CH-UA-Platform');
    header('Permissions-Policy: ch-ua-platform-version=(self), ch-ua-arch=(self), ch-ua-bitness=(self), ch-ua-model=(self), ch-ua-mobile=(self), ch-ua-full-version-list=(self), ch-ua-platform=(self)');
    $vid = (int)$visit_id;
    // JSON_HEX_*: a "</script>" inside the URL must not close the script tag.
    $target_js = json_encode($target, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    $host = parse_url($target, PHP_URL_HOST) ?: 'destination';
    $target_safe = htmlspecialchars($target, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    $has_title = $public_title !== null && $public_title !== '';
    $has_description = $public_description !== null && $public_description !== '';
    ?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="referrer" content="no-referrer">
<title><?= htmlspecialchars($has_title ? $public_title : 'Loading…', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>
<?php if ($has_title): ?>
<meta property="og:title" content="<?= htmlspecialchars($public_title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
<meta property="og:type" content="website">
<?php endif ?>
<?php if ($has_description): ?>
<meta name="description" content="<?= htmlspecialchars($public_description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
<meta property="og:description" content="<?= htmlspecialchars($public_description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
<?php endif ?>
<style>html,body{margin:0;background:#fafafa;font-family:system-ui,sans-serif;color:#888}
.c{position:fixed;inset:0;display:flex;align-items:center;justify-content:center;font-size:14px;padding:1rem;overflow-wrap:anywhere}</style>
<noscript><meta http-equiv="refresh" content="0;url=<?= $target_safe ?>"></noscript>
</head><body>
<div class="c"><a href="<?= $target_safe ?>" id="continue" rel="noreferrer">Continue to <?= htmlspecialchars($host) ?></a></div>
<script nonce="<?= $nonce ?>">
(function () {
  var target = <?= $target_js ?>;
  var link = document.getElementById('continue');
  var redirected = false;
  window.goToTarget = function () {
    if (redirected) return;
    redirected = true;
    location.replace(target);
  };
  link.onclick = function (event) {
    if (redirected || !event || !event.preventDefault) return true;
    event.preventDefault();
    window.goToTarget();
  };
  <?php if ($vid > 0): ?>setTimeout(window.goToTarget, 1500);<?php else: ?>window.goToTarget();<?php endif ?>
})();
</script>
<?php if ($vid > 0): ?>
<script nonce="<?= $nonce ?>">
const VID = <?= $vid ?>;
const TIMEOUT = {};
function withTimeout(p, ms){ return Promise.race([p, new Promise(r=>setTimeout(()=>r(TIMEOUT), ms))]); }
async function hash(s){
  try{
    const buf=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(s));
    return Array.from(new Uint8Array(buf)).map(b=>b.toString(16).padStart(2,'0')).join('').slice(0,32);
  }catch(e){
    // Fallback for insecure context / no SubtleCrypto: DJB2 (weak, last resort).
    let h=5381;for(let i=0;i<s.length;i++)h=((h<<5)+h+s.charCodeAt(i))>>>0;return h.toString(16).padStart(8,'0');
  }
}
async function collect(fp){
  try { fp.tz = Intl.DateTimeFormat().resolvedOptions().timeZone } catch(e){}
  fp.tzOff = new Date().getTimezoneOffset();
  fp.scr = [screen.width, screen.height, screen.availWidth, screen.availHeight, screen.colorDepth];
  fp.dpr = Number.isFinite(window.devicePixelRatio) ? window.devicePixelRatio : null;
  fp.cores = Number.isFinite(navigator.hardwareConcurrency) ? navigator.hardwareConcurrency : null;
  fp.mem = Number.isFinite(navigator.deviceMemory) ? navigator.deviceMemory : null;
  fp.plat = navigator.platform || null;
  fp.langs = navigator.languages || [navigator.language];
  fp.touch = Number.isFinite(navigator.maxTouchPoints) ? navigator.maxTouchPoints : null;
  fp.cookies = navigator.cookieEnabled;
  fp.dnt = navigator.doNotTrack || (window.doNotTrack || null);
  // canvas
  try {
    const c = document.createElement('canvas'); c.width=240; c.height=60;
    const ctx = c.getContext('2d');
    ctx.textBaseline='top'; ctx.font="14px 'Arial'";
    ctx.fillStyle='#f60'; ctx.fillRect(125,1,62,20);
    ctx.fillStyle='#069'; ctx.fillText('ip_logger © 🔎', 2, 15);
    ctx.fillStyle='rgba(102,204,0,0.7)'; ctx.fillText('ip_logger © 🔎', 4, 17);
    fp.canvas = await hash(c.toDataURL());
  } catch(e){ fp.canvasErr = String(e).slice(0,80) }
  // webgl
  try {
    const c = document.createElement('canvas');
    const gl = c.getContext('webgl') || c.getContext('experimental-webgl');
    if (gl) {
      const dbg = gl.getExtension('WEBGL_debug_renderer_info');
      const v = dbg ? gl.getParameter(dbg.UNMASKED_VENDOR_WEBGL) : gl.getParameter(gl.VENDOR);
      const r = dbg ? gl.getParameter(dbg.UNMASKED_RENDERER_WEBGL) : gl.getParameter(gl.RENDERER);
      fp.gpu = [String(v).slice(0,120), String(r).slice(0,255)];
      fp.webglHash = await hash([gl.getParameter(gl.VERSION), gl.getParameter(gl.SHADING_LANGUAGE_VERSION), v, r].join('|'));
    }
  } catch(e){}
  // Audio runs independently: its promise may never settle in some browsers.
  const audio = (async () => { try {
    const Ctor = window.OfflineAudioContext || window.webkitOfflineAudioContext;
    if (Ctor) {
      const ac = new Ctor(1, 5000, 44100);
      const osc = ac.createOscillator(); osc.type='triangle'; osc.frequency.value=10000;
      const cmp = ac.createDynamicsCompressor();
      [['threshold',-50],['knee',40],['ratio',12],['attack',0],['release',0.25]].forEach(([k,v])=>{ if(cmp[k] && cmp[k].setValueAtTime) cmp[k].setValueAtTime(v, ac.currentTime); });
      osc.connect(cmp); cmp.connect(ac.destination); osc.start(0);
      const buf = await ac.startRendering();
      let sum = 0; const data = buf.getChannelData(0);
      for (let i = 4500; i < 5000; i++) sum += Math.abs(data[i]);
      fp.audio = await hash(sum.toString());
    }
  } catch(e){} })();
  // headless
  const sig = [];
  if (navigator.webdriver) sig.push('webdriver');
  if (!navigator.languages || !navigator.languages.length) sig.push('no_langs');
  const desktopChrome = /Chrome/.test(navigator.userAgent) && !/Android|Mobile|Tablet|SamsungBrowser|; wv\)/i.test(navigator.userAgent);
  if (desktopChrome && window.chrome === undefined) sig.push('chrome_obj_missing');
  if (desktopChrome && navigator.plugins && navigator.plugins.length === 0) sig.push('zero_plugins');
  if (/HeadlessChrome|PhantomJS|Selenium/i.test(navigator.userAgent)) sig.push('ua_marker');
  fp.hl = sig.length;
  fp.hlSig = sig;
  // fonts (canvas-based)
  try {
    const baseFonts = ['monospace','sans-serif','serif'];
    const probe = ['Arial','Arial Black','Arial Narrow','Calibri','Cambria','Cambria Math','Comic Sans MS','Consolas','Courier','Courier New','Georgia','Helvetica','Impact','Lucida Console','Lucida Sans Unicode','Microsoft Sans Serif','Palatino','Palatino Linotype','Segoe UI','Tahoma','Times','Times New Roman','Trebuchet MS','Verdana','Webdings','Wingdings','MS Gothic','MS Mincho','Yu Gothic','Roboto','Open Sans','Liberation Sans','DejaVu Sans','Ubuntu','Cantarell','Noto Sans CJK','SF Pro','Helvetica Neue','American Typewriter'];
    const c = document.createElement('canvas'); c.width=200; c.height=40;
    const ctx = c.getContext('2d');
    const measure = f => { ctx.font='32px '+f; return ctx.measureText('mmmmmmmmmmlli').width };
    const baseW = baseFonts.map(measure);
    const detected = [];
    probe.forEach(f => {
      for (let i = 0; i < baseFonts.length; i++) {
        if (Math.abs(measure(f + ',' + baseFonts[i]) - baseW[i]) > 0.5) { detected.push(f); return; }
      }
    });
    fp.fonts = detected;
  } catch(e){}
  if (await withTimeout(audio, 200) === TIMEOUT) fp.audioTo = 1;
  return fp;
}
async function send(fp){
  const body = JSON.stringify({v: VID, fp: fp});
  const keepalive = typeof Request === 'function' && 'keepalive' in Request.prototype;
  if (!keepalive && navigator.sendBeacon) {
    try {
      if (navigator.sendBeacon('/fp.php', new Blob([body], {type:'application/json'}))) return;
    } catch(e){}
  }
  try {
    await fetch('/fp.php', {
      method: 'POST', credentials: 'omit', cache: 'no-store',
      headers: {'Content-Type':'application/json'},
      body, keepalive
    });
  } catch(e){}
}
(async () => {
  const fp = {};
  try { if (await withTimeout(collect(fp), 1000) === TIMEOUT) fp.to = 1 } catch(e){ fp.err = String(e).slice(0,200) }
  send({...fp});
  window.goToTarget();
})();
</script>
<?php endif ?>
</body></html><?php
}
