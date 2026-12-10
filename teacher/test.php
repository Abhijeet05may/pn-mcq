<?php
/**
 * One class test (lib/TeacherTest.php, Phase 4): build its paper from the
 * teacher's pool and the bank while it is a draft, send it, then read its
 * results and publish them. Only its own teacher opens it here. The page
 * is includes/teacher_test_page.php, shared with a DPP's (teacher/dpp_paper.php).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('class_tests');

$pageKind = 'test';
require __DIR__ . '/../includes/teacher_test_page.php';
