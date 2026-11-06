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
            $slug = trim((string)($_POST['slug'] ?? ''));
            $url  = trim((string)($_POST['url']  ?? ''));
            $label = trim((string)($_POST['label'] ?? ''));
            $public_title = trim((string)($_POST['public_title'] ?? ''));
            $public_description = trim((string)($_POST['public_description'] ?? ''));
            if ($slug === '') $slug = generate_slug(6);
            if (!preg_match('~^[A-Za-z0-9_-]{3,32}$~', $slug)) {
                $ferr = 'slug must be 3-32 chars [A-Za-z0-9_-]';
            } elseif (in_array(strtolower($slug), RESERVED_SLUGS, true)) {
                $ferr = "slug '$slug' is reserved (collides with a system path)";
            } elseif (!safe_url($url)) {
                $ferr = 'target URL must be http(s)://...';
            } elseif (mb_strlen($public_title, 'UTF-8') > 120 || mb_strlen($public_description, 'UTF-8') > 300) {
                $ferr = 'public title/description must be at most 120/300 characters';
            } else {
                try {
                    if (slug_has_cycle($slug, $url)) {
                        $ferr = 'target URL creates a redirect cycle';
                    } else {
                        db()->prepare("INSERT INTO slugs (slug, target_url, label, public_title, public_description) VALUES (?,?,?,?,?)")
                            ->execute([$slug, $url, $label !== '' ? $label : null, $public_title !== '' ? $public_title : null, $public_description !== '' ? $public_description : null]);
                        $flash = "Created /$slug";
                    }
                } catch (\PDOException $e) {
                    $duplicate = ($e->errorInfo[1] ?? null) === 1062;
                    if (!$duplicate) log_db_error('slug create failed', $e);
                    $ferr = 'DB error: ' . ($duplicate ? 'slug already exists' : 'see logs');
                }
            }
        } elseif ($action === 'setstate' || $action === 'delete') {
            // Same guard as visit.php: rejects empty, non-numeric and array ids.
            $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id) {
                $ferr = 'bad id';
            } elseif ($action === 'setstate') {
                // Set the explicit desired state (not a flip): a repeated POST is
                // idempotent, so a refresh cannot re-enable a disabled slug.
                $want = (int)(($_POST['enabled'] ?? '0') === '1');
                db()->prepare("UPDATE slugs SET enabled = ? WHERE id = ?")->execute([$want, $id]);
                $flash = "#$id " . ($want ? 'enabled' : 'disabled');
            } else {
                db()->prepare("DELETE FROM slugs WHERE id = ?")->execute([$id]);
                $flash = "Deleted #$id";
            }
        }
    }
    $q = $ferr !== '' ? 'err=' . rawurlencode($ferr) : 'msg=' . rawurlencode($flash);
    http_response_code(303);
    header('Location: /admin/slugs.php?' . $q);
    exit;
}

$msg = (string)($_GET['msg'] ?? '');
$err = (string)($_GET['err'] ?? '');

$slugs = db()->query("SELECT * FROM slugs ORDER BY created_at DESC")->fetchAll();
$base  = $GLOBALS['CFG']['site']['base'];

header_html('slugs');
?>
<?php if ($msg): ?><div class="card" style="background:#1c4020"><?= htmlspecialchars($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="card" style="background:#402020;color:#faa"><?= htmlspecialchars($err) ?></div><?php endif ?>

<div class="card"><h3 style="margin-top:0">create slug</h3>
<form method="post" style="display:flex;gap:8px;flex-wrap:wrap">
  <input type="hidden" name="action" value="create"><?= csrf_field() ?>
  <input name="slug"  placeholder="slug (empty = random)" size="14">
  <input name="url"   placeholder="https://target.example/..." style="flex:1;min-width:min(300px,100%);max-width:100%" required>
  <input name="label" placeholder="label (optional)" size="20">
  <label style="max-width:100%">Public title <input name="public_title" placeholder="optional, visible to recipients" maxlength="120" size="30" style="max-width:100%"></label>
  <label style="max-width:100%">Public description <input name="public_description" placeholder="optional, visible to recipients" maxlength="300" size="40" style="max-width:100%"></label>
  <button>create</button>
</form></div>

<table>
<thead><tr><th>slug</th><th>label</th><th>target</th><th>visits</th><th>created</th><th>state</th><th></th></tr></thead><tbody>
<?php foreach ($slugs as $s):
  $url_full = $base . '/' . $s['slug'];
?>
<tr>
  <td><a href="<?= htmlspecialchars($url_full) ?>" target="_blank" rel="noreferrer noopener"><code><?= htmlspecialchars($s['slug']) ?></code></a>
      <button type="button" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($url_full, ENT_QUOTES) ?>')" style="padding:2px 5px;font-size:10px;margin-left:4px">📋</button></td>
  <td><?= htmlspecialchars((string)$s['label']) ?></td>
  <td><span class="url" title="<?= htmlspecialchars($s['target_url']) ?>"><?= htmlspecialchars($s['target_url']) ?></span></td>
  <td><?= (int)$s['visits_count'] ?> · <a href="/admin/?slug=<?= urlencode($s['slug']) ?>&days=0">view</a></td>
  <td class="dim"><?= htmlspecialchars(substr((string)$s['created_at'], 0, 16)) ?></td>
  <td><?= $s['enabled'] ? '<span style="color:#5c5">on</span>' : '<span class="dim">off</span>' ?></td>
  <td>
    <form class="inline" method="post"><input type="hidden" name="action" value="setstate"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="enabled" value="<?= $s['enabled'] ? '0' : '1' ?>"><?= csrf_field() ?><button><?= $s['enabled'] ? 'disable' : 'enable' ?></button></form>
    <form class="inline" method="post" onsubmit="return confirm('delete /<?= htmlspecialchars($s['slug'], ENT_QUOTES) ?>?')"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><?= csrf_field() ?><button class="btn-danger">×</button></form>
  </td>
</tr>
<?php endforeach; ?>
<?php if (!$slugs): ?><tr><td colspan="7" class="dim" style="text-align:center;padding:24px">No slugs yet — create one above</td></tr><?php endif ?>
</tbody></table>
<?php footer_html();
