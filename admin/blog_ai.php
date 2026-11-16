<?php
/**
 * "Write a draft with AI" in the blog editor: returns a summary and an
 * article for the boxes, JSON. Saves nothing; the admin reads it, checks
 * every fact and presses Save.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('blog');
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
    $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, Blog::TITLE_MAX);
    if (mb_strlen($title) < 5) {
        throw new RuntimeException('Write the title first; the draft is written for it.');
    }
    $draft = Ai::blogDraft((int)Auth::user()['id'], $title, mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 2000),
        mb_substr(trim((string)($_POST['category'] ?? '')), 0, 60));
    if (mb_strlen($draft['body']) < 200) {
        throw new RuntimeException('The AI did not write a usable draft. Try again, or add notes.');
    }
    echo json_encode(['ok' => true] + $draft);
} catch (RuntimeException $e) {
    echo json_encode(['ok' => false, 'error' => error_text($e)]);
}
