<?php
declare(strict_types=1);
require __DIR__ . '/_common.php';
admin_auth_or_login();

// FILTER_VALIDATE_INT rejects non-numeric values and arrays (?id[]=1),
// so $id is always a positive integer past this guard.
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false || $id === null) { http_response_code(400); exit; }

$st = db()->prepare(
    "SELECT v.*, f.canvas_hash, f.webgl_renderer, f.webgl_vendor, f.audio_hash,
            f.timezone, f.timezone_offset, f.screen_w, f.screen_h, f.avail_w, f.avail_h,
            f.color_depth, f.pixel_ratio, f.cpu_cores, f.memory_gb, f.platform, f.languages,
            f.fonts, f.touch_points, f.cookies_enabled, f.do_not_track,
            f.headless_score, f.headless_signals, f.raw_json AS fp_raw
     FROM visits v LEFT JOIN fingerprints f ON f.id = v.fingerprint_id
     WHERE v.id = ?"
);
$st->execute([$id]);
$r = $st->fetch();
if (!$r) { http_response_code(404); exit; }

// A fingerprint row can exist with individual probes NULL (unsupported / failed
// / not reported). Render NULL as "—" so a missing probe is not shown as a real
// 0 or ✗, which would read as a genuine measurement.
$dash = static fn($v): string => ($v === null || $v === '') ? '—' : htmlspecialchars((string)$v);

header_html("visit #$id");
?>
<div class="card"><h3 style="margin-top:0">visit #<?= $id ?></h3>
<table><tr><th>ts</th><td><?= htmlspecialchars((string)$r['ts']) ?></td></tr>
<tr><th>kind</th><td><span class="kind-<?= $r['kind'] ?>"><?= $r['kind'] ?></span></td></tr>
<?php if ($r['slug']): ?><tr><th>slug</th><td><code><?= htmlspecialchars($r['slug']) ?></code></td></tr><?php endif ?>
<tr><th>path</th><td><code><?= htmlspecialchars((string)$r['request_path']) ?></code><?php if ($r['query_string']): ?><span class="dim">?<?= htmlspecialchars($r['query_string']) ?></span><?php endif ?></td></tr>
<?php if ($r['target_url']): ?><tr><th>target</th><td><?php if (safe_url((string)$r['target_url'])): ?><a href="<?= htmlspecialchars($r['target_url']) ?>" target="_blank" rel="noreferrer noopener"><?= htmlspecialchars($r['target_url']) ?></a><?php else: ?><?= htmlspecialchars((string)$r['target_url']) ?><?php endif ?></td></tr><?php endif ?>
<tr><th>ip</th><td><code><?= htmlspecialchars((string)$r['ip_str']) ?></code><?= $r['is_proxy'] ? ' <span class="warn">⚠ proxy headers</span>' : '' ?></td></tr>
<?php if ($r['forwarded_for']): ?><tr><th>x-forwarded-for</th><td><code><?= htmlspecialchars((string)$r['forwarded_for']) ?></code></td></tr><?php endif ?>
<tr><th>geo</th><td><?= flag_emoji($r['country_code']) ?> <?= htmlspecialchars((string)$r['country_name']) ?>,
  <?= htmlspecialchars((string)$r['city']) ?> <span class="dim"><?= htmlspecialchars((string)$r['region']) ?></span>
  <?php if ($r['latitude'] !== null && $r['longitude'] !== null): ?><br><a target="_blank" rel="noreferrer noopener" href="https://www.openstreetmap.org/?mlat=<?= $r['latitude'] ?>&mlon=<?= $r['longitude'] ?>&zoom=10"><?= $r['latitude'] ?>, <?= $r['longitude'] ?></a><?php endif ?></td></tr>
<tr><th>asn</th><td><?= htmlspecialchars((string)$r['asn_org']) ?><?php if ($r['asn']): ?> <span class="dim">AS<?= (int)$r['asn'] ?></span><?php endif ?></td></tr>
<tr><th>UA</th><td><?= htmlspecialchars((string)$r['user_agent']) ?></td></tr>
<tr><th>parsed</th><td><?= htmlspecialchars(($r['browser'] ?? '') . ' ' . ($r['browser_v'] ?? '')) ?> · <?= htmlspecialchars((string)$r['os']) ?> · <?= htmlspecialchars((string)$r['device']) ?></td></tr>
<tr><th>accept-lang</th><td><?= htmlspecialchars((string)$r['accept_lang']) ?></td></tr>
<?php if ($r['referer']): ?><tr><th>referer</th><td><?= htmlspecialchars((string)$r['referer']) ?></td></tr><?php endif ?>
</table></div>

<?php if ($r['fingerprint_id']): ?>
<div class="card"><h3 style="margin-top:0">fingerprint <span class="dim">#<?= (int)$r['fingerprint_id'] ?></span></h3>
<table>
<tr><th>canvas</th><td><code><?= htmlspecialchars((string)$r['canvas_hash']) ?></code></td></tr>
<tr><th>webgl</th><td><?= htmlspecialchars((string)$r['webgl_vendor']) ?> / <?= htmlspecialchars((string)$r['webgl_renderer']) ?></td></tr>
<tr><th>audio</th><td><code><?= htmlspecialchars((string)$r['audio_hash']) ?></code></td></tr>
<tr><th>screen</th><td><?php if ($r['screen_w'] === null): ?><span class="dim">—</span><?php else: ?><?= (int)$r['screen_w'] ?>×<?= (int)$r['screen_h'] ?> (avail <?= (int)$r['avail_w'] ?>×<?= (int)$r['avail_h'] ?>) @<?= $dash($r['pixel_ratio']) ?>x · depth <?= $dash($r['color_depth']) ?><?php endif ?></td></tr>
<tr><th>cpu/ram</th><td><?= $dash($r['cpu_cores']) ?> cores / <?= $dash($r['memory_gb']) ?> GB</td></tr>
<tr><th>platform</th><td><?= $dash($r['platform']) ?></td></tr>
<tr><th>languages</th><td><?= $dash($r['languages']) ?></td></tr>
<tr><th>tz</th><td><?= $dash($r['timezone']) ?> (offset <?= $dash($r['timezone_offset']) ?>)</td></tr>
<tr><th>touch</th><td><?= $dash($r['touch_points']) ?></td></tr>
<tr><th>cookies/dnt</th><td>cookies=<?= $r['cookies_enabled'] === null ? '—' : ($r['cookies_enabled'] ? '✓' : '✗') ?> · dnt=<?= $dash($r['do_not_track']) ?></td></tr>
<tr><th>headless</th><td><?php if ($r['headless_score'] === null): ?><span class="dim">n/a</span><?php elseif ((int)$r['headless_score'] > 0): ?><span class="warn">score=<?= (int)$r['headless_score'] ?></span><?php else: ?><span class="dim">0 (none)</span><?php endif ?> <span class="dim"><?= htmlspecialchars((string)$r['headless_signals']) ?></span></td></tr>
<tr><th>fonts</th><td><?php
  $fa = explode(',', (string)$r['fonts']);
  foreach ($fa as $f) if (trim($f) !== '') echo '<span class="pill">' . htmlspecialchars(trim($f)) . '</span>';
?></td></tr>
</table>
<details><summary>raw fingerprint json</summary><pre><?= htmlspecialchars((string)$r['fp_raw']) ?></pre></details>
</div>
<?php endif ?>

<details><summary>request headers</summary><pre><?= htmlspecialchars((string)$r['headers_json']) ?></pre></details>

<p><a href="javascript:history.back()">← back</a></p>
<?php footer_html();
