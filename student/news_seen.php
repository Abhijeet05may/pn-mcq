<?php
/**
 * "Got it" in the window of what is new at sign-in (lib/SignInNews.php): the
 * student's inbox counts as seen, as opening it does. POST with the token; a
 * fetch gets JSON, a plain form goes back to the dashboard.
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/home.php');
}
csrf_check();
SignInNews::seen('student', (int)Student::id());
if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['ok' => true]));
}
redirect(SignInNews::back((string)($_POST['back'] ?? ''), 'student/home.php'));
