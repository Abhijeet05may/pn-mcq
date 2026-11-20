<?php
/**
 * A homework file for the student: the sheet of work set for one of their
 * batches (?h=), or a file they handed in themselves (?s=&i=). Nothing else.
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
Features::guard('homework');
$sid = (int)Student::id();
$inline = empty($_GET['dl']);

if (isset($_GET['h'])) {
    $hw = $sid ? Homework::forStudentOne($sid, (int)$_GET['h']) : null;
    $full = $hw ? Homework::find((int)$hw['id']) : null;
    if (!$full || !$full['file_path']) {
        http_response_code(404);
        exit('No such file.');
    }
    Homework::send((string)$full['file_path'], (string)$full['file_name'], (string)$full['file_ext'], $inline);
}

$sub = Homework::submission((int)($_GET['s'] ?? 0));
$f = $sub['files'][(int)($_GET['i'] ?? 0)] ?? null;
if (!$sub || !$f || $sid === 0 || (int)$sub['student_id'] !== $sid) {
    http_response_code(404);
    exit('No such file.');
}
Homework::send($f['path'], $f['name'], $f['ext'], $inline);
