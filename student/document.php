<?php
/**
 * One of the signed-in student's own documents (lib/StudentDocs.php,
 * migration 069). Nothing else.
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
$sid = (int)Student::id();
$d = $sid ? StudentDocs::find((int)($_GET['id'] ?? 0)) : null;
if (!$d || (int)$d['student_id'] !== $sid) {
    http_response_code(404);
    exit('No such document.');
}
StudentDocs::send($d, empty($_GET['dl']));
