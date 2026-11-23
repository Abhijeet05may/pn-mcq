<?php

/**
 * "Work them out now" under the Questions list: students' results for every
 * question, worked out again at once instead of waiting for the night
 * (lib/ItemStats.php). Not more often than ItemStats::PRESS_GAP_MIN, so a
 * busy afternoon cannot keep the database reading every paper.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('qbank/questions.php');
}
csrf_check();

// Back to the list as it was filtered: only the list's own filter names.
parse_str((string)($_POST['return'] ?? ''), $back);
$back = array_filter(array_intersect_key($back, array_flip(['q', 'chapter_id', 'topic', 'verified', 'category', 'type', 'difficulty',
    'visible', 'problem', 'source', 'import', 'results', 'sort', 'dir'])), static fn($v): bool => is_scalar($v) && (string)$v !== '');
$listUrl = (($_POST['list'] ?? '') === 'ai' ? 'qbank/ai_questions.php' : 'qbank/questions.php') . ($back ? '?' . http_build_query($back) : '');

if (!ItemStats::ready()) {
    flash('Students\' results need the database update (migration 078) first.', 'error');
    redirect($listUrl);
}
if (!ItemStats::mayRefresh()) {
    flash('They were worked out less than ' . ItemStats::PRESS_GAP_MIN . ' minutes ago.', 'warn');
    redirect($listUrl);
}
@set_time_limit(300);
try {
    $r = ItemStats::refresh();
    flash('Students\' results worked out for ' . number_format($r['questions']) . ' question' . ($r['questions'] === 1 ? '' : 's')
        . ($r['doubts'] ? '; ' . $r['doubts'] . ' with a key in doubt.' : '.'));
} catch (Exception $e) {
    flash(error_text($e), 'error');
}
redirect($listUrl);
