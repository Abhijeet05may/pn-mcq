<?php
/**
 * "What went wrong?" under a wrong or part-right answer: four chips that
 * record the student's own reason (Notebook::MISTAKE_TYPES) through
 * student/mistake_type.php. assets/js/mistake-type.js makes them work and
 * builds the same box for answers revealed later (the daily set).
 */
declare(strict_types=1);

function mistake_chips(int $attemptId, int $questionId, ?string $current): string
{
    $h = '<div class="mt-box no-print" data-attempt="' . $attemptId . '" data-q="' . $questionId . '" data-csrf="' . e(csrf_token()) . '">'
        . '<span class="mt-ask">What went wrong?</span><span class="mt-chips">';
    foreach (Notebook::MISTAKE_TYPES as $key => [$label]) {
        $h .= '<button type="button" data-mt="' . e($key) . '" aria-pressed="' . ($current === $key ? 'true' : 'false') . '">' . e($label) . '</button>';
    }
    $tip = $current !== null && isset(Notebook::MISTAKE_TYPES[$current]) ? Notebook::MISTAKE_TYPES[$current][1] : '';
    return $h . '</span><p class="mt-tip"' . ($tip === '' ? ' hidden' : '') . '>' . e($tip) . '</p></div>';
}

/** The labels and tips for the script, once per page. */
function mistake_chips_script(): string
{
    return '<script>window.MISTAKE_TYPES = ' . json_encode(Notebook::MISTAKE_TYPES, JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>'
        . '<script defer src="' . e(asset_url('assets/js/mistake-type.js')) . '"></script>';
}
