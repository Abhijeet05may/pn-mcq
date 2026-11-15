<?php
/**
 * "Next section" on a paper timed by section (SectionClock::next()): the
 * student ends the open section early and the next opens now. Only where
 * the pattern allows it; the screen saves the open answer first. JSON,
 * with the same session and token checks as save_answer.php.
 */
require_once __DIR__ . '/../config/config.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function next_reply(array $body): void
{
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    next_reply(['success' => false, 'error' => 'Method not allowed']);
}
if (!hash_equals(csrf_token(), $_POST['csrf_token'] ?? '')) {
    next_reply(['success' => false, 'error' => 'Invalid CSRF token', 'code' => 'session']);
}
if (empty($_SESSION['student']) || empty($_SESSION['attempt_id']) || !Student::refresh()) {
    next_reply(['success' => false, 'error' => 'Session expired', 'code' => 'session']);
}
$attemptId = (int)$_SESSION['attempt_id'];
if ($attemptId !== (int)($_POST['attempt_id'] ?? 0)) {
    next_reply(['success' => false, 'error' => 'Attempt mismatch', 'code' => 'session']);
}

try {
    $attempt = Attempt::find($attemptId);
    if (!$attempt || !Attempt::acceptsAnswers($attempt)) {
        next_reply(['success' => false, 'error' => 'The test has ended', 'code' => 'ended']);
    }
    // The section the screen means to leave: a second tap, or a section
    // the clock already closed, must not end the one after it.
    $from = (int)($_POST['section_id'] ?? 0);
    $now = SectionClock::reply($attemptId);
    if ($now === null || $now['id'] === null || $now['id'] !== $from) {
        next_reply(['success' => true, 'moved' => false, 'section' => $now, 'seconds_left' => Attempt::secondsLeft($attempt)]);
    }
    $st = SectionClock::next($attemptId);
    if ($st === null) {
        next_reply(['success' => false, 'error' => 'This section runs its full time.', 'code' => 'refused']);
    }
    next_reply([
        'success'      => true,
        'moved'        => true,
        'section'      => SectionClock::reply($attemptId),
        'seconds_left' => Attempt::secondsLeft(Attempt::find($attemptId) ?? $attempt),
    ]);
} catch (Throwable $e) {
    error_log('Could not move to the next section for attempt ' . $attemptId . ': ' . $e->getMessage());
    next_reply(['success' => false, 'error' => 'Server error']);
}
