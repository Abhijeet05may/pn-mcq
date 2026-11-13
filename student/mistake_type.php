<?php
/**
 * What went wrong with one answer (Notebook::setMistakeType()): careless,
 * the idea, a calculation slip, or time. POST with the CSRF token; JSON back.
 * An empty type clears it.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}
csrf_check();

$sid = Student::id();
$type = (string)($_POST['type'] ?? '');
$ok = $sid !== null && Notebook::setMistakeType($sid, (int)($_POST['attempt'] ?? 0), (int)($_POST['q'] ?? 0), $type === '' ? null : $type);
echo json_encode($ok
    ? ['ok' => true, 'type' => $type === '' ? null : $type, 'tip' => $type === '' ? null : Notebook::MISTAKE_TYPES[$type][1]]
    : ['ok' => false, 'error' => 'That could not be saved.']);
