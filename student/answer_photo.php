<?php
/**
 * Add or remove a photo of the student's working for a written question of
 * their running class test (lib/TeacherTest.php, migration 053). Called by
 * the test engine (assets/js/quiz_engine.js), never by a screen directly.
 * Answers JSON: the question's photos now.
 */
require_once __DIR__ . '/../config/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['ok' => false, 'error' => 'Send the photo from the test screen.']));
}
if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    exit(json_encode(['ok' => false, 'error' => 'That photo is larger than this server takes.']));
}
if (!hash_equals(csrf_token(), (string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'Your session has ended. Reload the page.']));
}

// As save_answer.php: a fetch is answered in JSON, never redirected.
if (empty($_SESSION['student']) || !Student::refresh()) {
    exit(json_encode(['ok' => false, 'error' => 'Your session has ended. Reload the page.']));
}
$attemptId = (int)($_POST['attempt_id'] ?? 0);
$attempt = $attemptId === (int)($_SESSION['attempt_id'] ?? 0) ? Attempt::find($attemptId) : null;
if (!$attempt || (int)$attempt['student_id'] !== (int)Student::id()) {
    exit(json_encode(['ok' => false, 'error' => 'This paper is not open here.']));
}
$questionId = (int)($_POST['question_id'] ?? 0);

try {
    if (($_POST['action'] ?? 'add') === 'remove') {
        TeacherTest::removeFile($attempt, (int)($_POST['file_id'] ?? 0));
    } else {
        TeacherTest::addFile($attempt, $questionId, $_FILES['photo'] ?? null);
    }
} catch (InvalidArgumentException $e) {
    exit(json_encode(['ok' => false, 'error' => $e->getMessage()]));
} catch (Throwable $e) {
    error_log('answer photo for attempt ' . $attemptId . ': ' . $e->getMessage());
    exit(json_encode(['ok' => false, 'error' => 'The photo could not be kept. Try again.']));
}
echo json_encode(['ok' => true, 'files' => TeacherTest::filesForScreen($attemptId)[$questionId] ?? []]);
