<?php

declare(strict_types=1);
require_once __DIR__ . '/config/config.php';

if (Auth::check()) {
    redirect(Auth::homeFor(Auth::role()));
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Please fill in both fields.';
    } elseif (Auth::attempt($username, $password, Auth::STAFF_ROLES)) {
        $next = $_SESSION['_after_login'] ?? Auth::homeFor(Auth::role());
        unset($_SESSION['_after_login']);
        redirect($next);
    } elseif (Auth::wrongDoor() === ROLE_SUPER) {
        // The password was right; this account signs in elsewhere.
        $error = 'This is the super admin account. Sign in at the super admin page instead.';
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
$door = 'staff';
require __DIR__ . '/includes/staff_login.php';
