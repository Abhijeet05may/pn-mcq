<?php
/**
 * A note's picture: the one uploaded (or made from the PDF's first page,
 * or by AI), else a cover drawn here in the subject's colour with the
 * subject and the note's title. Drawn, not stored, so a renamed note's cover follows.
 * Used on the staff list and the student pages.
 */

function note_thumb(array $note, string $class = 'nt-thumb'): string
{
    $colour = isset(Course::COLOURS[(string)($note['colour'] ?? '')]) ? (string)$note['colour'] : 'blue';
    if (!empty($note['thumb_path']) && ($src = image_url((string)$note['thumb_path']))) {
        return '<span class="' . e($class) . '"><img src="' . e($src) . '" alt="" loading="lazy"></span>';
    }
    return '<span class="' . e($class) . '"><span class="nt-cover" style="background: var(--s-x-' . e($colour) . '-soft); color: var(--s-x-' . e($colour) . ');">'
        . '<em>' . e((string)($note['subject_name'] ?? '')) . '</em>'
        . '<span>' . e(mb_substr((string)($note['title'] ?? ''), 0, 60)) . '</span>'
        . '<em>' . e(Notes::typeLabel((string)($note['file_ext'] ?? ''))) . '</em>'
        . '</span></span>';
}
