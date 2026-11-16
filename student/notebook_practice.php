<?php
/** A practice paper of up to 20 questions from the notebook. */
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
// The notebook shows answers, so it is closed where results are hidden.
if (get_setting('show_result_to_student') !== '1') {
    redirect('student/home.php');
}

// One test at a time, as everywhere else.
if (!empty($_SESSION['attempt_id'])) {
    $running = Attempt::find((int)$_SESSION['attempt_id']);
    if ($running && $running['status'] === 'in_progress' && Attempt::acceptsAnswers($running)) {
        flash('Finish or end the test you have running before starting another.', 'error');
        redirect('student/home.php');
    }
}

$view      = in_array($_POST['view'] ?? '', ['mistakes', 'saved'], true) ? $_POST['view'] : 'mistakes';
$chapterId = (int)($_POST['chapter'] ?? 0) ?: null;
$picked    = Notebook::practiceSet($studentId, $view, $chapterId, 20);

try {
    $category = $picked
        ? (string)(Db::value('SELECT category FROM questions WHERE id = ?', [$picked[0]['question_id']]) ?? '')
        : '';
    // Not every plan includes notebook practice, and it is a test (lib/Access.php).
    $block = Access::startBlock('practice', [], $category, 'notebook');
    if ($block !== null) {
        throw new RuntimeException($block);
    }
    $_SESSION['attempt_id'] = Attempt::startPractice($_SESSION['student'], $picked, $category, $chapterId);
    redirect('student/quiz.php');
} catch (RuntimeException $e) {
    flash(error_text($e), 'error');
    redirect('student/notebook.php');
}
