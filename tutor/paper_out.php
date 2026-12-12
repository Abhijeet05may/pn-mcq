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
$id = (int)($_GET['id'] ?? 0);
if ($why !== null && Tutor::viewOnly($tutor)) {
    // The free plan (1.79.0): seen only inside the panel (tutor/paper_view.php frames this page
    // with view=1), the teacher's details across it, and any print or PDF is "NOT TO BE SOLD".
    if (empty($_GET['view'])) {
        redirect('tutor/paper_view.php?id=' . $id . (!empty($_GET['key']) ? '&key=1' : ''));
    }
    $printFreeView = ['name' => (string)$tutor['name'], 'email' => (string)$tutor['email'], 'phone' => (string)($tutor['phone'] ?? '')];
} elseif ($why !== null) {
    flash($why, 'error');
    redirect($id > 0 ? 'tutor/paper.php?id=' . $id : 'tutor/papers.php');
} else {
    $printTrialMark = Tutor::printsAsTrial($tutor) ? 'Free trial · ' . brand_name() : null;
    // "Download PDF" (1.78.0): the print window opens by itself, the file is named after the paper, and a guide says how to save it.
    $printDownload = !empty($_GET['download']);
    $printGuide = true;
    // Only a download is recorded: a look at the preview is not "Last downloaded".
    if ($printDownload) {
        Tutor::notePrint((int)$tutor['id'], $id);
    }
}
$printAs = Tutor::who($tutor);
$listPage = 'tutor/papers.php';
require __DIR__ . '/../includes/print_paper_out.php';
