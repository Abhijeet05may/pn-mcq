<?php
/**
 * Check a class test's written answers (includes/teacher_test_check.php):
 * the test's own teacher.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('class_tests');

$checkPage = 'teacher/test_check.php';
$filePage  = 'teacher/answer_file.php';
$testPage  = 'teacher/test.php';
$area      = AREA_TEACHER;
$navKey    = 'teacher-tests';
require __DIR__ . '/../includes/teacher_test_check.php';
