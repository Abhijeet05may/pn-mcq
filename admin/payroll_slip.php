<?php
/**
 * One salary slip to print (lib/Payroll.php, migration 077), for an admin
 * with the part money.payroll who may pay that staff member.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('payroll');

$slip = Payroll::slip((int)($_GET['id'] ?? 0));
if (!$slip || !Payroll::mayOpen($slip)) {
    http_response_code(404);
    exit('That slip is not there.');
}
$back = url('admin/payroll.php?run=' . (int)$slip['run_id']);
require __DIR__ . '/../includes/salary_slip_doc.php';
