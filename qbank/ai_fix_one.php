<?php
/**
 * "Check with AI" from the question editor: run the fixer on the saved
 * question and record what it finds, to accept on the AI fixes page.
 * JSON in, JSON out.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
header('Content-Type: application/json');

function fix_reply(array $b): never
{
    echo json_encode($b, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    fix_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}
if (!AiFixer::enabled()) {
    fix_reply(['ok' => false, 'error' => 'The AI fixer is switched off.']);
}
if (AiFixer::usedToday() >= AiFixer::dailyLimit()) {
    fix_reply(['ok' => false, 'error' => 'Today\'s limit of AI checks is reached. It resets at midnight.']);
}
@set_time_limit(120);

$q = Question::find((int)($_POST['question_id'] ?? 0));
if (!$q) {
    fix_reply(['ok' => false, 'error' => 'Save the question first; the check reads the saved version.']);
}
try {
    $r = AiFixer::analyse($q, AiFixer::localIssues($q), 'aifix');
    if (!$r['ok']) {
        fix_reply(['ok' => false, 'error' => 'The AI did not answer: ' . $r['error']]);
    }
    $fixId = AiFixer::record($q, $r, null);
    $labels = [];
    foreach ($r['issues'] as $i) {
        $labels[] = (AiFixer::TYPE_LABELS[$i['type']] ?? $i['type']) . ' — ' . $i['field'] . ': ' . $i['detail'];
    }
    fix_reply([
        'ok'       => true,
        'review'   => url('qbank/ai_fixed.php?fix=' . $fixId),
        'issues'   => $labels,
        'fixes'    => count($r['fixed']),
        'proposal' => $r['proposal'] !== null,
        'agrees'   => $r['agrees'],
    ]);
} catch (Throwable $e) {
    error_log('AI fix (one question) failed: ' . $e->getMessage());
    fix_reply(['ok' => false, 'error' => 'The check could not be finished.']);
}
