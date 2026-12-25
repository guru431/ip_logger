<?php
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); exit; }
require __DIR__ . '/../inc/bootstrap.php';

require __DIR__ . '/../inc/admin.php';
start_admin_session();
