<?php
/**
 * Chapter pickers grouped by subject (1.97.0), from rows of Subject::chapters().
 */

/**
 * The <option>s of a chapter picker. With chapters of more than one subject
 * the chapters sit under their subject's name, so Physics and Chemistry
 * chapters are never mixed; with one subject the list looks as it always did.
 * Every option carries its course (data-category) and subject (data-subject)
 * for the pages that narrow the list in the browser.
 *
 * $selected: one chapter id or a list. $label: 'name-course' ("Optics — NEET")
 * or 'name'.
 */
function chapter_options(array $rows, int|array $selected = 0, string $label = 'name-course'): string
{
    $sel = array_map('intval', (array)$selected);
    $group = count(array_unique(array_map(static fn(array $r): int => (int)($r['subject_id'] ?? 0), $rows))) > 1;
    $out = '';
    $open = null;
    foreach ($rows as $r) {
        if ($group) {
            $g = (string)($r['subject_name'] ?? '') !== '' ? (string)$r['subject_name'] : 'Other';
            if ($g !== $open) {
                $out .= ($open !== null ? '</optgroup>' : '') . '<optgroup label="' . e($g) . '">';
                $open = $g;
            }
        }
        $course = (string)($r['category'] ?? '');
        $text = (string)$r['name'] . ($label === 'name-course' && $course !== '' ? ' — ' . $course : '');
        $out .= '<option value="' . (int)$r['id'] . '" data-category="' . e($course) . '" data-subject="' . (int)($r['subject_id'] ?? 0) . '"'
            . (in_array((int)$r['id'], $sel, true) ? ' selected' : '') . '>' . e($text) . '</option>';
    }
    return $out . ($open !== null ? '</optgroup>' : '');
}

/** The heading a chapter sits under in a list grouped by course: its course, with its subject in front once there is more than one subject. */
function chapter_group(array $r): string
{
    $course = (string)($r['category'] ?? '') !== '' ? (string)$r['category'] : 'Other';
    return Subject::many() && (string)($r['subject_name'] ?? '') !== '' ? $r['subject_name'] . ' · ' . $course : $course;
}
