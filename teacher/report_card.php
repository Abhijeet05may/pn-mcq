<?php
/**
 * One report card term: each student's term, the remarks, and publishing.
 * The page itself is includes/report_card_term.php (lib/ReportCard.php, migration 060).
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
require __DIR__ . '/../includes/report_card_term.php';
