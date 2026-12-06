<?php
/**
 * A note's file, for staff: shown in the browser (?id=, a PDF or a
 * picture) or downloaded (&dl=1); &key=1 is a worksheet's answer key. Staff see every note, switched off or
 * not, whatever the student switch says.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('notes');

$note = Notes::find((int)($_GET['id'] ?? 0));
if (!$note) {
    http_response_code(404);
    exit('No such note.');
}
// &key=1: the worksheet's answer key, kept in the same row (migration 090).
if (!empty($_GET['key'])) {
    if (!Notes::hasKey($note)) {
        http_response_code(404);
        exit('This worksheet has no answer key.');
    }
    $note = Notes::keyFile($note);
}
$inline = empty($_GET['dl']) && in_array($note['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true);
Notes::send($note, $inline);
