<?php
/**
 * A file of one of the student's own doubts (lib/Doubts.php, migration
 * 067): one they added (?w=ask) or one on the teacher's reply (?w=reply).
 * Nothing else.
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
Features::guard('doubts');
$sid = (int)Student::id();
$d = $sid && Doubts::filesReady() ? Db::one('SELECT * FROM doubts WHERE id = ? AND student_id = ?', [(int)($_GET['d'] ?? 0), $sid]) : null;
$f = $d ? Doubts::file($d, (string)($_GET['w'] ?? 'ask'), (int)($_GET['i'] ?? 0)) : null;
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
Doubts::send($f, empty($_GET['dl']));
