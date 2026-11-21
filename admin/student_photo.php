<?php
/**
 * A student's photo for the admin (lib/StudentRecord.php, migration 068),
 * kept to the admin's branches like the student's page.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$id = (int)($_GET['id'] ?? 0);
$s = $id > 0 ? Student::find($id) : null;
if (!$s || !Branch::allows(isset($s['branch_id']) && $s['branch_id'] !== null ? (int)$s['branch_id'] : null)) {
    http_response_code(404);
    exit('No photo.');
}
StudentRecord::sendPhoto($id);
