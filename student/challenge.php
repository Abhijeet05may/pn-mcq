<?php

/**
 * A student challenges one question's key on the paper they are looking at,
 * while the test's window is open (lib/KeyChallenge.php, decisions F58–F59).
 * Only their own closed paper, only while its result is shown to them.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/result.php');
}
csrf_check();

$attempt = empty($_SESSION['attempt_id']) ? null : Attempt::find((int)$_SESSION['attempt_id']);
if (!$attempt || !Attempt::isOver($attempt) || !Attempt::resultShown($attempt)) {
    redirect('student/select.php');
}
$qid = (int)($_POST['question_id'] ?? 0);
try {
    KeyChallenge::raise($attempt, $qid, (string)($_POST['reason'] ?? ''), (string)($_POST['note'] ?? ''));
    flash('Your challenge is sent. The answer will show beside this question.');
} catch (RuntimeException $e) {
    flash(error_text($e), 'error');
}
redirect('student/result.php#q-' . $qid);
