<?php

/**
 * The test screen.
 *
 * What is deliberately not sent to the browser: correct_options,
 * numerical_answer, solution, solution_image. QuizScreen::sections()
 * builds the payload field by field for that reason — handing the query
 * rows straight to json_encode is how View Source became the answer key
 * in the old app. The markup is includes/quiz_screen.php, shared with
 * the staff demo test.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
if (empty($_SESSION['attempt_id'])) {
    redirect('student/info.php');
}

$attemptId = (int)$_SESSION['attempt_id'];
$attempt = Attempt::find($attemptId);

if (!$attempt) {
    redirect('student/info.php');
}

// Not isOver(): a reload in the seconds after time runs out must still
// reach this page, because answers saved on the phone but not yet sent
// are sent from here.
if (!Attempt::acceptsAnswers($attempt)) {
    redirect('student/result.php');
}

$questions   = Attempt::questions($attemptId, false);
$answers     = Attempt::answers($attemptId);
$passages    = Attempt::passages($questions);
$secondsLeft = Attempt::secondsLeft($attempt);

$sections = QuizScreen::sections($questions, $passages);
$quizData = [
    'attemptId'   => $attemptId,
    'secondsLeft' => $secondsLeft,
    'tabSwitches' => (int)($attempt['tab_switches'] ?? 0),
    'answers'     => $answers,
];
$candidateName = $_SESSION['student']['name'];
$submitAction = 'submit.php';

// The screen the paper was started on, fixed for its life.
if (ExamUi::ofAttempt($attempt) === ExamUi::EXAM_CENTER) {
    $screenTitle = $attempt['chapter_id']
        ? (Db::value('SELECT name FROM chapters WHERE id = ?', [(int)$attempt['chapter_id']]) ?: 'Practice') . ' practice'
        : (Db::value('SELECT name FROM exam_patterns WHERE id = ?', [(int)$attempt['pattern_id']]) ?: 'Mock test');
    $canSwitch = ExamUi::canSwitchToModern($attempt);
    $durationMin = max(1, (int)ceil((strtotime((string)$attempt['deadline_at']) - strtotime((string)$attempt['started_at'])) / 60));
    require __DIR__ . '/../includes/quiz_screen_ec.php';
    exit;
}
require __DIR__ . '/../includes/quiz_screen.php';
