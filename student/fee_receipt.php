<?php
/** A receipt for one of the student's own fee payments (includes/fee_receipt.php). */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
Features::guard('fees');
$receipt = Student::id() !== null ? Fees::receipt((int)($_GET['id'] ?? 0)) : null;
if (!$receipt || (int)$receipt['student_id'] !== (int)Student::id()) {
    http_response_code(404);
    exit('That receipt is not yours to open.');
}
require __DIR__ . '/../includes/fee_receipt.php';
