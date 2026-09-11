<?php
require_once __DIR__ . '/../config/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

if (!hash_equals(csrf_token(), $_POST['csrf_token'] ?? '')) {
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

if (empty($_SESSION['student']) || empty($_SESSION['attempt_id'])) {
    echo json_encode(['success' => false, 'error' => 'Session expired']);
    exit;
}

$sessAttemptId = (int)$_SESSION['attempt_id'];
$postAttemptId = (int)($_POST['attempt_id'] ?? 0);

if ($sessAttemptId !== $postAttemptId) {
    echo json_encode(['success' => false, 'error' => 'Attempt mismatch']);
    exit;
}

$questionId = (int)($_POST['question_id'] ?? 0);
$answer = isset($_POST['answer']) ? trim($_POST['answer']) : null;
$marked = ($_POST['marked'] ?? '0') === '1';
$visited = ($_POST['visited'] ?? '0') === '1';

try {
    $ok = Attempt::saveAnswer($sessAttemptId, $questionId, $answer, $marked, $visited);
    if ($ok) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Test has ended or invalid question']);
    }
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => 'Server error']);
}
