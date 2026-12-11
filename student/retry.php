<?php
/**
 * "Retry the ones I got wrong" from the result page.
 *
 * Only the attempt in this session may be retried: the id is never
 * taken from the request, so nobody can deal themselves another
 * student's paper by changing a number.
 */
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/result.php');
}

csrf_check();

Student::requireStudent();
Features::guard('notebook');
if (empty($_SESSION['attempt_id'])) {
    redirect('student/info.php');
}

$sourceId = (int)$_SESSION['attempt_id'];
$source   = Attempt::find($sourceId);

if (!$source || $source['status'] === 'in_progress') {
    redirect('student/quiz.php');
}

// Which questions were wrong is itself a result. Where the institute
// hides results, a retry would give them away. A class test's questions
// are its teacher's (decision F25) and never become practice; a student's own
// DPP's are its own copies, never dealt again (2.8.0): they make another.
if (!Attempt::resultShown($source) || in_array($source['mode'], ['teacher', 'dpp'], true)) {
    redirect('student/result.php');
}

try {
    // Not every plan includes retrying, and a retry is a test (lib/Access.php).
    $block = Access::startBlock('practice', [], (string)$source['category'], 'retry');
    if ($block !== null) {
        throw new RuntimeException($block);
    }
    $_SESSION['attempt_id'] = Attempt::startRetry($_SESSION['student'], $sourceId);
    redirect('student/quiz.php');
} catch (RuntimeException $e) {
    exit(e(error_text($e)) . ' <a href="' . e(url('student/result.php')) . '">Back to the result</a>');
} catch (Throwable $e) {
    error_log('Could not start retry of attempt ' . $sourceId . ': ' . $e->getMessage());
    exit('The retry could not be started. Please try again in a moment. '
        . '<a href="' . e(url('student/result.php')) . '">Back to the result</a>');
}
