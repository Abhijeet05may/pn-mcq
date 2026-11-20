<?php
// Courses moved to admin/courses.php in 1.13.0 (the admin runs them now).
// Old bookmarks and links land there.
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);
$q = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: ' . url('admin/courses.php') . ($q !== '' ? '?' . $q : ''), true, 301);
exit;
