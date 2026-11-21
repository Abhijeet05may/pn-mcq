<?php
/**
 * Printing a term's report cards for staff (lib/ReportCard.php), shared by
 * admin/report_card_print.php and teacher/report_card_print.php. The page
 * has signed the person in and set $listPage and $termPage. ?student=<id>
 * prints one card, else every card of the batch.
 */
$me = Auth::user();
$id = (int)($_GET['id'] ?? 0);
$term = ReportCard::forStaff($me, $id);
if (!$term) {
    flash('That term is not one you can open.', 'error');
    redirect($listPage);
}
$cards = ReportCard::cards($term);
$one = (int)($_GET['student'] ?? 0);
if ($one > 0) {
    $cards = isset($cards[$one]) ? [$one => $cards[$one]] : [];
}
if (!$cards) {
    flash('There is no card to print.', 'error');
    redirect($termPage . '?id=' . $id);
}
$back = url($termPage . '?id=' . $id);
require __DIR__ . '/report_card_doc.php';
