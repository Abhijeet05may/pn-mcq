<?php
/**
 * The two tabs of the student's DPP page (student/dpp.php): DPPs a teacher
 * set online (migration 097) and the study library's DPP files
 * (student/notes.php with $notesPage 'dpp'). Drawn only when both are there.
 */
function dpp_tabs(string $current, int $openCount): string
{
    $tabs = [
        'teacher' => ['From your teacher', url('student/dpp.php'), $openCount],
        'files' => ['Files', url('student/dpp.php?tab=files'), 0],
    ];
    $out = '<nav class="s-tabs" aria-label="DPP" style="margin-bottom: 14px;">';
    foreach ($tabs as $k => [$label, $href, $n]) {
        $out .= '<a href="' . e($href) . '"' . ($k === $current ? ' aria-current="page"' : '') . '>' . e($label)
            . ($n > 0 ? ' <span class="s-tab-n" title="' . $n . ' to do">' . $n . '</span>' : '') . '</a>';
    }
    return $out . '</nav>';
}
