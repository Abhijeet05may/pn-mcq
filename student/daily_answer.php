<?php
/**
 * One answer of the daily revision set (lib/DailySet.php): locked, marked
 * on the server, and only then the key and solution of that question.
 * POST with the CSRF token; JSON back.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Send the answer from the revision page.']);
    exit;
}
csrf_check();

$sid = Student::id();
if ($sid === null || !DailySet::available()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'The daily revision set is not open on your account.']);
    exit;
}

try {
    $reveal = DailySet::answer(
        $sid,
        (int)($_POST['attempt'] ?? 0),
        (int)($_POST['q'] ?? 0),
        (string)($_POST['a'] ?? ''),
        max(0, min(3600, (int)($_POST['t'] ?? 0)))
    );
    echo json_encode(['ok' => true] + $reveal);
} catch (RuntimeException $e) {
    echo json_encode(['ok' => false, 'error' => error_text($e)]);
} catch (Throwable $e) {
    error_log('daily answer: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'The answer could not be checked. Try again.']);
}
