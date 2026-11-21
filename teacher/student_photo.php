<?php
/**
 * The photo of a student in one of the teacher's batches (lib/StudentRecord.php,
 * migration 068). The photo is the only part of the record a teacher sees.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0 || !Teacher::seesStudent((int)Auth::user()['id'], $id)) {
    http_response_code(404);
    exit('No photo.');
}
StudentRecord::sendPhoto($id);
