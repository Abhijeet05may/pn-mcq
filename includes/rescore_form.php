<?php

/**
 * The question being marked again, and the choice of how (lib/Rescore.php):
 * shared by the admin's admin/rescore.php and a teacher's
 * teacher/test_key.php. The page supplies the form tag, its hidden fields
 * and the papers to choose; this draws the question and the decision.
 */

declare(strict_types=1);

/** The question with its options and today's key. */
function rescore_question(array $q): string
{
    $h = '<div class="rs-question tt-math">' . rich((string)$q['question'], true);
    if (!empty($q['image'])) {
        $h .= '<img src="' . e(image_url((string)$q['image'])) . '" alt="Figure" class="q-preview-img">';
    }
    if ($q['question_type'] === 'numerical') {
        $h .= '<p><span class="tag tag-ok">Key now</span> ' . e(Rescore::words(Rescore::keyOf($q), 'numerical')) . '</p>';
    } else {
        $key = parse_options((string)$q['correct_options']);
        $h .= '<ul class="review-options">';
        for ($o = 1; $o <= MAX_OPTIONS; $o++) {
            $text = trim((string)($q["option$o"] ?? ''));
            $img = $q["option{$o}_image"] ?? null;
            if ($text === '' && !$img && !(!empty($q['options_in_figure']) && $o <= 4)) {
                continue;
            }
            $h .= '<li class="review-option' . (in_array($o, $key, true) ? ' is-correct' : '') . '"><span class="opt-letter">' . e(option_letter($o)) . '</span>'
                . '<span class="opt-body">' . rich($text, true) . ($img ? '<img src="' . e(image_url((string)$img)) . '" alt="" class="q-preview-img">' : '') . '</span>'
                . (in_array($o, $key, true) ? '<span class="opt-tags"><span class="tag tag-ok">Key now</span></span>' : '') . '</li>';
        }
        $h .= '</ul>';
    }
    return $h . '</div>';
}

/**
 * The decision: today's key (or a new one), either of two, or a bonus; and why.
 *
 * @param array{decision:string,key:string,either:int[],reason:string} $state
 */
function rescore_decision(array $q, array $state): string
{
    $type = (string)$q['question_type'];
    $d = $state['decision'];
    $keyNow = parse_options((string)$q['correct_options']);
    $chosen = parse_options($state['key']);
    $options = [];
    for ($o = 1; $o <= MAX_OPTIONS; $o++) {
        if (trim((string)($q["option$o"] ?? '')) !== '' || !empty($q["option{$o}_image"]) || (!empty($q['options_in_figure']) && $o <= 4)) {
            $options[] = $o;
        }
    }
    $h = '<fieldset class="rs-decision"><legend class="form-label">How to mark them</legend>';
    $h .= '<label class="check-inline"><input type="radio" name="decision" value="key"' . ($d === 'key' ? ' checked' : '') . '> With this key</label>';
    if ($type === 'numerical') {
        $h .= '<div class="rs-key"><label class="form-label" for="rs-num">The right answer</label><input type="text" inputmode="decimal" id="rs-num" name="key" class="form-control" value="'
            . e($state['key'] !== '' ? $state['key'] : rtrim(rtrim((string)$q['numerical_answer'], '0'), '.')) . '" style="max-width: 160px;">'
            . '<span class="hint">Tolerance stays ± ' . e(rtrim(rtrim((string)$q['numerical_tolerance'], '0'), '.') ?: '0') . '.</span></div>';
    } else {
        $h .= '<div class="rs-key" role="group" aria-label="The right option' . ($type === 'single' ? '' : 's') . '">';
        foreach ($options as $o) {
            $on = $chosen ? in_array($o, $chosen, true) : in_array($o, $keyNow, true);
            $h .= '<label class="check-inline"><input type="' . ($type === 'single' ? 'radio' : 'checkbox') . '" name="key[]" value="' . $o . '"' . ($on ? ' checked' : '') . '> (' . e(option_letter($o)) . ')</label> ';
        }
        $h .= '<span class="hint">Changing it here changes the question\'s key too' . (($q['source'] ?? '') === 'teacher' ? '' : ', for every later paper') . '.</span></div>';
    }
    if ($type === 'single') {
        $h .= '<label class="check-inline"><input type="radio" name="decision" value="either"' . ($d === 'either' ? ' checked' : '') . '> Either of two answers is right (these papers only)</label><div class="rs-key">';
        foreach ($options as $o) {
            $h .= '<label class="check-inline"><input type="checkbox" name="either[]" value="' . $o . '"' . (in_array($o, $state['either'], true) ? ' checked' : '') . '> (' . e(option_letter($o)) . ')</label> ';
        }
        $h .= '</div>';
    }
    $h .= '<label class="check-inline"><input type="radio" name="decision" value="bonus"' . ($d === 'bonus' ? ' checked' : '') . '> Bonus: full marks to everyone who sat it, answered or not (these papers only)</label>';
    $h .= '</fieldset>';
    $h .= '<div class="form-group"><label class="form-label" for="rs-reason">Why (students read it beside their marks)</label>'
        . '<input type="text" id="rs-reason" name="reason" class="form-control" maxlength="' . Rescore::REASON_MAX . '" required value="' . e($state['reason']) . '" placeholder="The key was (b); the working gives (c)."></div>';
    return $h;
}

/** What marking again would do, in a sentence. */
function rescore_plan_words(array $plan): string
{
    $n = count($plan['rows']);
    $net = rtrim(rtrim(number_format(abs($plan['net']), 2, '.', ''), '0'), '.');
    return $n . ' paper' . ($n === 1 ? '' : 's') . ': ' . $plan['changed'] . ' change (' . $plan['up'] . ' gain marks, ' . $plan['down'] . ' lose marks), '
        . $plan['same'] . ' stay as they are' . ($plan['changed'] ? '; in all ' . ($plan['net'] >= 0 ? '+' : '−') . $net . ' marks' : '') . '.';
}

/** The page's choice, read from the form. @return array{decision:string,key:string,either:int[],reason:string} */
function rescore_state_from_post(array $q): array
{
    $decision = isset(Rescore::DECISIONS[$_POST['decision'] ?? '']) ? (string)$_POST['decision'] : 'key';
    $key = $q['question_type'] === 'numerical'
        ? trim((string)($_POST['key'] ?? ''))
        : implode(',', array_map('intval', (array)($_POST['key'] ?? [])));
    return [
        'decision' => $decision,
        'key'      => $key,
        'either'   => array_values(array_unique(array_map('intval', (array)($_POST['either'] ?? [])))),
        'reason'   => mb_substr(trim((string)($_POST['reason'] ?? '')), 0, Rescore::REASON_MAX),
    ];
}

/** The new key to save, or null when the decision is not "with this key" or it is today's. */
function rescore_new_key(array $q, array $state): ?string
{
    if ($state['decision'] !== 'key' || $state['key'] === '') {
        return null;
    }
    if ($q['question_type'] === 'numerical') {
        return is_numeric($state['key']) && abs((float)$state['key'] - (float)$q['numerical_answer']) > 1e-9 ? $state['key'] : (is_numeric($state['key']) ? null : $state['key']);
    }
    $new = parse_options($state['key']);
    sort($new);
    return implode(',', $new) !== Rescore::keyOf($q) ? implode(',', $new) : null;
}
