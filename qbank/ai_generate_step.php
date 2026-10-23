<?php
/**
 * One step of a generation run, called again and again by the page
 * while the run lasts. JSON in, JSON out. Each call does at most one
 * generator call or about twelve seconds of reviews, so it stays well
 * inside a shared host's time limit.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
header('Content-Type: application/json');

function step_reply(array $body): never
{
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    step_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}
if (!AiGenerator::enabled()) {
    step_reply(['ok' => false, 'error' => 'The question generator is switched off.']);
}

$runId = (int)($_POST['run'] ?? 0);
@set_time_limit(120);

try {
    switch ((string)($_POST['action'] ?? 'step')) {
        case 'cancel':
            AiGenerator::cancel($runId);
            step_reply(AiGenerator::progress($runId));
        case 'progress':
            step_reply(AiGenerator::progress($runId));
        default:
            step_reply(AiGenerator::step($runId));
    }
} catch (Throwable $e) {
    error_log('AI generator step failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    step_reply(['ok' => false, 'error' => 'This step failed. Press Continue to try again.']);
}
