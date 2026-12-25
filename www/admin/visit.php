<?php
declare(strict_types=1);
require __DIR__ . '/_common.php';
admin_auth_or_login();

// FILTER_VALIDATE_INT rejects non-numeric values and arrays (?id[]=1),
// so $id is always a positive integer past this guard.
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false || $id === null) visit_error(400, 'Enter a positive visit ID.');

$error = '';
$back = $_SESSION['journal_url'] ?? '/admin/';
$confirm = ($_GET['confirm'] ?? '') === 'delete';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_verify()) visit_error(403, 'Session expired. Reload the visit and try again.');
    $action = $_POST['action'] ?? '';
    if ($action === 'save_note' && !$confirm) {
        try {
            save_visit_note($id, $_POST['note'] ?? null);
            $_SESSION['note_saved'] = $id;
            header("Location: /admin/visit.php?id=$id", true, 303);
            exit;
        } catch (InvalidArgumentException $e) {
            visit_error(400, $e->getMessage());
        } catch (Throwable $e) {
            log_db_error('visit note failed', $e);
            visit_error(500, 'Could not save this note. Try again.');
        }
    }
    if ($action !== 'delete_visit' || !$confirm) visit_error(403, 'Confirm the deletion on the visit page first.');
    try {
        $_SESSION['visit_notice'] = delete_visit($id) ? "Deleted visit #$id" : "Visit #$id is already gone";
        header('Location: ' . $back, true, 303);
        exit;
    } catch (Throwable $e) {
        log_db_error('visit deletion failed', $e);
        http_response_code(500);
        $error = 'Could not delete the visit. Check the application log and try again.';
    }
}

$st = db()->prepare(
    "SELECT v.*, f.canvas_hash, f.webgl_hash, f.webgl_renderer, f.webgl_vendor, f.audio_hash,
            f.timezone, f.timezone_offset, f.screen_w, f.screen_h, f.avail_w, f.avail_h,
            f.color_depth, f.pixel_ratio, f.cpu_cores, f.memory_gb, f.platform, f.languages,
            f.fonts, f.touch_points, f.cookies_enabled, f.do_not_track,
            f.headless_score, f.headless_signals, f.raw_json AS fp_raw,
            (SELECT COUNT(*) FROM fingerprints WHERE visit_id = v.id) AS fingerprint_count
     FROM visits v LEFT JOIN fingerprints f ON f.id = v.fingerprint_id
     WHERE v.id = ?"
);
$st->execute([$id]);
$r = $st->fetch();
if (!$r) visit_error(404, 'This visit no longer exists.');

$headers = redact_headers(json_decode((string)$r['headers_json'], true) ?: []);
$geo = implode(', ', array_filter([$r['country_name'], $r['city'], $r['region']], 'has_value'));
$browser = trim(($r['browser'] ?? '') . ' ' . ($r['browser_v'] ?? ''));
$parsed = implode(' · ', array_filter([$browser, $r['os'], $r['device']], 'has_value'));
$timestamp = htmlspecialchars(site_timestamp($r['ts']));

header_html("visit #$id");
?>
<div class="card"><h3 style="margin-top:0">visit #<?= $id ?></h3>
<table><tr><th>ts</th><td><?= $timestamp ?></td></tr>
<tr><th>kind</th><td><span class="kind-<?= $r['kind'] ?>"><?= $r['kind'] ?></span></td></tr>
<?php if ($r['slug']): ?><tr><th>slug</th><td><code><?= journal_link('slug', $r['slug']) ?></code></td></tr><?php endif ?>
<tr><th>path</th><td><code><?= dash($r['request_path']) ?></code><?php if (has_value($r['query_string'])): ?><span class="dim">?<?= htmlspecialchars(redact_query($r['query_string'])) ?></span><?php endif ?></td></tr>
<?php if ($r['target_url']): ?><tr><th>target (redacted)</th><td><?= htmlspecialchars(redact_url($r['target_url'])) ?></td></tr><?php endif ?>
<tr><th>ip</th><td><code><?= journal_link('ip', $r['ip_str']) ?></code><?= $r['is_proxy'] ? ' <span class="warn">⚠ proxy headers</span>' : '' ?></td></tr>
<?php if ($r['forwarded_for']): ?><tr><th>x-forwarded-for</th><td><code><?= htmlspecialchars((string)$r['forwarded_for']) ?></code></td></tr><?php endif ?>
<tr><th>geo</th><td><?= flag_emoji($r['country_code']) ?> <?= $r['country_code'] ? journal_link('country', $r['country_code']) : '' ?>
  <?= $r['country_code'] ? htmlspecialchars($geo) : dash($geo) ?>
  <?php if ($r['latitude'] !== null && $r['longitude'] !== null): ?><br><a target="_blank" rel="noreferrer noopener" href="https://www.openstreetmap.org/?mlat=<?= $r['latitude'] ?>&mlon=<?= $r['longitude'] ?>&zoom=10"><?= $r['latitude'] ?>, <?= $r['longitude'] ?></a><?php endif ?></td></tr>
<tr><th>asn</th><td><?= htmlspecialchars((string)$r['asn_org']) ?><?php if ($r['asn']): ?> <span class="dim">AS<?= (int)$r['asn'] ?></span><?php endif ?></td></tr>
<tr><th>UA</th><td><?= htmlspecialchars((string)$r['user_agent']) ?></td></tr>
<tr><th>parsed</th><td><?= dash($parsed) ?></td></tr>
<tr><th>accept-lang</th><td><?= htmlspecialchars((string)$r['accept_lang']) ?></td></tr>
<?php if ($r['referer']): ?><tr><th>referer</th><td><?= htmlspecialchars(redact_url($r['referer'])) ?></td></tr><?php endif ?>
</table></div>

<?php if (!$confirm): ?>
<form class="card toolbar" method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_note">
    <label for="note">Private note (up to 255 characters)</label>
    <input id="note" name="note" style="flex:1" value="<?= htmlspecialchars($r['note'] ?? '') ?>">
    <button>Save note</button>
    <?php if (($_SESSION['note_saved'] ?? null) === $id): ?><span role="status">Saved</span><?php endif ?>
    <?php unset($_SESSION['note_saved']) ?>
</form>
<?php endif ?>

<?php require __DIR__ . '/../inc/visit_fingerprint.php'; ?>

<details><summary>request headers</summary><pre><?= htmlspecialchars(json_encode((object)$headers, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre></details>

<?php if ($confirm): ?>
<div class="card">
  <h3>Delete visit #<?= $id ?>?</h3>
  <p><?= $timestamp ?> · <?= (int)$r['fingerprint_count'] ?> related fingerprint records</p>
  <p>Telegram messages already delivered will remain.</p>
  <?php if ($error !== ''): ?><p class="warn" role="alert"><?= htmlspecialchars($error) ?></p><?php endif ?>
  <form method="post" action="/admin/visit.php?id=<?= $id ?>&amp;confirm=delete">
    <?= csrf_field() ?><input type="hidden" name="action" value="delete_visit">
    <button class="btn-danger">Delete visit and fingerprint records</button>
    <a href="/admin/visit.php?id=<?= $id ?>">Cancel</a>
  </form>
</div>
<?php else: ?>
<p><a href="<?= htmlspecialchars($back) ?>">← visits</a> · <a href="/admin/visit.php?id=<?= $id ?>&amp;confirm=delete">Delete this visit…</a></p>
<?php endif ?>
<?php footer_html();
