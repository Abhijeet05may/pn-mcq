<?php
/**
 * Moves the running paper from the Exam Center screen to Modern, for a
 * student who opened it on a phone. See ExamUi::switchToModern().
 */
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/quiz.php');
}
csrf_check();
Student::requireStudent();

$attempt = !empty($_SESSION['attempt_id']) ? Attempt::find((int)$_SESSION['attempt_id']) : null;
if ($attempt) {
    ExamUi::switchToModern($attempt);
}
redirect('student/quiz.php');
