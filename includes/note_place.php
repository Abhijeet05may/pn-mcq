<?php
/**
 * The pickers of a study file's upload form (lib/Notes.php, migration 090),
 * shared by the staff page (qbank/notes.php) and a teacher's
 * (teacher/materials.php):
 *
 *  - note_kind_select(): the kinds uploaded now; an old answer key being
 *    edited keeps its own.
 *  - note_place_select(): where the file goes, class > subject > chapter,
 *    as "h:<chapter>", with "Whole subject" ("s:<subject>") for a syllabus
 *    or reference. assets/js/note-form.js greys out "Whole subject" for
 *    other kinds; Notes::save() refuses it anyway.
 */

function note_kind_select(string $id, string $current): string
{
    $kinds = Notes::UPLOAD_KINDS;
    if (!in_array($current, $kinds, true) && isset(Notes::KINDS[$current])) {
        $kinds[] = $current;
    }
    $out = '<select id="' . e($id) . '" name="kind" class="form-control" data-note-kind>';
    foreach ($kinds as $k) {
        $out .= '<option value="' . e($k) . '"' . ($current === $k ? ' selected' : '') . '>' . e($k === 'worksheet' ? 'Worksheet (with its answer key)' : Notes::KINDS[$k]) . '</option>';
    }
    return $out . '</select>';
}

function note_place_select(array $tree, string $id, string $current): string
{
    $out = '<select id="' . e($id) . '" name="place" class="form-control" required data-note-place><option value="">Choose</option>';
    foreach ($tree as $s) {
        foreach ($s['subjects'] as $c) {
            $out .= '<optgroup label="' . e($s['name'] . ' › ' . $c['name']) . '">';
            $v = 's:' . (int)$c['id'];
            $out .= '<option value="' . $v . '" data-whole' . ($current === $v ? ' selected' : '') . '>' . e($c['name']) . ': whole subject (syllabus, reference)</option>';
            foreach ($c['chapters'] as $h) {
                $v = 'h:' . (int)$h['id'];
                $out .= '<option value="' . $v . '"' . ($current === $v ? ' selected' : '') . '>' . e($h['name']) . '</option>';
            }
            $out .= '</optgroup>';
        }
    }
    return $out . '</select>';
}
