<?php
/**
 * Saves how much of a lecture the student played through (lib/Lectures.php,
 * migration 081): the ten-second pieces since the last save, where the
 * player stands and the length it reported. Sent by
 * assets/js/lecture-progress.js every few seconds and when the page closes.
 * POST with the token; only a lecture the student may watch.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['ok' => false]));
}
csrf_check();
$sid = (int)Student::id();
$l = Lectures::find((int)($_POST['id'] ?? 0));
if (!$l || !Lectures::canWatch($l, $sid) || !Lectures::viewsReady()) {
    http_response_code(404);
    exit(json_encode(['ok' => false]));
}
$pieces = array_slice(array_filter(explode(',', (string)($_POST['pieces'] ?? '')), static fn($p) => ctype_digit(trim($p))), 0, Lectures::MAX_PIECES);
try {
    $r = Lectures::save($l, $sid, $pieces, (float)($_POST['position'] ?? 0), (float)($_POST['duration'] ?? 0));
    if ($r['done']) {
        Badges::check($sid, ['lectures']);
    }
    echo json_encode(['ok' => true] + $r);
} catch (Throwable $e) {
    error_text($e);
    http_response_code(500);
    echo json_encode(['ok' => false]);
}
