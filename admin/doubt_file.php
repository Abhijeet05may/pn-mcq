<?php
/**
 * A file of a student's doubt for the admin (lib/Doubts.php, migration
 * 067): the student's (?w=ask) or the reply's (?w=reply), kept to the
 * admin's branches like the Doubts page.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('doubts');

$d = Doubts::filesReady() ? Db::one('SELECT d.* FROM doubts d WHERE d.id = ?' . Branch::andStudentIn('d.student_id'), [(int)($_GET['d'] ?? 0)]) : null;
$f = $d ? Doubts::file($d, (string)($_GET['w'] ?? 'ask'), (int)($_GET['i'] ?? 0)) : null;
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
Doubts::send($f, empty($_GET['dl']));
