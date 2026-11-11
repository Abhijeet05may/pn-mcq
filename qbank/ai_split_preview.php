<?php
/**
 * "Split options with AI" on the import preview, for a question whose
 * (a) to (d) could not be found, so its options are still in the
 * question text. The model divides the text; AiFixer::splitGuard()
 * refuses any split that is not the same text, character for character,
 * with only the labels taken out. Nothing is recorded or saved: the
 * browser shows the split, and writes it into the card's boxes only when
 * the person accepts it. JSON in, JSON out.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
header('Content-Type: application/json');

function split_reply(array $b): never
{
    echo json_encode($b, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    split_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}
if (!AiFixer::enabled()) {
    split_reply(['ok' => false, 'error' => 'The AI fixer is switched off.']);
}
if (AiFixer::usedToday() >= AiFixer::dailyLimit()) {
    split_reply(['ok' => false, 'error' => 'Today\'s limit of AI checks is reached.', 'stop' => true]);
}
$index = (int)($_POST['index'] ?? -1);
$q = $_SESSION['bulk_import']['questions'][$index] ?? null;
if (!is_array($q)) {
    split_reply(['ok' => false, 'error' => 'That question is not in the import.']);
}
// The text as it stands in the preview box, in case it was edited.
if (isset($_POST['question']) && is_string($_POST['question'])) {
    $q['question'] = $_POST['question'];
}
@set_time_limit(200); // two models of AiFixer::CALL_SECONDS each, and the rest

$r = AiFixer::splitOptions($q, 'aisplit');
split_reply($r['ok']
    ? ['ok' => true, 'index' => $index, 'stem' => $r['stem'], 'options' => $r['options']]
    : ['ok' => false, 'error' => $r['error']]);
