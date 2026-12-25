<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/public.php';

$request_path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
$path = trim($request_path, '/');
$qs = $_SERVER['QUERY_STRING'] ?? '';

// Root and *.{gif,png,jpg,webp} → pixel mode.
// Root is supported so <img src="https://links.example.com/?msg=..."> works without /i.gif suffix.
if ($path === '' || $path === 'index.php' || preg_match('~\.(gif|png|jpe?g|webp)$~i', $path)) {
    handle_pixel($path, $qs);
    exit;
}

if (($slug = request_slug($request_path)) !== null) {
    handle_click($slug, $qs);
    exit;
}

http_response_code(404);
