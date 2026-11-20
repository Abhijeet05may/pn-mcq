<?php
/**
 * A teacher opens their own upload (teacher/materials.php), whatever its
 * review status. Anyone else's file is refused; staff open files on
 * qbank/note_file.php, students on student/note_file.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('notes');

$note = Notes::find((int)($_GET['id'] ?? 0));
if (!$note || (int)($note['uploaded_by_id'] ?? 0) !== (int)Auth::user()['id']) {
    http_response_code(404);
    exit('No such file.');
}
$inline = empty($_GET['dl']) && in_array($note['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true);
Notes::send($note, $inline);
