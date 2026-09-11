<?php
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/info.php');
}

csrf_check();

if (empty($_SESSION['student']) || empty($_SESSION['attempt_id'])) {
    redirect('student/info.php');
}

$attemptId = (int)$_SESSION['attempt_id'];

try {
    Attempt::submit($attemptId, false);
    redirect('student/result.php');
} catch (Throwable $e) {
    die("Error submitting test: " . e($e->getMessage()));
}
