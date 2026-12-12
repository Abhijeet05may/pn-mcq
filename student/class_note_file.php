<?php
/**
 * A photo or PDF of a class's notes (lib/ClassNotes.php, migration 099), for a
 * student in its batch now. ClassNotes::file() decides. Parents have no page here.
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
Features::guard('timetable');
Features::guard('class_notes');
$sid = Student::id();
$f = $sid ? ClassNotes::file(['kind' => 'student', 'id' => (int)$sid], (int)($_GET['n'] ?? 0), (int)($_GET['i'] ?? 0)) : null;
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
ClassNotes::send($f, empty($_GET['dl']));
