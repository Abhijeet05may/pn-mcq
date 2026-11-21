<?php
/**
 * One offline test: its marks, typed by a teacher or here, and publishing them.
 * The page itself is includes/offline_test_sheet.php (lib/OfflineTest.php, migration 058).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('offline_tests');

$listPage  = 'admin/offline_tests.php';
$sheetPage = 'admin/offline_test.php';
$area      = AREA_ADMIN;
$navKey    = 'offline-tests';
require __DIR__ . '/../includes/offline_test_sheet.php';
