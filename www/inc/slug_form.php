<?php
declare(strict_types=1);

function submit_slug_form(): void {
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
            } elseif (($url = normalized_url($url, $urlError)) === null) {
                $ferr = $urlError;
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
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id) {
                $ferr = 'bad id';
            } else {
                $want = $action === 'delete' ? null : (int)(($_POST['enabled'] ?? '0') === '1');
                try {
                    [$result, $slug] = change_slug($id, $want);
                    $state = $want ? 'enabled' : 'disabled';
                    if ($result === 'missing') $ferr = "Link #$id no longer exists";
                    elseif ($result === 'deleted') $flash = "Deleted /$slug";
                    elseif ($result === 'unchanged') $flash = "/$slug was already $state";
                    else $flash = "/$slug $state";
                } catch (Throwable $e) {
                    log_db_error('slug change failed', $e);
                    $ferr = "Could not change link #$id. See application log.";
                }
            }
        }
    }
    $_SESSION['slug_notice'] = [$flash, $ferr];
}
