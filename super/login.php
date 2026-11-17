<?php

/**
 * The super admin's own sign-in page.
 *
 * Only a super admin account gets in here, and a super admin account
 * gets in nowhere else: login.php turns it away. The page is open in
 * maintenance mode, because the super admin is the one who switches
 * maintenance off. The email code step is on this page too, so it stays
 * open with it; a recovery code is taken here as well.
 */

declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';

if (Auth::isSuper()) {
    redirect(Auth::homeFor(ROLE_SUPER));
}

$door = 'super';
$allowedRoles = Auth::SUPER_ROLES;
require __DIR__ . '/../includes/staff_login_flow.php';

$themeVal = $_COOKIE[THEME_COOKIE] ?? 'system';
require __DIR__ . '/../includes/staff_login.php';
