<?php
/** A receipt for a fee payment of one of the parent's children (includes/fee_receipt.php). */
require_once __DIR__ . '/../config/config.php';

$parent = Guardian::requireParent();
$receipt = Fees::on() ? Fees::receipt((int)($_GET['id'] ?? 0)) : null;
if (!$receipt || !Guardian::child((int)$parent['id'], (int)$receipt['student_id'])) {
    http_response_code(404);
    exit('That receipt is not one you can open.');
}
require __DIR__ . '/../includes/fee_receipt.php';
