<?php
/**
 * The tabs of the student's DPP page (student/dpp.php): DPPs a teacher set
 * online (migration 097), the student's own DPPs and making a new one with
 * the AI (2.8.0, lib/OwnDpp.php), and the study library's DPP files
 * (student/notes.php with $notesPage 'dpp'). Only the parts this student
 * has are drawn, and no bar for fewer than two.
 *
 * @param array<string,bool> $have tab => shown: teacher, mine, new, files
 */
function dpp_tabs(string $current, array $have, int $openCount = 0): string
{
    $tabs = [
        'teacher' => ['From your teacher', url('student/dpp.php?tab=teacher'), $openCount],
        'mine' => ['My DPPs', url('student/dpp.php?tab=mine'), 0],
        'new' => ['Make new', url('student/dpp.php?tab=new'), 0],
        'files' => ['Files', url('student/dpp.php?tab=files'), 0],
    ];
    $tabs = array_filter($tabs, static fn($k) => !empty($have[$k]), ARRAY_FILTER_USE_KEY);
    if (count($tabs) < 2) {
        return '';
    }
    $out = '<nav class="s-tabs" aria-label="DPP" style="margin-bottom: 14px;">';
    foreach ($tabs as $k => [$label, $href, $n]) {
        $out .= '<a href="' . e($href) . '"' . ($k === $current ? ' aria-current="page"' : '') . '>' . e($label)
            . ($n > 0 ? ' <span class="s-tab-n" title="' . $n . ' to do">' . $n . '</span>' : '') . '</a>';
    }
    return $out . '</nav>';
}
