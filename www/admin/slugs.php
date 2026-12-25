<?php
declare(strict_types=1);
require __DIR__ . '/_common.php';
admin_auth_or_login();

require __DIR__ . '/../inc/slug_form.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    submit_slug_form();
    header('Location: /admin/slugs.php', true, 303);
    exit;
}

[$msg, $err] = $_SESSION['slug_notice'] ?? ['', ''];
unset($_SESSION['slug_notice']);
$draft = $_SESSION['slug_form'] ?? [];
unset($_SESSION['slug_form']);
$value = static fn(string $field): string => htmlspecialchars($draft[$field] ?? '');

$slugs = db()->query("SELECT *, expires_at IS NOT NULL AND expires_at <= NOW() AS expired
                     FROM slugs ORDER BY created_at DESC, id DESC")->fetchAll();
$base  = $GLOBALS['CFG']['site']['base'];
$inspect = filter_input(INPUT_GET, 'inspect', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$confirm = $_GET['confirm'] ?? '';
$selected = null;
foreach ($slugs as $row) {
    if ((int)$row['id'] === $inspect) { $selected = $row; break; }
}

$nonce = header_html('slugs');
?>
<?php if ($msg): ?><div class="card" style="background:#1c4020"><?= htmlspecialchars($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="card" style="background:#402020;color:#faa"><?= htmlspecialchars($err) ?></div><?php endif ?>

<div class="card"><h3 style="margin-top:0">create slug</h3>
<form id="create-slug" method="post" style="display:flex;gap:8px;flex-wrap:wrap">
  <input type="hidden" name="action" value="create"><?= csrf_field() ?>
  <input name="slug" placeholder="slug (empty = random)" value="<?= $value('slug') ?>" maxlength="32" size="14">
  <input name="url" placeholder="https://target.example/..." value="<?= $value('url') ?>" style="flex:1;min-width:min(300px,100%);max-width:100%" required>
  <input name="label" placeholder="label (optional)" value="<?= $value('label') ?>" size="20">
  <label style="max-width:100%">Public title <input name="public_title" value="<?= $value('public_title') ?>" placeholder="optional, visible to recipients" size="30" style="max-width:100%"> <output id="title-count"></output></label>
  <label style="max-width:100%">Public description <input name="public_description" value="<?= $value('public_description') ?>" placeholder="optional, visible to recipients" size="40" style="max-width:100%"> <output id="desc-count"></output></label>
  <button>create</button>
</form>
<div id="preview" hidden style="margin-top:12px;max-width:420px;padding:10px 14px;border-left:3px solid #6cf;background:#1c1c1c">
  <small>Preview · <?= htmlspecialchars((string)parse_url($base, PHP_URL_HOST)) ?></small>
  <div><strong id="preview-title"></strong></div>
  <div id="preview-description"></div>
  <small class="warn" id="preview-hint"></small>
</div></div>

<?php if ($selected):
    [$path, $status, $direct, $indirect] = inspect_slug($selected['slug'], $base, $slugs);
    $names = static fn(array $slugs): string => $slugs ? '/' . htmlspecialchars(implode(', /', $slugs)) : '—';
?>
<div class="card">
  <h3>/<?= htmlspecialchars($selected['slug']) ?></h3>
  <p>Target · <?= dash($selected['target_url']) ?></p>
  <p><a href="<?= htmlspecialchars($base . '/' . $selected['slug']) ?>" target="_blank" rel="noreferrer noopener">Open tracked link</a>
  <?php if (($directUrl = normalized_url($selected['target_url'])) !== null): ?>
    · <a href="<?= htmlspecialchars($directUrl) ?>" target="_blank" rel="noreferrer noopener">Open destination directly</a>
  <?php endif ?></p>
  <p>Label · <?= dash($selected['label']) ?></p>
  <p>Public title · <?= dash($selected['public_title']) ?></p>
  <p>Public description · <?= dash($selected['public_description']) ?></p>
  <p>Route · /<?= htmlspecialchars(implode(' → /', $path)) ?> → <?= htmlspecialchars($status) ?></p>
  <p>Direct dependencies · <?= $names($direct) ?><br>Indirect dependencies · <?= $names($indirect) ?></p>
  <?php if (in_array($confirm, ['disable', 'delete'], true)): ?>
  <form method="post" action="/admin/slugs.php">
    <?= csrf_field() ?><input type="hidden" name="action" value="<?= $confirm === 'delete' ? 'delete' : 'setstate' ?>">
    <input type="hidden" name="id" value="<?= $inspect ?>"><input type="hidden" name="enabled" value="0">
    <button class="btn-danger"><?= $confirm === 'delete' ? 'Delete link' : 'Disable link' ?></button>
    <a href="/admin/slugs.php?inspect=<?= $inspect ?>">Cancel</a>
  </form>
  <?php endif ?>
</div>
<?php elseif ($inspect): ?><p class="warn" role="alert">This link no longer exists.</p><?php endif ?>

<div class="table-wrap"><table>
<thead><tr><th>slug</th><th>label</th><th>target</th><th>visits</th><th>created</th><th>state</th><th></th></tr></thead><tbody>
<?php foreach ($slugs as $s):
  $url_full = $base . '/' . $s['slug'];
?>
<tr>
  <td><a href="/admin/slugs.php?inspect=<?= (int)$s['id'] ?>"><code><?= htmlspecialchars($s['slug']) ?></code></a>
      <button type="button" class="copy-link" aria-label="Copy /<?= htmlspecialchars($s['slug']) ?>">📋</button>
      <span role="status"></span>
      <input class="copy-address" aria-label="Full link address" value="<?= htmlspecialchars($url_full) ?>" readonly hidden></td>
  <td><?= htmlspecialchars((string)$s['label']) ?></td>
  <td><span class="url" title="<?= htmlspecialchars($s['target_url']) ?>"><?= htmlspecialchars($s['target_url']) ?></span></td>
  <td><?= (int)$s['visits_count'] ?> · <a href="/admin/?slug=<?= urlencode($s['slug']) ?>&days=0">view</a></td>
  <td class="dim"><?= htmlspecialchars(site_timestamp($s['created_at'], 'Y-m-d H:i')) ?></td>
  <td><?php if (!$s['enabled']): ?><span class="dim">off</span><?php elseif ($s['expired']): ?><span class="warn">expired</span><?php else: ?><span style="color:#5c5">on</span><?php endif ?></td>
  <td>
    <?php if ($s['enabled']): ?>
    <a href="/admin/slugs.php?inspect=<?= (int)$s['id'] ?>&amp;confirm=disable">disable…</a>
    <?php else: ?>
    <form class="inline" method="post"><input type="hidden" name="action" value="setstate"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="enabled" value="1"><?= csrf_field() ?><button>enable</button></form>
    <?php endif ?>
    <a href="/admin/slugs.php?inspect=<?= (int)$s['id'] ?>&amp;confirm=delete">delete…</a>
  </td>
</tr>
<?php endforeach; ?>
<?php if (!$slugs): ?><tr><td colspan="7" class="dim" style="text-align:center;padding:24px">No slugs yet — create one above</td></tr><?php endif ?>
</tbody></table></div>
<script nonce="<?= $nonce ?>">
const label = document.querySelector('#create-slug input[name=label]');
function validateLabel() {
  label.setCustomValidity(Array.from(label.value).length > 255 ? 'Label must be at most 255 characters.' : '');
}
label.addEventListener('input', validateLabel);
validateLabel();
const title = document.querySelector('#create-slug input[name=public_title]');
const description = document.querySelector('#create-slug input[name=public_description]');
function updatePreview() {
  const t = title.value.trim(), d = description.value.trim();
  const count = (field, text, limit, selector) => {
    const n = Array.from(text).length;
    field.setCustomValidity(n > limit ? 'Use at most ' + limit + ' characters.' : '');
    document.querySelector(selector).textContent = n + '/' + limit;
    return n;
  };
  const tn = count(title, t, 120, '#title-count');
  const dn = count(description, d, 300, '#desc-count');
  document.querySelector('#preview-title').textContent = t || 'Loading…';
  document.querySelector('#preview-description').textContent = d;
  const hints = [];
  if (!t && d) hints.push('Add a title to replace Loading…');
  if (tn > 65 || dn > 160) hints.push('Some apps may shorten the title or description.');
  document.querySelector('#preview-hint').textContent = hints.join(' ');
  document.querySelector('#preview').hidden = false;
}
title.addEventListener('input', updatePreview);
description.addEventListener('input', updatePreview);
updatePreview();
document.querySelectorAll('.copy-link').forEach(function (button) {
  button.addEventListener('click', async function () {
    const cell = button.parentElement;
    const status = cell.querySelector('[role=status]');
    const address = cell.querySelector('.copy-address');
    status.textContent = '';
    try {
      await navigator.clipboard.writeText(address.value);
      status.textContent = 'Copied';
      address.hidden = true;
    } catch (error) {
      status.textContent = 'Select and copy the address';
      address.hidden = false;
      address.focus();
      address.select();
    }
  });
});
</script>
<?php footer_html();
