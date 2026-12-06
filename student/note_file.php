<?php
/**
 * A note's file, for a student who may read notes (Notes::canRead()).
 *
 * ?id=      the file for the viewer on student/note.php (a PDF read by
 *           PDF.js, a picture), never a page of its own when the note is
 *           read-only: opened in the address bar it goes to the viewer.
 * &dl=1     a download, only where Notes::canDownload() allows it.
 * &key=1    the worksheet's answer key instead (migration 090), by the same rules.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Student::requireStudent();

$id = (int)($_GET['id'] ?? 0);
$note = Notes::find($id);
if (!$note || !Notes::isOpen($note) || !Notes::canRead()) {
    http_response_code(404);
    exit('This note is not available.');
}

$keyQ = '';
if (!empty($_GET['key'])) {
    if (!Notes::hasKey($note)) {
        http_response_code(404);
        exit('This worksheet has no answer key.');
    }
    $note = Notes::keyFile($note) + ['id' => $id];
    $keyQ = '&key=1';
}

if (!empty($_GET['dl'])) {
    if (!Notes::canDownload($note)) {
        http_response_code(403);
        exit('This note can be read on the site, not downloaded.');
    }
    Notes::recordView($id, Student::id());
    Notes::send($note, false);
}

if (!in_array($note['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true)) {
    redirect('student/note.php?id=' . $id . $keyQ);
}
// A read-only file opened as a page (address bar, a new tab, a frame)
// would hand the browser's own Save button over; send it to the viewer.
$dest = strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));
if (!Notes::canDownload($note) && in_array($dest, ['document', 'iframe', 'frame', 'embed', 'object'], true)) {
    redirect('student/note.php?id=' . $id . $keyQ);
}
Notes::send($note, true);
