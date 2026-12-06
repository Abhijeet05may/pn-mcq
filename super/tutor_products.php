<?php
// Teacher users moved to admin/tutor_products.php in 1.82.0 (the admin runs them now,
// under Control access). Old bookmarks and links land there.
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);
$q = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: ' . url('admin/tutor_products.php') . ($q !== '' ? '?' . $q : ''), true, 301);
exit;
