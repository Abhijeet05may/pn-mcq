<?php
/**
 * Every batch's offline tests (kept to the admin's branches), and adding one.
 * The page itself is includes/offline_tests_page.php (lib/OfflineTest.php, migration 058).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('offline_tests');

$listPage  = 'admin/offline_tests.php';
$sheetPage = 'admin/offline_test.php';
$area      = AREA_ADMIN;
$navKey    = 'offline-tests';
require __DIR__ . '/../includes/offline_tests_page.php';
