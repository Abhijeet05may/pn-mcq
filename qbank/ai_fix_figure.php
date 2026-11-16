<?php
/**
 * "Draw new figure" on an AI fix that says a figure is missing or wrong.
 * JSON in, JSON out. Each press is one model call, which is why figures
 * are drawn only when a person asks (owner's choice). The drawing is kept
 * with the fix; the question changes only on "Use new figure".
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('ai_fixer');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    echo json_encode(['ok' => false, 'error' => 'Please reload the page and try again.']);
    exit;
}
if (!AiFixer::enabled()) {
    echo json_encode(['ok' => false, 'error' => 'The AI fixer is switched off.']);
    exit;
}
@set_time_limit(300); // up to three drawings of the generator's time each

try {
    $path = AiFixer::drawFigure((int)($_POST['fix_id'] ?? 0));
    echo json_encode(['ok' => true, 'url' => image_url($path)], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    echo json_encode(['ok' => false, 'error' => error_text($e)], JSON_UNESCAPED_UNICODE);
}
