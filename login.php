<?php

declare(strict_types=1);
require_once __DIR__ . '/config/config.php';

if (Auth::check()) {
    redirect(Auth::homeFor(Auth::role()));
}

// The password, then (with 2-step on) the email code: includes/staff_login_flow.php.
$door = 'staff';
$allowedRoles = Auth::STAFF_ROLES;
require __DIR__ . '/includes/staff_login_flow.php';

$themeVal = $_COOKIE[THEME_COOKIE] ?? 'system';
require __DIR__ . '/includes/staff_login.php';
