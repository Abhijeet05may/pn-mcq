<?php
// Subjects moved to admin/subjects.php in 1.13.0, with courses.
// Old bookmarks and links land there.
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);
$q = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: ' . url('admin/subjects.php') . ($q !== '' ? '?' . $q : ''), true, 301);
exit;
