<?php
/**
 * A teacher's offline tests: tests sat on paper in their batches, and adding one.
 * The page itself is includes/offline_tests_page.php (lib/OfflineTest.php, migration 058).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('offline_tests');

$listPage  = 'teacher/offline_tests.php';
$sheetPage = 'teacher/offline_test.php';
$area      = AREA_TEACHER;
$navKey    = 'teacher-offline';
require __DIR__ . '/../includes/offline_tests_page.php';
