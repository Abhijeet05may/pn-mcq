<?php
/**
 * Reopen one of the signed-in student's own attempts from the
 * dashboard: resume it if it is running, show its result if not.
 *
 * The id comes from the request, so ownership is checked against the
 * account before it goes anywhere near the session.
 */
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/home.php');
}
csrf_check();
Student::requireStudent();

$studentId = Student::id();
$attempt   = $studentId !== null ? Attempt::find((int)($_POST['id'] ?? 0)) : null;

if (!$attempt || (int)$attempt['student_id'] !== $studentId) {
    flash('That test could not be opened.', 'error');
    redirect('student/home.php');
}

// An unfinished daily revision set carries on in its own page, one
// question at a time, never on the test screen.
if ($attempt['mode'] === 'daily' && Attempt::acceptsAnswers($attempt)) {
    redirect('student/daily.php');
}

$_SESSION['attempt_id'] = (int)$attempt['id'];
redirect(Attempt::acceptsAnswers($attempt) ? 'student/quiz.php' : 'student/result.php');
