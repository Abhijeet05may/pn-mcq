<?php
/**
 * Building one of a teacher's papers to print: bank questions of their subjects and their own pool.
 * The page itself is includes/print_paper_builder.php (lib/PrintPaper.php, migration 059).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('paper_builder');

$listPage    = 'teacher/print_papers.php';
$builderPage = 'teacher/print_paper.php';
$printPage   = 'teacher/print_paper_out.php';
$area        = AREA_TEACHER;
$navKey      = 'teacher-print-papers';
require __DIR__ . '/../includes/print_paper_builder.php';
