<?php
/**
 * A file of a doubt from one of the teacher's own students (lib/Doubts.php,
 * migration 067): the student's (?w=ask) or the reply's (?w=reply).
 * Teacher::seesDoubt() decides, as for the doubt itself.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('doubts');

$tid = (int)Auth::user()['id'];
$id = (int)($_GET['d'] ?? 0);
$d = Doubts::filesReady() && Teacher::seesDoubt($tid, $id) ? Db::one('SELECT * FROM doubts WHERE id = ?', [$id]) : null;
$f = $d ? Doubts::file($d, (string)($_GET['w'] ?? 'ask'), (int)($_GET['i'] ?? 0)) : null;
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
Doubts::send($f, empty($_GET['dl']));
