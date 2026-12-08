<?php

/**
 * A file box that takes a file dragged onto it, or chosen (1.100.0; script
 * assets/js/dropzone.js, styles .drop in admin.css).
 *
 * The file still goes into the box's own <input type="file">, so the form
 * posts exactly as before and the server checks the file as before. The box
 * only draws what was chosen, and checks its kind and size first so a wrong
 * or too large file is named before it is sent. Without script it is the
 * plain file input, which takes a dropped file by itself.
 *
 * Boxes of one group (data-drop-group) share a drop of several files: Word's
 * paper and key are sorted by name, the box with data-drop-match taking the
 * file whose name it matches.
 */

declare(strict_types=1);

/**
 * The largest file this server takes and the largest whole form, in bytes;
 * 0 when PHP does not say.
 *
 * @return array{file:int, post:int}
 */
function upload_limits(): array
{
    $bytes = static function (string $v): int {
        $v = trim($v);
        if ($v === '') {
            return 0;
        }
        $n = (int)$v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    };
    $file = $bytes((string)ini_get('upload_max_filesize'));
    $post = $bytes((string)ini_get('post_max_size'));
    return ['file' => $file > 0 && $post > 0 ? min($file, $post) : max($file, $post), 'post' => $post];
}

/** "20 MB", "512 KB" */
function drop_size(int $bytes): string
{
    if ($bytes >= 1048576) {
        $mb = $bytes / 1048576;
        return (floor($mb) == $mb ? (string)(int)$mb : number_format($mb, 1)) . ' MB';
    }
    return max(1, (int)round($bytes / 1024)) . ' KB';
}

/**
 * One box.
 *
 * @param array{id:string, label:string, accept:string, kinds:string, name?:string, required?:bool,
 *              max?:int, group?:string, match?:string, hint?:string} $o
 *   accept: the extensions, as the input's accept (".docx", ".xlsx,.csv");
 *   kinds:  how they are named to a person ("Word (.docx)");
 *   max:    bytes, 0 for no check (a file the browser opens itself);
 *   group / match: see the file's note.
 */
function drop_field(array $o): string
{
    $id = (string)$o['id'];
    $max = (int)($o['max'] ?? 0);
    $line = (string)$o['kinds'] . ($max > 0 ? ', up to ' . drop_size($max) : '');
    $attrs = ' data-drop data-accept="' . e((string)$o['accept']) . '" data-max="' . $max . '"'
        . (!empty($o['group']) ? ' data-drop-group="' . e((string)$o['group']) . '"' : '')
        . (!empty($o['match']) ? ' data-drop-match="' . e((string)$o['match']) . '"' : '');
    $input = '<input type="file" id="' . e($id) . '" class="drop-input" accept="' . e((string)$o['accept']) . '"'
        . (!empty($o['name']) ? ' name="' . e((string)$o['name']) . '"' : '')
        . (!empty($o['required']) ? ' required' : '')
        . ' aria-describedby="' . e($id) . '-kinds">';
    $upload = '<svg class="drop-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 15V4M7.5 8.5 12 4l4.5 4.5"/><path d="M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>';
    $file = '<svg class="drop-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 14l2 2 4-4"/></svg>';

    return '<div class="drop"' . $attrs . '>'
        . '<label class="drop-label" for="' . e($id) . '">' . e((string)$o['label']) . '</label>'
        . '<div class="drop-zone">'
        . $input
        . '<div class="drop-empty">' . $upload
        // A phone has nothing to drag: the CSS keeps only "Choose a file" there.
        . '<p class="drop-say"><span class="drop-drag"><strong>Drag the file here</strong> or </span><span class="drop-pick">choose a file</span></p>'
        . '<p class="drop-kinds" id="' . e($id) . '-kinds">' . e($line) . '</p></div>'
        . '<div class="drop-chosen" hidden>' . $file
        . '<div class="drop-file"><strong class="drop-name"></strong><span class="drop-meta"></span></div>'
        . '<div class="drop-actions"><button type="button" class="btn btn-sm" data-drop-change>Change</button>'
        . '<button type="button" class="btn btn-sm drop-clear" data-drop-clear>Remove</button></div></div>'
        . '</div>'
        . '<p class="drop-note" role="status" hidden></p>'
        . (!empty($o['hint']) ? '<p class="hint drop-hint">' . e((string)$o['hint']) . '</p>' : '')
        . '</div>';
}
