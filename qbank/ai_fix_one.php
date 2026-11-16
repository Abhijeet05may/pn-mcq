<?php
/**
 * The AI fixer on one question: "Check with AI" in the question editor and
 * "Fix with AI" in the Questions list's preview window. JSON in, JSON out.
 *
 *   action=check   (default) run the fixer on the saved question, with the
 *                  teacher's note if any, and record what it finds
 *   action=accept / accept_proposal / accept_key / reject   act on that fix at once
 *
 * A missing or wrong figure is drawn from the AI fixes page, on a press.
 *
 * The same guards as a run: the type, chapter and level are never written,
 * the key only when the person presses "Use the AI's answer", and every
 * change keeps a revision. The fix is also listed on
 * the AI fixes page, so nothing is lost if the window is closed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('ai_fixer');
header('Content-Type: application/json');

function fix_reply(array $b): never
{
    echo json_encode($b, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    fix_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}
$action = (string)($_POST['action'] ?? 'check');
$staffId = (int)(Auth::user()['id'] ?? 0);

if ($action !== 'check') {
    $fixId = (int)($_POST['fix_id'] ?? 0);
    try {
        if ($action === 'accept') {
            AiFixer::apply($fixId, $staffId, 'accepted');
        } elseif ($action === 'accept_proposal') {
            AiFixer::apply($fixId, $staffId, 'edited', AiFixer::proposalFields(Db::one('SELECT proposal FROM ai_fixes WHERE id = ?', [$fixId]) ?: []));
        } elseif ($action === 'accept_key') {
            AiFixer::applyKey($fixId, $staffId);
        } elseif ($action === 'reject') {
            AiFixer::reject($fixId, $staffId);
        } else {
            fix_reply(['ok' => false, 'error' => 'Unknown action.']);
        }
        fix_reply(['ok' => true]);
    } catch (RuntimeException $e) {
        fix_reply(['ok' => false, 'error' => error_text($e)]);
    }
}

if (!AiFixer::enabled()) {
    fix_reply(['ok' => false, 'error' => 'The AI fixer is switched off.']);
}
if (AiFixer::usedToday() >= AiFixer::dailyLimit()) {
    fix_reply(['ok' => false, 'error' => 'Today\'s limit of AI checks is reached. It resets at midnight.']);
}
@set_time_limit(200); // two models of AiFixer::CALL_SECONDS each, and the rest

$q = Question::find((int)($_POST['question_id'] ?? 0));
if (!$q) {
    fix_reply(['ok' => false, 'error' => 'Save the question first; the check reads the saved version.']);
}
$note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500);
try {
    $r = AiFixer::analyse($q, AiFixer::localIssues($q), 'aifix', $note);
    if (!$r['ok']) {
        fix_reply(['ok' => false, 'error' => 'The AI did not answer: ' . $r['error']]);
    }
    if ($note !== '') {
        // Kept with the fix, so whoever reviews it sees what was asked.
        array_unshift($r['issues'], ['field' => 'question', 'type' => 'staff', 'detail' => 'Teacher\'s note: ' . $note]);
    }
    $fixId = AiFixer::record($q, $r, null);

    $labels = [];
    foreach ($r['issues'] as $i) {
        $labels[] = (AiFixer::TYPE_LABELS[$i['type']] ?? $i['type']) . ' — ' . $i['field'] . ': ' . $i['detail'];
    }
    $fieldLabel = static fn(string $f): string => $f === 'question' ? 'Question' : ($f === 'solution' ? 'Solution' : 'Option ' . option_letter((int)substr($f, 6)));
    $changes = [];
    foreach ($r['fixed'] as $f => $after) {
        $changes[] = ['kind' => 'fix', 'label' => $fieldLabel($f), 'before' => rich((string)($q[$f] ?? ''), true), 'after' => rich($after, true)];
    }
    foreach (AiFixer::FIELDS as $f) {
        if (!empty($r['proposal'][$f])) {
            $changes[] = ['kind' => 'proposal', 'label' => $fieldLabel($f), 'before' => rich((string)($q[$f] ?? ''), true), 'after' => rich($r['proposal'][$f], true)];
        }
    }
    $key = $q['question_type'] === 'numerical'
        ? rtrim(rtrim((string)$q['numerical_answer'], '0'), '.')
        : implode(', ', array_map('option_letter', parse_options((string)$q['correct_options'])));
    $ai = $r['ai_answer'] === null ? null
        : ($q['question_type'] === 'numerical' ? $r['ai_answer'] : implode(', ', array_map('option_letter', parse_options($r['ai_answer']))));

    fix_reply([
        'ok'        => true,
        'fix_id'    => $fixId,
        'review'    => url('qbank/ai_fixed.php?fix=' . $fixId),
        'edit'      => url('qbank/ai_fix_edit.php?id=' . $fixId),
        'issues'    => $labels,
        'fixes'     => count($r['fixed']),
        'proposal'  => $r['proposal'] !== null,
        'reason'    => $r['proposal']['reason'] ?? '',
        'changes'   => $changes,
        'agrees'    => $r['agrees'],
        'key'       => $key,
        'ai_answer' => $ai,
        'confidence'=> $r['confidence'],
        'figure'    => $r['figure'] ? ($r['figure']['problem'] === 'missing' ? 'A figure is missing from the ' : 'The figure is wrong in the ') . $r['figure']['for'] . '.' : null,
        'notes'     => $r['guard_notes'],
    ]);
} catch (Throwable $e) {
    error_log('AI fix (one question) failed: ' . $e->getMessage());
    fix_reply(['ok' => false, 'error' => 'The check could not be finished.']);
}
