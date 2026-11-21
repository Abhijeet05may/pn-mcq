<?php
/**
 * A photo of the student's own written answer (lib/TeacherTest.php,
 * migration 053): only to the student whose paper it is.
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
$f = TeacherTest::file((int)($_GET['id'] ?? 0));
if (!$f || Student::id() === null || (int)$f['student_id'] !== (int)Student::id()) {
    http_response_code(404);
    exit('This photo is not yours to open.');
}
TeacherTest::sendFile($f);
