<?php
/** Bookmark a question, or tick it off as understood (and undo either). */
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/notebook.php');
}
csrf_check();
Student::requireStudent();
Features::guard('notebook');
$studentId = Student::id();
if ($studentId === null) {
    redirect('student/select.php');
}

$ok = Notebook::set(
    $studentId,
    (int)($_POST['question_id'] ?? 0),
    (string)($_POST['flag'] ?? ''),
    ($_POST['on'] ?? '0') === '1'
);
if (!$ok) {
    flash('That question could not be updated.', 'error');
}

// Only our own student pages are accepted as a place to go back to.
$back = (string)($_POST['back'] ?? '');
if (!preg_match('#^student/[a-z_]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$#', $back)) {
    $back = 'student/notebook.php';
}
$anchor = (int)($_POST['question_id'] ?? 0);
header('Location: ' . url($back) . ($anchor ? '#' . (str_contains($back, 'result.php') ? 'q-' : 'nq-') . $anchor : ''));
exit;
