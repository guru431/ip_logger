<?php
declare(strict_types=1);
require __DIR__ . '/_common.php';
admin_auth_or_login();

$text = static fn(string $key): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
$kind = $text('kind');
$slug = $text('slug');
$country = $text('country');
$ip = $text('ip');
$days = filter_var($_GET['days'] ?? 7, FILTER_VALIDATE_INT);
$days = $days === false ? 7 : max(0, min(3650, $days));

$filters = [];
if (in_array($kind, ['pixel', 'click'], true)) $filters['kind'] = $kind;
if ($slug !== '') $filters['slug'] = $slug;
if ($country !== '') $filters['country_code'] = strtoupper($country);
if (isset($_GET['ip']) && !is_string($_GET['ip'])) $filters['ip'] = false;
if ($ip !== '') $filters['ip'] = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
$bad_ip = ($filters['ip'] ?? null) === false;
[$rows, $matched, $tot, $today] = visit_journal($filters, $days);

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
<?php if ($bad_ip): ?><p class="warn" role="alert">Enter a valid IPv4 or IPv6 address.</p><?php endif ?>
<?php if (isset($_SESSION['visit_notice'])): ?>
<p role="status"><?= htmlspecialchars($_SESSION['visit_notice']) ?></p>
<?php unset($_SESSION['visit_notice']); endif ?>

<table>
<thead><tr>
<th>ts</th><th>kind</th><th>slug/path</th><th>geo</th><th>asn</th>
<th>ip</th><th>browser</th><th>fp</th><th>id</th>
</tr></thead><tbody>
<?php foreach ($rows as $r):
  $tsHm  = htmlspecialchars(site_timestamp($r['ts'], 'Y-m-d H:i'));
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
  <td><code><?= htmlspecialchars((string)$what) ?></code><?php if ($r['target_url']): $target = htmlspecialchars(redact_url($r['target_url'])); ?><br><span class="url dim" title="<?= $target ?>">→ <?= $target ?></span><?php endif ?></td>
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
