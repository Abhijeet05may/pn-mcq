<?php
/**
 * Building one paper to print from the bank: its questions, sections and marks.
 * The page itself is includes/print_paper_builder.php (lib/PrintPaper.php, migration 059).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('paper_builder');

$listPage    = 'qbank/print_papers.php';
$builderPage = 'qbank/print_paper.php';
$printPage   = 'qbank/print_paper_out.php';
$area        = AREA_QBANK;
$navKey      = 'print-papers';
require __DIR__ . '/../includes/print_paper_builder.php';
