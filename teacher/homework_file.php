<?php
/**
 * A homework file for a teacher of its batch: the sheet (?h=) or a file a
 * student handed in (?s=&i=). Anything outside their batches is refused.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('homework');

$tid = (int)Auth::user()['id'];
$inline = empty($_GET['dl']);

if (isset($_GET['h'])) {
    $hw = Homework::forTeacher($tid, (int)$_GET['h']);
    if (!$hw || !$hw['file_path']) {
        http_response_code(404);
        exit('No such file.');
    }
    Homework::send((string)$hw['file_path'], (string)$hw['file_name'], (string)$hw['file_ext'], $inline);
}

$sub = Homework::submission((int)($_GET['s'] ?? 0));
$f = $sub['files'][(int)($_GET['i'] ?? 0)] ?? null;
if (!$sub || !$f || !Teacher::hasBatch($tid, (int)$sub['batch_id'])) {
    http_response_code(404);
    exit('No such file.');
}
Homework::send($f['path'], $f['name'], $f['ext'], $inline);
