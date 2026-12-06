<?php
/**
 * One of a teacher user's papers laid out on A4 to print or save as PDF, or
 * its answer key (includes/print_paper_out.php, lib/PrintPaper.php). Their
 * institute's name and logo at the top, and a faint line naming them as the
 * paper's licensee at its foot.
 *
 * Printing is part of the plan (1.77.0): it opens only while their access
 * runs (or the super admin's days after it), and a print made on the free
 * trial carries the trial's mark on every page.
 */
require_once __DIR__ . '/../config/config.php';

$tutor = Tutor::requireTutor();
$why = Tutor::printBlock($tutor);
if ($why !== null) {
    flash($why, 'error');
    $id = (int)($_GET['id'] ?? 0);
    redirect($id > 0 ? 'tutor/paper.php?id=' . $id : 'tutor/papers.php');
}
$printTrialMark = Tutor::printsAsTrial($tutor) ? 'Free trial · ' . brand_name() : null;
// "Download PDF" (1.78.0): the print window opens by itself, the file is named after the paper, and a guide says how to save it.
$printDownload = !empty($_GET['download']);
$printGuide = true;
Tutor::notePrint((int)$tutor['id'], (int)($_GET['id'] ?? 0));
$printAs = Tutor::who($tutor);
$listPage = 'tutor/papers.php';
require __DIR__ . '/../includes/print_paper_out.php';
