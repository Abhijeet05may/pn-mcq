<?php
/**
 * One of a teacher's papers laid out on A4 to print or save as PDF, or its answer key.
 * The page itself is includes/print_paper_out.php (lib/PrintPaper.php, migration 059).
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
require __DIR__ . '/../includes/print_paper_out.php';
