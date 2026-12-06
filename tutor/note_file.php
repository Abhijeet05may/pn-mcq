<?php
/**
 * A note's file for a teacher user whose product gives it (migration 083):
 * for the viewer on tutor/note.php, never a page of its own when the note
 * is read-only (opened as a page it goes to the viewer), and &dl=1 only
 * where Notes::canDownload() allows it. As student/note_file.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

$tutor = Tutor::requireTutor();
$sections = TutorShop::notesAccess((int)$tutor['id']);
$id = (int)($_GET['id'] ?? 0);
$note = $sections !== null ? Notes::find($id) : null;
if (!$note || !Notes::tutorMayRead($note, $sections)) {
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
    Notes::send($note, false);
}
if (!in_array($note['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true)) {
    redirect('tutor/note.php?id=' . $id . $keyQ);
}
$dest = strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));
if (!Notes::canDownload($note) && in_array($dest, ['document', 'iframe', 'frame', 'embed', 'object'], true)) {
    redirect('tutor/note.php?id=' . $id . $keyQ);
}
Notes::send($note, true);
