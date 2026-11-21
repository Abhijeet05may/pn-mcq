<?php
/**
 * The signed-in student's own photo (lib/StudentRecord.php, migration 068).
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
$sid = (int)Student::id();
if ($sid <= 0) {
    http_response_code(404);
    exit('No photo.');
}
StudentRecord::sendPhoto($sid);
