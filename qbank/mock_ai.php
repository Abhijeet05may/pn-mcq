<?php
/**
 * The AI fixer on a mock test file waiting in the preview (lib/MockPaper.php,
 * 1.72.0). JSON in, JSON out; every change is made to the session's copy of
 * the file, never taken from the browser (rule 9).
 *
 *   action=check     ask the AI about question `i` and keep its answer
 *   action=fix       use its safe fixes          action=proposal  use its rewrite
 *   action=key       use its answer as the key   action=draw      draw a new figure
 *   action=figure    put the drawn figure in
 *
 * Each answer carries the card drawn again and how many questions still
 * have a problem, so the page can open Save.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/mock_question_card.php';

Auth::require(AREA_QBANK);
Features::guard('ai_fixer');
StaffAccess::guard('ai.checker');
header('Content-Type: application/json');

function mock_ai_reply(array $b): never
{
    echo json_encode($b, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    mock_ai_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}
if (empty($_SESSION['mock_import']['import'])) {
    mock_ai_reply(['ok' => false, 'error' => 'No mock test file is waiting. Read it again.', 'stop' => true]);
}

$i = (int)($_POST['i'] ?? -1);
$action = (string)($_POST['action'] ?? '');
// Two models of AiFixer::CALL_SECONDS each, or one figure drawn, and the rest.
@set_time_limit(200);
try {
    // Worked on a copy and put back whole, so a failed step leaves the file as it was.
    $import = $_SESSION['mock_import']['import'];
    match ($action) {
        'check' => MockPaper::aiCheck($import, $i),
        'draw' => MockPaper::aiDraw($import, $i),
        'fix', 'proposal', 'key', 'figure' => MockPaper::aiUse($import, $i, $action),
        default => throw new InvalidArgumentException('Unknown action.'),
    };
    $_SESSION['mock_import']['import'] = $import;
} catch (InvalidArgumentException | RuntimeException $e) {
    $limit = str_contains($e->getMessage(), 'limit of AI checks') || str_contains($e->getMessage(), 'switched off');
    mock_ai_reply(['ok' => false, 'error' => error_text($e), 'stop' => $limit]);
}

$q = $import['questions'][$i];
$subject = (string)(Db::value('SELECT name FROM subjects WHERE id = ?', [(int)$import['subject_id']]) ?: '');
ob_start();
mock_q_card($q, $i + 1, MockPaper::cardOptions($q, $i, $subject, true));
mock_ai_reply([
    'ok' => true,
    'html' => (string)ob_get_clean(),
    'problems' => count(array_filter($import['questions'], static fn($x) => !empty($x['problems']))),
]);
