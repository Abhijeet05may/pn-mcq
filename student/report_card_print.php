<?php
/**
 * The student's own report card for one published term, laid out to print
 * (includes/report_card_doc.php, lib/ReportCard.php, migration 060).
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
Features::guard('report_cards');
$sid = (int)Student::id();
$term = $sid > 0 ? ReportCard::termForStudent($sid, (int)($_GET['id'] ?? 0)) : null;
$card = $term ? ReportCard::card($term, $sid) : null;
if (!$card) {
    flash('That report card is not one you can open.', 'error');
    redirect('student/report_cards.php');
}
$cards = [$sid => $card];
$back = url('student/report_cards.php');
require __DIR__ . '/../includes/report_card_doc.php';
