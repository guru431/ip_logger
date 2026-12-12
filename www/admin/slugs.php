<?php
declare(strict_types=1);
require __DIR__ . '/_common.php';
admin_auth_or_login();

// Slug names that collide with a real file/dir or a routed path: the vhost
// DirectoryMatch / .htaccess rewrite handles them before find_slug() ever runs,
// so such a slug would be created but unreachable. Reject them up front.
const RESERVED_SLUGS = ['admin', 'inc', 'lib', 'vendor', 'geoip', 'fp', 'index', 'robots', 'favicon', 'i'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // POST → 303 → GET (Post/Redirect/Get). A browser refresh then re-issues the
    // GET, never the mutation, so a toggle/create is not silently repeated.
    $flash = $ferr = '';
    if (!csrf_verify()) {
        $ferr = 'Invalid CSRF token — reload the page and try again';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'create') {
            $draft = [];
            $valid_text = true;
            foreach (['slug', 'url', 'label', 'public_title', 'public_description'] as $field) {
                $input = $_POST[$field] ?? '';
                if (!is_string($input) || !mb_check_encoding($input, 'UTF-8')) {
                    $valid_text = false;
                    $input = '';
                }
                $draft[$field] = $input;
            }
            [$slug, $url, $label, $public_title, $public_description] = array_values(array_map('trim', $draft));
            if ($slug === '') $slug = generate_slug(6);
            if (!$valid_text) {
                $ferr = 'Enter valid text in the link fields';
            } elseif (!preg_match('~\A[A-Za-z0-9_-]{3,32}\z~', $slug)) {
                $ferr = 'slug must be 3-32 chars [A-Za-z0-9_-]';
            } elseif (in_array(strtolower($slug), RESERVED_SLUGS, true)) {
                $ferr = "slug '$slug' is reserved (collides with a system path)";
            } elseif (!safe_url($url)) {
                $ferr = 'target URL must be http(s)://...';
            } elseif (mb_strlen($label, 'UTF-8') > 255) {
                $ferr = 'label must be at most 255 characters';
            } elseif (mb_strlen($public_title, 'UTF-8') > 120 || mb_strlen($public_description, 'UTF-8') > 300) {
                $ferr = 'public title/description must be at most 120/300 characters';
            } else {
                try {
                    if (!create_slug($slug, $url, $label, $public_title, $public_description)) {
                        $ferr = 'target URL creates a redirect cycle';
                    } else {
                        $flash = "Created /$slug";
                    }
                } catch (\Throwable $e) {
                    $duplicate = $e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062;
                    if (!$duplicate) log_db_error('slug create failed', $e);
                    $ferr = 'DB error: ' . ($duplicate ? 'slug already exists' : 'see logs');
                }
            }
            if ($ferr !== '') $_SESSION['slug_form'] = $draft;
            else unset($_SESSION['slug_form']);
        } elseif ($action === 'setstate' || $action === 'delete') {
            // Same guard as visit.php: rejects empty, non-numeric and array ids.
            $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id) {
                $ferr = 'bad id';
            } else {
                $want = $action === 'delete' ? null : (int)(($_POST['enabled'] ?? '0') === '1');
                try {
                    $result = change_slug($id, $want);
                    $state = $want ? 'enabled' : 'disabled';
                    if ($result === 'missing') $ferr = "Link #$id no longer exists";
                    elseif ($result === 'deleted') $flash = "Deleted #$id";
                    elseif ($result === 'unchanged') $flash = "#$id was already $state";
                    else $flash = "#$id $state";
                } catch (Throwable $e) {
                    log_db_error('slug change failed', $e);
                    $ferr = "Could not change link #$id. See application log.";
                }
            }
        }
    }
    $q = $ferr !== '' ? 'err=' . rawurlencode($ferr) : 'msg=' . rawurlencode($flash);
    http_response_code(303);
    header('Location: /admin/slugs.php?' . $q);
    exit;
}

$msg = is_string($_GET['msg'] ?? null) ? $_GET['msg'] : '';
$err = is_string($_GET['err'] ?? null) ? $_GET['err'] : '';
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

header_html('slugs');
?>
<?php if ($msg): ?><div class="card" style="background:#1c4020"><?= htmlspecialchars($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="card" style="background:#402020;color:#faa"><?= htmlspecialchars($err) ?></div><?php endif ?>

<div class="card"><h3 style="margin-top:0">create slug</h3>
<form id="create-slug" method="post" style="display:flex;gap:8px;flex-wrap:wrap">
  <input type="hidden" name="action" value="create"><?= csrf_field() ?>
  <input name="slug" placeholder="slug (empty = random)" value="<?= $value('slug') ?>" maxlength="32" size="14">
  <input name="url" placeholder="https://target.example/..." value="<?= $value('url') ?>" style="flex:1;min-width:min(300px,100%);max-width:100%" required>
  <input name="label" placeholder="label (optional)" value="<?= $value('label') ?>" size="20">
  <label style="max-width:100%">Public title <input name="public_title" value="<?= $value('public_title') ?>" placeholder="optional, visible to recipients" maxlength="120" size="30" style="max-width:100%"></label>
  <label style="max-width:100%">Public description <input name="public_description" value="<?= $value('public_description') ?>" placeholder="optional, visible to recipients" maxlength="300" size="40" style="max-width:100%"></label>
  <button>create</button>
</form></div>

<?php if ($selected):
    [$path, $status, $direct, $indirect] = inspect_slug($selected['slug'], $base, $slugs);
    $names = static fn(array $slugs): string => $slugs ? '/' . htmlspecialchars(implode(', /', $slugs)) : '—';
?>
<div class="card">
  <h3>/<?= htmlspecialchars($selected['slug']) ?></h3>
  <p><a href="<?= htmlspecialchars($base . '/' . $selected['slug']) ?>" target="_blank" rel="noreferrer noopener">Open tracked link</a></p>
  <p>Public title · <?= htmlspecialchars($selected['public_title'] ?? '') ?></p>
  <p>Public description · <?= htmlspecialchars($selected['public_description'] ?? '') ?></p>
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

<table>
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
  <td><?= $s['enabled'] ? '<span style="color:#5c5">on</span>' : '<span class="dim">off</span>' ?></td>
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
</tbody></table>
<script>
const label = document.querySelector('#create-slug input[name=label]');
function validateLabel() {
  label.setCustomValidity(Array.from(label.value).length > 255 ? 'Label must be at most 255 characters.' : '');
}
label.addEventListener('input', validateLabel);
validateLabel();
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
