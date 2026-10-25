<?php
/**
 * Draw a draft's question or solution figure again with the AI. JSON in,
 * JSON out: the cleaned SVG goes back to the page (AI studio card or the
 * draft editor), which shows it in the form; it is stored only when the
 * person saves or adds the draft.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'error' => 'POST required.']);
    exit;
}
csrf_check();
@set_time_limit(120);

$text = [];
foreach (['question', 'solution', 'passage', 'option1', 'option2', 'option3', 'option4'] as $k) {
    if (isset($_POST[$k]) && is_string($_POST[$k])) {
        $text[$k] = $_POST[$k];
    }
}
try {
    $svg = AiGenerator::drawFigure((int)($_POST['id'] ?? 0), (string)($_POST['which'] ?? 'question'), $text);
    echo json_encode(['ok' => true, 'svg' => $svg], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
