<?php
/**
 * A child's report card for one published term, laid out to print, for
 * their parent (includes/report_card_doc.php, lib/ReportCard.php,
 * migration 060). Only a child of this parent, only what the child sees.
 */
require_once __DIR__ . '/../config/config.php';

$parent = Guardian::requireParent();
Features::guard('report_cards');
$child = Guardian::child((int)$parent['id'], (int)($_GET['child'] ?? 0));
$term = $child ? ReportCard::termForStudent((int)$child['id'], (int)($_GET['id'] ?? 0)) : null;
$card = $term ? ReportCard::card($term, (int)$child['id']) : null;
if (!$card) {
    flash('That report card is not one you can open.', 'error');
    redirect('parent/index.php');
}
$cards = [(int)$child['id'] => $card];
$back = url('parent/index.php?child=' . (int)$child['id']);
require __DIR__ . '/../includes/report_card_doc.php';
