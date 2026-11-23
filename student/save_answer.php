<?php
require_once __DIR__ . '/../config/config.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function save_reply(array $body): void
{
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    save_reply(['success' => false, 'error' => 'Method not allowed']);
}

if (!hash_equals(csrf_token(), $_POST['csrf_token'] ?? '')) {
    save_reply(['success' => false, 'error' => 'Invalid CSRF token', 'code' => 'session']);
}

if (empty($_SESSION['student']) || empty($_SESSION['attempt_id']) || !Student::refresh()) {
    save_reply(['success' => false, 'error' => 'Session expired', 'code' => 'session']);
}

$sessAttemptId = (int)$_SESSION['attempt_id'];
$postAttemptId = (int)($_POST['attempt_id'] ?? 0);

if ($sessAttemptId !== $postAttemptId) {
    save_reply(['success' => false, 'error' => 'Attempt mismatch', 'code' => 'session']);
}

// The test screen sends everything it has not yet had confirmed in one
// request: after a spell offline that can be a dozen answers, and one
// request each would be a dozen chances to fail again.
$items = json_decode((string)($_POST['items'] ?? ''), true);
if (!is_array($items) || count($items) > 500) {
    save_reply(['success' => false, 'error' => 'Nothing to save']);
}

try {
    $attempt = Attempt::find($sessAttemptId);
    if (!$attempt || !Attempt::acceptsAnswers($attempt)) {
        save_reply(['success' => false, 'error' => 'The test has ended', 'code' => 'ended']);
    }

    $saved = [];
    foreach ($items as $it) {
        if (!is_array($it)) {
            continue;
        }
        $qid = (int)($it['q'] ?? 0);
        $ok  = Attempt::saveAnswer(
            $sessAttemptId,
            $qid,
            isset($it['a']) ? trim((string)$it['a']) : null,
            !empty($it['m']),
            !empty($it['v']),
            (int)($it['s'] ?? 0),
            (int)($it['t'] ?? 0),
            isset($it['c']) ? (string)$it['c'] : null
        );
        // A question that is not in this paper is reported as saved:
        // retrying it would never succeed, and holding it would keep
        // the "not sent" banner up for good.
        $saved[] = $qid;
        if (!$ok) {
            $now = Attempt::find($sessAttemptId);
            if (!$now || !Attempt::acceptsAnswers($now)) {
                save_reply(['success' => false, 'error' => 'The test has ended', 'code' => 'ended']);
            }
        }
    }

    if (isset($_POST['tab_switches'])) {
        Attempt::recordTabSwitches($sessAttemptId, (int)$_POST['tab_switches']);
    }
    if (isset($_POST['fullscreen_exits'])) {
        Attempt::recordFullscreenExits($sessAttemptId, (int)$_POST['fullscreen_exits']);
    }

    save_reply([
        'success'      => true,
        'saved'        => $saved,
        'seconds_left' => Attempt::secondsLeft($attempt),
        // Timed by section: the open section and its time left (SectionClock).
        'section'      => SectionClock::reply($sessAttemptId),
    ]);
} catch (Throwable $e) {
    error_log('Could not save answers for attempt ' . $sessAttemptId . ': ' . $e->getMessage());
    save_reply(['success' => false, 'error' => 'Server error']);
}
