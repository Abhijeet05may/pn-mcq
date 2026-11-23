<?php

/**
 * One question's figures (lib/ItemStats.php) as staff read them: who sat
 * it, how many got it right, how long they took, how often each answer was
 * picked (the key's bar green, the rest neutral, every bar labelled), and
 * the two signals. Shared by the editor, the Questions list's preview, a
 * mock paper's questions and a class test. Counts only, never a name.
 */

declare(strict_types=1);

/**
 * @param array $q the question row (type, options, key, level)
 * @param array|null $s ItemStats::compute() or a stored row; null when nobody has sat it
 * @param string $scope 'bank' (first papers across the bank) or 'test' (this test's papers)
 */
function item_stats_box(array $q, ?array $s, string $scope = 'bank'): string
{
    $title = $scope === 'test' ? 'In this test' : 'What students did';
    if ($s === null || (int)$s['sitters'] === 0) {
        return '<div class="istat"><div class="istat-head"><strong>' . e($title) . '</strong> <span class="hint">Nobody has sat it yet'
            . ($scope === 'bank' ? ' in a closed paper' : '') . '.</span></div></div>';
    }
    $type = (string)$q['question_type'];
    $picks = is_array($s['picks']) ? $s['picks'] : (json_decode((string)$s['picks'], true) ?: []);
    $answered = max(1, (int)$s['answered']);
    $h = '<div class="istat"><div class="istat-head"><strong>' . e($title) . '</strong> <span>' . e(ItemStats::line($s)) . '</span>'
        . '<span class="hint"> · ' . (int)$s['answered'] . ' answered: ' . (int)$s['correct'] . ' right'
        . ((int)$s['partial'] ? ', ' . (int)$s['partial'] . ' part right' : '') . ', ' . (int)$s['wrong'] . ' wrong</span></div>';

    $bars = [];
    if ($type === 'numerical') {
        foreach ($picks as $value => $n) {
            $isKey = Scorer::mark($q, ['marks_correct' => 1, 'marks_wrong' => 0, 'marks_unattempted' => 0], (string)$value)['result'] === Scorer::CORRECT;
            $bars[] = [(string)$value, (int)$n, $isKey];
        }
    } elseif ($type !== 'subjective') {
        $key = parse_options((string)$q['correct_options']);
        for ($o = 1; $o <= MAX_OPTIONS; $o++) {
            if (trim((string)($q["option$o"] ?? '')) === '' && empty($q["option{$o}_image"]) && !isset($picks[(string)$o])
                && !($o <= 4 && !empty($q['options_in_figure']))) {
                continue;
            }
            $bars[] = ['(' . option_letter($o) . ')', (int)($picks[(string)$o] ?? 0), in_array($o, $key, true)];
        }
    }
    if ($bars) {
        $h .= '<ul class="istat-bars" aria-label="How often each answer was picked, of those who answered">';
        foreach ($bars as [$label, $n, $isKey]) {
            $pct = (int)round(100 * $n / $answered);
            $h .= '<li><span class="istat-label">' . e($label) . ($isKey ? ' <span class="tag tag-ok">Key</span>' : '') . '</span>'
                . '<span class="istat-track"><span class="istat-fill' . ($isKey ? ' is-key' : '') . '" style="width: ' . $pct . '%"></span></span>'
                . '<span class="istat-num">' . $n . ' · ' . $pct . '%</span></li>';
        }
        $h .= '</ul>';
        if ($type === 'numerical' && count($picks) >= 6) {
            $h .= '<p class="hint">The six numbers given most often.</p>';
        }
    }

    $notes = [];
    if (!empty($s['key_doubt'])) {
        $notes[] = '<div class="notice notice-warn">' . e(ItemStats::doubtWords($s + ['question_type' => $type])) . ' Check the key.</div>';
    }
    if ($s['discrimination'] !== null) {
        $d = (float)$s['discrimination'];
        $words = $d < 0 ? 'the weaker students did better on it than the strongest: check the key and the wording'
            : ($d < 0.1 ? 'it hardly tells the strongest students from the weakest'
            : ($d < 0.3 ? 'the strongest students did somewhat better than the weakest' : 'the strongest students did clearly better than the weakest'));
        $notes[] = '<p class="hint">Telling strong from weak: ' . ($d > 0 ? '+' : '') . e(number_format($d, 2)) . ', ' . e($words) . '.</p>';
    }
    if (!empty($s['level_hint']) && $s['level_hint'] !== ($q['difficulty'] ?? null)) {
        $notes[] = '<p class="hint">The results suggest <strong>' . e((string)$s['level_hint']) . '</strong>; it is set as ' . e((string)($q['difficulty'] ?? '—')) . '. Nothing changes by itself.</p>';
    }
    if ((int)$s['sitters'] < ItemStats::MIN_SITTERS) {
        $notes[] = '<p class="hint">With fewer than ' . ItemStats::MIN_SITTERS . ' who sat it, no level or doubt about the key is given.</p>';
    }
    return $h . implode('', $notes) . '</div>';
}
