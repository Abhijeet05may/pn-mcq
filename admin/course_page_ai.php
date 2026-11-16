<?php
/**
 * "Write a draft with AI" in the course page editor: returns a heading,
 * summary, text, facts and FAQ for the form, JSON. Saves nothing; the
 * admin reads it, checks every fact, enters the date they checked them
 * and presses Save.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('course_pages');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['ok' => false, 'error' => 'Use the button in the editor.']));
}
csrf_check();

try {
    if (!Ai::enabled()) {
        throw new RuntimeException('The AI helpers are switched off. A super admin can switch them on under AI helpers.');
    }
    $draft = Ai::coursePageDraft((int)Auth::user()['id'], (int)($_POST['course'] ?? 0), mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 2000));
    if (mb_strlen($draft['body']) < 200) {
        throw new RuntimeException('The AI did not write a usable draft. Try again, or add notes.');
    }
    echo json_encode(['ok' => true] + $draft);
} catch (RuntimeException $e) {
    echo json_encode(['ok' => false, 'error' => error_text($e)]);
}
