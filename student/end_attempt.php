<?php
/**
 * "End this test" from the dashboard's running-test card: hand the
 * paper in as it stands, so a new one can be started.
 *
 * Only the signed-in student's own attempt, checked against the account
 * before anything is marked.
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
    flash('That test could not be found.', 'error');
    redirect('student/home.php');
}

if ($attempt['status'] === 'in_progress') {
    Attempt::submit((int)$attempt['id'], Attempt::timeIsUp($attempt));
}
$_SESSION['attempt_id'] = (int)$attempt['id'];
redirect('student/result.php');
