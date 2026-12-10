<?php
/**
 * One DPP (lib/TeacherTest.php, kind 'dpp', migration 097): its paper while
 * it is a draft, sending it, and who has done it. Each student's result
 * shows when they hand it in, so nothing waits for publishing. The page is
 * includes/teacher_test_page.php, shared with a class test's.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('dpp');

$pageKind = 'dpp';
require __DIR__ . '/../includes/teacher_test_page.php';
