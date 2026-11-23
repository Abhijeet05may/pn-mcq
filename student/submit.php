<?php
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/info.php');
}

csrf_check();

Student::requireStudent();
if (empty($_SESSION['attempt_id'])) {
    redirect('student/info.php');
}

$attemptId = (int)$_SESSION['attempt_id'];

try {
    // The test screen puts every answer it holds into the form, so the
    // paper is complete even if the last few saves never got through.
    // saveAnswer() still applies the deadline and the change counter;
    // this is the same save, only carried by the form.
    $items = json_decode((string)($_POST['items'] ?? ''), true);
    if (is_array($items) && count($items) <= 500) {
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            Attempt::saveAnswer(
                $attemptId,
                (int)($it['q'] ?? 0),
                isset($it['a']) ? trim((string)$it['a']) : null,
                !empty($it['m']),
                !empty($it['v']),
                (int)($it['s'] ?? 0),
                (int)($it['t'] ?? 0),
                isset($it['c']) ? (string)$it['c'] : null
            );
        }
    }
    if (isset($_POST['tab_switches'])) {
        Attempt::recordTabSwitches($attemptId, (int)$_POST['tab_switches']);
    }
    if (isset($_POST['fullscreen_exits'])) {
        Attempt::recordFullscreenExits($attemptId, (int)$_POST['fullscreen_exits']);
    }

    $attempt = Attempt::find($attemptId);
    Attempt::submit($attemptId, $attempt ? Attempt::timeIsUp($attempt) : false);
    redirect('student/result.php');
} catch (Throwable $e) {
    // The answers are already saved one by one, so nothing is lost by
    // failing here — and the exception text is not for a student.
    error_log('Could not submit attempt ' . $attemptId . ': ' . $e->getMessage());
    exit('Your answers are saved, but the test could not be submitted just now. '
        . '<a href="' . e(url('student/quiz.php')) . '">Go back and try again</a>');
}
