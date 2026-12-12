<?php
/**
 * A photo or PDF of a class's notes (lib/ClassNotes.php, migration 099), for a
 * teacher of its batch or the one who took the class. ClassNotes::file() decides.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('timetable');
Features::guard('class_notes');

$f = ClassNotes::file(['kind' => 'teacher', 'id' => (int)Auth::user()['id']], (int)($_GET['n'] ?? 0), (int)($_GET['i'] ?? 0));
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
ClassNotes::send($f, empty($_GET['dl']));
