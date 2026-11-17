<?php

/**
 * The super admin's own sign-in page.
 *
 * Only a super admin account gets in here, and a super admin account
 * gets in nowhere else: login.php turns it away. The page is open in
 * maintenance mode, because the super admin is the one who switches
 * maintenance off.
 */

declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';

if (Auth::isSuper()) {
    redirect(Auth::homeFor(ROLE_SUPER));
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Please fill in both fields.';
    } elseif (Auth::attempt($username, $password, Auth::SUPER_ROLES)) {
        $next = $_SESSION['_after_login'] ?? Auth::homeFor(ROLE_SUPER);
        unset($_SESSION['_after_login']);
        redirect($next);
    } elseif (Auth::wrongDoor() !== null) {
        // Right password, but an editor or admin account.
        $error = 'This page is for the super admin only. Use the staff sign-in.';
    } elseif (Auth::outcome() === 'account_locked') {
        $mins = Auth::accountLockMinutes();
        $error = 'This account is locked for ' . $mins . ' more minute' . ($mins === 1 ? '' : 's')
            . ' after ' . StaffLogin::LOCK_FAILS . ' wrong tries. To open it sooner, contact the super admin.';
    } else {
        $left = Auth::lockSecondsLeft($username);
        if ($left > 0) {
            $mins = ceil($left / 60);
            $error = "Too many failed attempts. Try again in $mins minute" . ($mins > 1 ? 's' : '') . ".";
        } else {
            $error = 'The details did not match.';
        }
    }
}

$themeVal = $_COOKIE[THEME_COOKIE] ?? 'system';
$door = 'super';
require __DIR__ . '/../includes/staff_login.php';
