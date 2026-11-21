<?php
/**
 * Check a class test's written answers (includes/teacher_test_check.php):
 * an admin who may manage the test, when its teacher cannot.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('class_tests');

$checkPage = 'admin/teacher_test_check.php';
$filePage  = 'admin/answer_file.php';
$testPage  = 'admin/teacher_test.php';
$navKey    = 'class-tests';
require __DIR__ . '/../includes/teacher_test_check.php';
