<?php if ($r['fingerprint_id']): ?>
<div class="card"><h3 style="margin-top:0">fingerprint <span class="dim">#<?= (int)$r['fingerprint_id'] ?></span></h3>
<table>
<tr><th>canvas</th><td><code><?= dash($r['canvas_hash']) ?></code></td></tr>
<tr><th>webgl</th><td><?= dash(implode(' / ', array_filter([$r['webgl_vendor'], $r['webgl_renderer']], 'has_value'))) ?></td></tr>
<tr><th>webgl hash</th><td><code><?= dash($r['webgl_hash']) ?></code></td></tr>
<tr><th>audio</th><td><code><?= dash($r['audio_hash']) ?></code></td></tr>
<tr><th>screen</th><td><?= dash($r['screen_w']) ?>×<?= dash($r['screen_h']) ?> (avail <?= dash($r['avail_w']) ?>×<?= dash($r['avail_h']) ?>) @<?= dash($r['pixel_ratio']) ?>x · depth <?= dash($r['color_depth']) ?></td></tr>
<tr><th>cpu/ram</th><td><?= dash($r['cpu_cores']) ?> cores / <?= dash($r['memory_gb']) ?> GB</td></tr>
<tr><th>platform</th><td><?= dash($r['platform']) ?></td></tr>
<tr><th>languages</th><td><?= dash($r['languages']) ?></td></tr>
<tr><th>tz</th><td><?= dash($r['timezone']) ?> (<?= utc_offset($r['timezone_offset']) ?>)</td></tr>
<tr><th>touch</th><td><?= dash($r['touch_points']) ?></td></tr>
<tr><th>cookies/dnt</th><td>cookies=<?= $r['cookies_enabled'] === null ? '—' : ($r['cookies_enabled'] ? '✓' : '✗') ?> · dnt=<?= dash($r['do_not_track']) ?></td></tr>
<tr><th>headless</th><td><?php if ($r['headless_score'] === null): ?><span class="dim">n/a</span><?php elseif ((int)$r['headless_score'] > 0): ?><span class="warn">score=<?= (int)$r['headless_score'] ?></span><?php else: ?><span class="dim">0 (none)</span><?php endif ?> <span class="dim"><?= htmlspecialchars((string)$r['headless_signals']) ?></span></td></tr>
<tr><th>fonts</th><td><?php
  $fa = explode(',', (string)$r['fonts']);
  if (!array_filter(array_map('trim', $fa), 'has_value')) echo '—';
  foreach ($fa as $f) if (trim($f) !== '') echo '<span class="pill">' . htmlspecialchars(trim($f)) . '</span>';
?></td></tr>
</table>
<details><summary>raw fingerprint json</summary><pre><?= htmlspecialchars((string)$r['fp_raw']) ?></pre></details>
</div>
<?php endif ?>
