<?php
declare(strict_types=1);
require __DIR__ . '/_common.php';
admin_auth_or_login();

$kind    = $_GET['kind']    ?? '';
$slug    = trim((string)($_GET['slug']    ?? ''));
$country = trim((string)($_GET['country'] ?? ''));
$ip      = trim((string)($_GET['ip']      ?? ''));
$days    = (int)($_GET['days'] ?? 7);
$days    = max(0, min(3650, $days));

$where = ['1=1'];
$args  = [];
if (in_array($kind, ['pixel', 'click'], true)) { $where[] = 'v.kind = ?'; $args[] = $kind; }
if ($slug !== '')    { $where[] = 'v.slug = ?';         $args[] = $slug; }
if ($country !== '') { $where[] = 'v.country_code = ?'; $args[] = strtoupper($country); }
if ($ip !== '')      { $where[] = 'v.ip_str = ?';       $args[] = $ip; }
if ($days > 0)       { $where[] = 'v.ts >= NOW() - INTERVAL ' . $days . ' DAY'; }

$sql = "SELECT v.*, f.canvas_hash, f.webgl_renderer, f.timezone, f.headless_score, f.screen_w, f.screen_h, f.platform
        FROM visits v LEFT JOIN fingerprints f ON f.id = v.fingerprint_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY v.ts DESC LIMIT 500";

$st = db()->prepare($sql);
$st->execute($args);
$rows = $st->fetchAll();

$st = db()->prepare('SELECT COUNT(*) FROM visits v WHERE ' . implode(' AND ', $where));
$st->execute($args);
$matched = (int)$st->fetchColumn();

$tot = (int)db()->query('SELECT COUNT(*) FROM visits')->fetchColumn();
$today = (int)db()->query('SELECT COUNT(*) FROM visits WHERE ts >= CURRENT_DATE')->fetchColumn();

header_html('visits');
?>
<div class="toolbar">
  <form method="get" style="display:flex;gap:8px;flex-wrap:wrap">
    <select name="kind">
      <option value="">all kinds</option>
      <option value="pixel" <?= $kind==='pixel'?'selected':'' ?>>pixel</option>
      <option value="click" <?= $kind==='click'?'selected':'' ?>>click</option>
    </select>
    <input name="slug"    placeholder="slug"           value="<?= htmlspecialchars($slug) ?>" size="10">
    <input name="country" placeholder="cc (RU/US/...)" value="<?= htmlspecialchars($country) ?>" size="4">
    <input name="ip"      placeholder="ip"             value="<?= htmlspecialchars($ip) ?>" size="14">
    <input name="days"    placeholder="days back"      value="<?= $days ?>" size="4" type="number">
    <button>filter</button>
    <a class="btn" href="/admin/" style="padding:5px 8px;background:#444;text-decoration:none;border-radius:3px;color:#ddd">reset</a>
  </form>
  <span class="dim">total (all): <b><?= $tot ?></b> | today (all): <b><?= $today ?></b> | matched: <b><?= $matched ?></b> | shown: <b><?= count($rows) ?></b></span>
</div>

<table>
<thead><tr>
<th>ts</th><th>kind</th><th>slug/path</th><th>geo</th><th>asn</th>
<th>ip</th><th>browser</th><th>fp</th><th>id</th>
</tr></thead><tbody>
<?php foreach ($rows as $r):
  $tsHm  = htmlspecialchars(substr((string)$r['ts'], 0, 16));
  $kcls  = $r['kind'] === 'click' ? 'kind-click' : 'kind-pixel';
  $what  = $r['slug'] ?: $r['request_path'];
  $flag  = flag_emoji($r['country_code']);
  $loc   = trim(($r['city'] ? htmlspecialchars($r['city']) : '') . ($r['country_code'] ? ' ' . htmlspecialchars($r['country_code']) : ''));
  $asn   = $r['asn_org'] ? htmlspecialchars($r['asn_org']) . ($r['asn'] ? ' <span class="dim">AS' . (int)$r['asn'] . '</span>' : '') : '<span class="dim">-</span>';
  $ua    = trim(($r['browser'] ?: '') . ' ' . ($r['browser_v'] ? preg_replace('~^(\d+).*~', '$1', $r['browser_v']) : ''));
  $os    = $r['os']     ?: '';
  $fpsig = $r['headless_score']    ? '<span class="warn">⚠️hl=' . (int)$r['headless_score'] . '</span>' : '';
  if ($r['fingerprint_id'])      $fpsig .= ' ✓';
  if ($r['canvas_hash'])         $fpsig .= ' <code>' . htmlspecialchars(substr((string)$r['canvas_hash'], 0, 6), ENT_QUOTES) . '</code>';
?>
<tr>
  <td class="dim"><?= $tsHm ?></td>
  <td class="<?= $kcls ?>"><?= $r['kind'] ?><?= $r['is_proxy'] ? ' <span class="warn">⚠</span>' : '' ?></td>
  <td><code><?= htmlspecialchars((string)$what) ?></code><?php if ($r['target_url']): ?><br><span class="url dim" title="<?= htmlspecialchars($r['target_url']) ?>">→ <?= htmlspecialchars($r['target_url']) ?></span><?php endif ?></td>
  <td><?= $flag ?> <?= $loc ?></td>
  <td><?= $asn ?></td>
  <td><code><?= htmlspecialchars((string)$r['ip_str']) ?></code></td>
  <td><?= htmlspecialchars($ua) ?><br><span class="dim"><?= htmlspecialchars($os) ?></span></td>
  <td><?= $fpsig ?></td>
  <td><a href="/admin/visit.php?id=<?= (int)$r['id'] ?>"><?= (int)$r['id'] ?></a></td>
</tr>
<?php endforeach; ?>
<?php if (!$rows): ?>
<tr><td colspan="9" class="dim" style="text-align:center;padding:24px">No visits matching filter</td></tr>
<?php endif; ?>
</tbody></table>
<?php footer_html();
