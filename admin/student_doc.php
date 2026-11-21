<?php
/**
 * A student's document for the admin (lib/StudentDocs.php, migration 069),
 * kept to the admin's branches like the student's page.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$d = StudentDocs::find((int)($_GET['id'] ?? 0));
$s = $d ? Student::find((int)$d['student_id']) : null;
if (!$d || !$s || !Branch::allows(isset($s['branch_id']) && $s['branch_id'] !== null ? (int)$s['branch_id'] : null)) {
    http_response_code(404);
    exit('No such document.');
}
StudentRecord::viewed(Auth::user(), (int)$d['student_id'], 'admin/student_doc.php');
StudentDocs::send($d, empty($_GET['dl']));
