<?php
/**
 * "AI check this batch" on the import preview: the fixer on one question
 * as it stands in the preview, nothing recorded. The browser shows the
 * suggestions on the card and writes them into its boxes only when the
 * person presses "Use these fixes"; the commit then saves them as any
 * other edit. JSON in, JSON out.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('ai_fixer');
header('Content-Type: application/json');

function prev_reply(array $b): never
{
    echo json_encode($b, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    prev_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}
if (!AiFixer::enabled()) {
    prev_reply(['ok' => false, 'error' => 'The AI fixer is switched off.']);
}
if (AiFixer::usedToday() >= AiFixer::dailyLimit()) {
    prev_reply(['ok' => false, 'error' => 'Today\'s limit of AI checks is reached.', 'stop' => true]);
}
$index = (int)($_POST['index'] ?? -1);
$q = $_SESSION['bulk_import']['questions'][$index] ?? null;
if (!is_array($q)) {
    prev_reply(['ok' => false, 'error' => 'That question is not in the import.']);
}
// The text as typed in the preview; pictures and everything else from the session.
foreach (array_merge(AiFixer::FIELDS, ['question_type', 'correct_options']) as $f) {
    if (isset($_POST[$f]) && is_string($_POST[$f])) {
        $q[$f] = $_POST[$f];
    }
}
$q['chapter_id'] = $_SESSION['bulk_import']['chapter_id'] ?? null;
@set_time_limit(200); // two models of AiFixer::CALL_SECONDS each, and the rest

$r = AiFixer::analyse($q, AiFixer::localIssues($q), 'aifix');
if (!$r['ok']) {
    prev_reply(['ok' => false, 'error' => 'The AI did not answer: ' . $r['error']]);
}
prev_reply([
    'ok'       => true,
    'index'    => $index,
    'issues'   => array_map(static fn($i) => (AiFixer::TYPE_LABELS[$i['type']] ?? $i['type']) . ' — ' . $i['field'] . ': ' . $i['detail'], $r['issues']),
    'fixed'    => $r['fixed'],
    'proposal' => $r['proposal'],
    'agrees'   => $r['agrees'],
]);
