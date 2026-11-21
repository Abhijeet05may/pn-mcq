<?php
/**
 * A term's report cards laid out to print, one or the whole batch.
 * The page itself is includes/report_card_staff_print.php (lib/ReportCard.php, migration 060).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('report_cards');

$listPage  = 'admin/report_cards.php';
$termPage  = 'admin/report_card.php';
$printPage = 'admin/report_card_print.php';
$area      = AREA_ADMIN;
$navKey    = 'report-cards';
require __DIR__ . '/../includes/report_card_staff_print.php';
