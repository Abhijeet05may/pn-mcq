<?php
/**
 * One of a teacher user's papers laid out on A4 to print or save as PDF, or
 * its answer key (includes/print_paper_out.php, lib/PrintPaper.php). Their
 * institute's name and logo at the top, and a faint line naming them as the
 * paper's licensee at its foot.
 */
require_once __DIR__ . '/../config/config.php';

$tutor = Tutor::requireTutor();
$printAs = Tutor::who($tutor);
$listPage = 'tutor/papers.php';
require __DIR__ . '/../includes/print_paper_out.php';
