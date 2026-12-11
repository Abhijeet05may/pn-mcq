<?php

/**
 * A student says a question in the paper they just sat is wrong.
 *
 * Only for a paper that is closed, and only for a question that was in
 * it: the result page is the one place a student can see the answer
 * key, so it is the one place they can tell that it is wrong.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/result.php');
}
csrf_check();

if (empty($_SESSION['student']) || empty($_SESSION['attempt_id'])) {
    redirect('student/info.php');
}

$attemptId  = (int)$_SESSION['attempt_id'];
$questionId = (int)($_POST['question_id'] ?? 0);
$attempt    = Attempt::find($attemptId);

if (!$attempt || !Attempt::isOver($attempt)) {
    redirect('student/quiz.php');
}

$inPaper = Db::value(
    // A class test's own question (source teacher) is its teacher's, not the bank's.
    "SELECT 1 FROM attempt_questions aq JOIN questions q ON q.id = aq.question_id
      WHERE aq.attempt_id = ? AND aq.question_id = ? AND (q.source IS NULL OR q.source NOT IN ('teacher', 'dpp'))",
    [$attemptId, $questionId]
);

if ($inPaper) {
    $reason = (string)($_POST['reason'] ?? 'other');
    if (!in_array($reason, ['answer', 'question', 'figure', 'options', 'other'], true)) {
        $reason = 'other';
    }
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 300);

    // INSERT IGNORE with the unique key on (attempt, question): pressing
    // the button twice, or going back and sending again, is one report.
    Db::run(
        'INSERT IGNORE INTO question_reports (question_id, attempt_id, reason, note)
         VALUES (?, ?, ?, ?)',
        [$questionId, $attemptId, $reason, $note !== '' ? $note : null]
    );
}

redirect('student/result.php#q-' . $questionId);
