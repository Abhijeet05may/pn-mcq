<?php
/** A fee receipt for staff to print (includes/fee_receipt.php), kept to their branches. */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('fees');

$receipt = Fees::receipt((int)($_GET['id'] ?? 0));
if (!$receipt || !Branch::allowsStudent((int)$receipt['student_id'])) {
    http_response_code(404);
    exit('That receipt is not one you can open.');
}
require __DIR__ . '/../includes/fee_receipt.php';
