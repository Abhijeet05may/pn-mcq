<?php
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/info.php');
}

csrf_check();

if (empty($_SESSION['student']) || empty($_SESSION['attempt_id'])) {
    redirect('student/info.php');
}

$attemptId = (int)$_SESSION['attempt_id'];

try {
    Attempt::submit($attemptId, false);
    redirect('student/result.php');
} catch (Throwable $e) {
    // The answers are already saved one by one, so nothing is lost by
    // failing here — and the exception text is not for a student.
    error_log('Could not submit attempt ' . $attemptId . ': ' . $e->getMessage());
    exit('Your answers are saved, but the test could not be submitted just now. '
        . '<a href="' . e(url('student/quiz.php')) . '">Go back and try again</a>');
}
