<?php
/**
 * An editor's or admin's own salary slips (lib/Payroll.php, migration 077).
 * Their own data only, so open to every editor and admin
 * (StaffAccess::OPEN_PAGES).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('payroll');

$self = 'qbank/my_salary.php';
$area = AREA_QBANK;
$navKey = 'my-salary';
require __DIR__ . '/../includes/my_salary_page.php';
