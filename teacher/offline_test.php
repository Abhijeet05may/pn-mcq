<?php
/**
 * One offline test of a teacher's batch: typing its marks and publishing them.
 * The page itself is includes/offline_test_sheet.php (lib/OfflineTest.php, migration 058).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('offline_tests');

$listPage  = 'teacher/offline_tests.php';
$sheetPage = 'teacher/offline_test.php';
$area      = AREA_TEACHER;
$navKey    = 'teacher-offline';
require __DIR__ . '/../includes/offline_test_sheet.php';
