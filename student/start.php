<?php
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/info.php');
}

csrf_check();

if (!isset($_SESSION['student'])) {
    redirect('student/info.php');
}

$mode = $_POST['mode'] ?? 'practice';
$chapterId = !empty($_POST['chapter_id']) ? (int)$_POST['chapter_id'] : null;
$patternId = !empty($_POST['pattern_id']) ? (int)$_POST['pattern_id'] : null;
$category = trim($_POST['category'] ?? '');
$level = isset($_POST['level']) ? trim($_POST['level']) : null;

if ($mode === 'practice') {
    if (!in_array($level, ['easy', 'medium', 'hard', 'mixed'], true)) {
        die("Invalid difficulty level selected.");
    }
}

// If there's already an active attempt in the session, just resume it.
// "A refresh must resume the existing attempt, never create a second one."
if (!empty($_SESSION['attempt_id'])) {
    $existing = Attempt::find($_SESSION['attempt_id']);
    if ($existing && $existing['status'] === 'in_progress') {
        redirect('student/quiz.php');
    }
}

// Generate new attempt
try {
    if ($mode === 'practice') {
        $pattern = Pattern::resolvePracticePattern($category) ?? Pattern::byCode(Pattern::PRACTICE_CODE);
        if (!$pattern) {
            throw new RuntimeException("Practice pattern not found.");
        }
        $patternId = (int)$pattern['id'];
    } else {
        if (!$patternId) {
            throw new RuntimeException("Pattern ID missing.");
        }
    }

    $attemptId = Attempt::start(
        $_SESSION['student'],
        $mode,
        $patternId,
        $chapterId,
        $category,
        $level
    );

    $_SESSION['attempt_id'] = $attemptId;
    redirect('student/quiz.php');

} catch (Throwable $e) {
    die("Could not start test: " . e($e->getMessage()));
}
