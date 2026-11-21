<?php
/**
 * A photo of a student's written answer, for an admin who may manage its class test
 * (lib/TeacherTest.php, migration 053).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('class_tests');

$f = TeacherTest::file((int)($_GET['id'] ?? 0));
$t = $f ? TeacherTest::find((int)$f['teacher_test_id']) : null;
if (!$t || !TeacherTest::mayManage(Auth::user(), $t)) {
    http_response_code(404);
    exit('This photo is not one you can open.');
}
TeacherTest::sendFile($f);
