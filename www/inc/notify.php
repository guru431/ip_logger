<?php
declare(strict_types=1);

function tg_send(string $html): bool {
    $tg = $GLOBALS['CFG']['tg'];
    if ($tg['token'] === '' || $tg['chat_id'] === '') {
        return false;
    }
    $url = "https://api.telegram.org/bot{$tg['token']}/sendMessage";
    $data = [
        'chat_id'                  => $tg['chat_id'],
        'text'                     => $html,
        'parse_mode'               => 'HTML',
        'disable_web_page_preview' => true,
    ];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($data),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_CONNECTTIMEOUT => 4,
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($code !== 200) {
        error_log("tg_send http=$code err=$err res=" . substr((string)$res, 0, 300));
        return false;
    }
    return true;
}

// sendMessage caps text at 4096 UTF-16 code units — count those, not code
// points: an emoji is two units, so mb_strlen() undercounts.
function tg_too_long(string $msg): bool {
    return strlen(mb_convert_encoding($msg, 'UTF-16LE', 'UTF-8')) / 2 > 4000;
}

function format_visit_message(array $visit, ?array $slug_row = null): string {
    $kind  = $visit['kind'];
    $emoji = $kind === 'click' ? '🎯' : '👁';
    $head  = $emoji . ' <b>' . tg_escape($kind) . '</b>';

    if ($visit['slug'] || !empty($visit['request_path'])) {
        $rp = $visit['slug'] ? '/' . $visit['slug'] : $visit['request_path'];
        if (mb_strlen($rp) > 160) $rp = mb_substr($rp, 0, 157) . '...';
        if (has_value($visit['query_string'] ?? null)) {
            $q = redact_query((string)$visit['query_string']);
            if (mb_strlen($q) > 160) $q = mb_substr($q, 0, 157) . '...';
            $rp .= '?' . $q;
        }
        $head .= ' <code>' . tg_escape($rp) . '</code>';
        if ($visit['slug'] && has_value($slug_row['label'] ?? null)) {
            $head .= ' <i>(' . tg_escape($slug_row['label']) . ')</i>';
        }
    }

    $lines = [$head];
    $hdrs  = [];
    if (!empty($visit['headers_json'])) $hdrs = json_decode((string)$visit['headers_json'], true) ?: [];

    // 📍 location
    $loc = [];
    if ($visit['country_code']) $loc[] = $visit['country_code'];
    if ($visit['city'])         $loc[] = $visit['city'];
    elseif ($visit['region'])   $loc[] = $visit['region'];
    if ($visit['country_name'] && !$visit['city'] && !$visit['region']) $loc[] = $visit['country_name'];
    if ($visit['asn_org']) {
        $asn = $visit['asn_org'];
        if ($visit['asn']) $asn .= ' (AS' . $visit['asn'] . ')';
        $loc[] = $asn;
    }
    if ($loc) $lines[] = '📍 ' . tg_escape(implode(' · ', $loc));

    // 📡 IP + transport
    $proto = $hdrs['_protocol'] ?? '';
    if (preg_match('~HTTP/([\d.]+)~', $proto, $m)) $proto = 'HTTP/' . $m[1];
    $enc = $hdrs['accept-encoding'] ?? '';
    if ($enc) {
        $tokens = array_map('trim', explode(',', $enc));
        $tokens = array_map(fn($t) => preg_replace('~;.*~', '', $t), $tokens);
        $enc = implode(',', array_slice($tokens, 0, 4));
    }
    $ip_line = '📡 <code>' . tg_escape($visit['ip_str']) . '</code>';
    $trans = array_filter([$proto, $enc]);
    if ($trans) $ip_line .= ' · ' . tg_escape(implode(' · ', $trans));
    if ($visit['is_proxy']) $ip_line .= ' ⚠️<i>proxy hdrs</i>';
    $lines[] = $ip_line;

    // 🌐 UA / language
    $ua_parts = [];
    if ($visit['browser'])   $ua_parts[] = $visit['browser'] . ($visit['browser_v'] ? ' ' . preg_replace('~^(\d+).*~', '$1', $visit['browser_v']) : '');
    if ($visit['os'])        $ua_parts[] = $visit['os'];
    if ($visit['device'] && $visit['device'] !== 'desktop') $ua_parts[] = $visit['device'];
    if ($visit['accept_lang']) {
        $primary = preg_split('~[,;]~', $visit['accept_lang'])[0] ?? '';
        if ($primary) $ua_parts[] = $primary;
    }
    if ($ua_parts) $lines[] = '🌐 ' . tg_escape(implode(' · ', $ua_parts));

    // 📱 Client Hints — Chrome/Edge/Opera/Yandex only, present on subsequent visits after Accept-CH
    $ch_parts = [];
    if (!empty($hdrs['sec-ch-ua-platform-version'])) {
        $pv  = ch_unwrap($hdrs['sec-ch-ua-platform-version']);
        $plt = ch_unwrap($hdrs['sec-ch-ua-platform'] ?? '');
        if ($plt && $pv && $pv !== '0.0.0') $ch_parts[] = $plt . ' ' . $pv;
    }
    if (!empty($hdrs['sec-ch-ua-model'])) {
        $model = ch_unwrap($hdrs['sec-ch-ua-model']);
        if ($model !== '') $ch_parts[] = $model;
    }
    if (!empty($hdrs['sec-ch-ua-arch'])) {
        $arch = ch_unwrap($hdrs['sec-ch-ua-arch']);
        $bits = ch_unwrap($hdrs['sec-ch-ua-bitness'] ?? '');
        if ($arch !== '') $ch_parts[] = $arch . ($bits ? '/' . $bits : '');
    }
    // Mobile flag from CH only — already covered by UA parser otherwise
    if (isset($hdrs['sec-ch-ua-mobile']) && trim($hdrs['sec-ch-ua-mobile']) === '?1' && ($visit['device'] ?? '') !== 'mobile') {
        $ch_parts[] = 'mobile';
    }
    if ($ch_parts) $lines[] = '📱 ' . tg_escape(implode(' · ', $ch_parts));

    // 🎯 Sec-Fetch — show ONLY when context is unusual (e.g. document/navigate = direct URL open)
    if (isset($hdrs['sec-fetch-dest']) || isset($hdrs['sec-fetch-mode']) || isset($hdrs['sec-fetch-site'])) {
        $dest = $hdrs['sec-fetch-dest'] ?? '';
        $mode = $hdrs['sec-fetch-mode'] ?? '';
        $site = $hdrs['sec-fetch-site'] ?? '';
        $is_pixel_default = $dest === 'image' && $mode === 'no-cors';
        $is_click_default = $dest === 'document' && $mode === 'navigate';
        if (!($kind === 'pixel' ? $is_pixel_default : $is_click_default)) {
            $sf = implode(' · ', array_filter(array_map('trim', [$dest, $mode, $site]), 'has_value'));
            if ($sf !== '') $lines[] = '🎯 ' . tg_escape($sf);
        }
    }

    // 🚫 Privacy and data-saving preferences.
    $flags = [];
    if (($hdrs['dnt'] ?? '') === '1') $flags[] = 'DNT';
    if (($hdrs['sec-gpc'] ?? '') === '1') $flags[] = 'GPC';
    if (($hdrs['save-data'] ?? '') === 'on') $flags[] = 'Save-Data';
    if ($flags) $lines[] = '🚫 ' . tg_escape(implode(' · ', $flags));

    // 🔗 referer
    if (!empty($visit['referer'])) {
        $ref = redact_url($visit['referer']);
        if (mb_strlen($ref) > 80) $ref = mb_substr($ref, 0, 77) . '...';
        $lines[] = '🔗 ' . tg_escape($ref);
    }

    // 👆 click target
    if (!empty($visit['target_url'])) {
        $tgt = redact_url($visit['target_url']);
        if (mb_strlen($tgt) > 80) $tgt = mb_substr($tgt, 0, 77) . '...';
        $lines[] = '👆 ' . tg_escape($tgt);
    }

    $lines[] = '🕐 ' . date('Y-m-d H:i:s T');
    $msg = implode("\n", $lines);
    // Header-fed fields (Accept-Language, Client Hints, Sec-Fetch) are not
    // length-bounded, so this can fire; then fall back to the complete <head>
    // line (bounded: path and query are cut above) rather than slicing the
    // assembled HTML mid-tag/entity, which Telegram's parser would reject.
    if (tg_too_long($msg)) $msg = $head . "\n⚠️ <i>(message truncated)</i>";
    return $msg;
}

function format_fingerprint_followup(int $visit_id, array $fp_row, array $hdrs = []): string {
    $bits = [];
    if (!empty($fp_row['headless_score']) && $fp_row['headless_score'] > 0) {
        $bits[] = '🤖 headless=' . $fp_row['headless_score'] . ' (' . tg_escape((string)$fp_row['headless_signals']) . ')';
    }
    if (!empty($fp_row['timezone']))   $bits[] = '🕒 tz=' . tg_escape($fp_row['timezone']);
    $w = $fp_row['screen_w'] ?? null;
    $h = $fp_row['screen_h'] ?? null;
    $ratio = $fp_row['pixel_ratio'] ?? null;
    if (has_value($w) || has_value($h) || has_value($ratio)) {
        $bits[] = '🖥 ' . (has_value($w) ? $w : '—') . '×' . (has_value($h) ? $h : '—')
            . (has_value($ratio) ? '@' . $ratio : '');
    }
    if (!empty($fp_row['webgl_renderer'])) $bits[] = '🎮 ' . tg_escape($fp_row['webgl_renderer']);
    if (!empty($fp_row['platform']))   $bits[] = 'plat=' . tg_escape($fp_row['platform']);
    if (has_value($fp_row['cpu_cores'] ?? null)) $bits[] = 'cores=' . $fp_row['cpu_cores'];
    if (has_value($fp_row['memory_gb'] ?? null)) $bits[] = 'mem=' . $fp_row['memory_gb'] . 'g';
    if (has_value($fp_row['touch_points'] ?? null)) $bits[] = 'touch=' . $fp_row['touch_points'];

    // Client Hints from the /fp.php request itself (Chrome only; arrives because click HTML set Accept-CH)
    if (!empty($hdrs['sec-ch-ua-platform-version'])) {
        $pv = ch_unwrap($hdrs['sec-ch-ua-platform-version']);
        $plt = ch_unwrap($hdrs['sec-ch-ua-platform'] ?? '');
        if ($plt && $pv && $pv !== '0.0.0') $bits[] = '📱 ' . tg_escape($plt . ' ' . $pv);
    }
    if (!empty($hdrs['sec-ch-ua-model'])) {
        $model = ch_unwrap($hdrs['sec-ch-ua-model']);
        if ($model !== '') $bits[] = '📱 model=' . tg_escape($model);
    }
    if (!empty($hdrs['sec-ch-ua-arch'])) {
        $arch = ch_unwrap($hdrs['sec-ch-ua-arch']);
        $bits_v = ch_unwrap($hdrs['sec-ch-ua-bitness'] ?? '');
        if ($arch !== '') $bits[] = 'arch=' . tg_escape($arch . ($bits_v ? '/' . $bits_v : ''));
    }

    if (!$bits) return '';
    $head = "🔬 <b>fp #{$visit_id}</b>";
    $msg = $head . "\n" . implode("\n", array_map(fn($b) => '· ' . $b, $bits));
    // headless_signals (TEXT) and the Client Hints arrive from the client
    // unbounded — same fallback as format_visit_message().
    if (tg_too_long($msg)) $msg = $head . "\n⚠️ <i>(message truncated)</i>";
    return $msg;
}
