<?php
/**
 * The report card terms of the batches, and adding one.
 * The page itself is includes/report_cards_page.php (lib/ReportCard.php, migration 060).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('report_cards');

$listPage  = 'teacher/report_cards.php';
$termPage  = 'teacher/report_card.php';
$printPage = 'teacher/report_card_print.php';
$area      = AREA_TEACHER;
$navKey    = 'teacher-report-cards';
require __DIR__ . '/../includes/report_cards_page.php';
