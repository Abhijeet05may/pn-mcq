<?php
/**
 * A teacher's own salary slips (lib/Payroll.php, migration 077). Their own
 * data only, so open to every teacher (StaffAccess::OPEN_PAGES).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('payroll');

$self = 'teacher/my_salary.php';
$area = AREA_TEACHER;
$navKey = 'teacher-salary';
require __DIR__ . '/../includes/my_salary_page.php';
