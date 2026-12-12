<?php
/**
 * What the two sign-in pages do with a POST, shared: the password, and,
 * with 2-step on, the code sent to the account's own email (lib/Auth.php,
 * lib/StaffLogin.php). The staff page (login.php) and the super admin's
 * (super/login.php) differ only in who they admit and their wording.
 *
 * Expects $door ('staff' or 'super') and $allowedRoles. Leaves $error,
 * $notice, $username and $step ('password' or 'code') for
 * includes/staff_login.php, or redirects once signed in.
 */

declare(strict_types=1);

$error = '';
$errorLink = null; // [label, url] printed after the error, for the other sign-in page
$notice = '';
$username = '';

/** Where a signed-in account goes now. */
$signedIn = static function () use ($door): never {
    $next = $_SESSION['_after_login'] ?? Auth::homeFor($door === 'super' ? ROLE_SUPER : Auth::role());
    unset($_SESSION['_after_login']);
    redirect($next);
};
$lockMessage = static function (int $mins): string {
    return 'This account is locked for ' . $mins . ' more minute' . ($mins === 1 ? '' : 's')
        . ' after ' . StaffLogin::LOCK_FAILS . ' wrong tries. To open it sooner, contact the super admin.';
};
$ipMessage = static function (string $username): string {
    $mins = (int)ceil(max(60, Auth::lockSecondsLeft($username)) / 60);
    return "Too many failed attempts. Try again in $mins minute" . ($mins > 1 ? 's' : '') . '.';
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $step = (string)($_POST['step'] ?? 'password');

    if ($step === 'code') {
        $action = (string)($_POST['action'] ?? 'verify');
        if ($action === 'cancel') {
            Auth::cancelPending();
            redirect($door === 'super' ? 'super/login.php' : 'login.php');
        }
        if ($action === 'resend') {
            try {
                Auth::resendCode($door);
                $notice = 'A new code is on its way. Only the newest code works.';
            } catch (RuntimeException $e) {
                $error = error_text($e);
            }
        } else {
            $p = Auth::pending($door);
            $who = $p ? (string)Db::value('SELECT username FROM admin_users WHERE id = ?', [(int)$p['id']]) : '';
            $r = Auth::verifyCode((string)($_POST['code'] ?? ''), $door);
            if ($r === 'ok') {
                $signedIn();
            }
            $error = match ($r) {
                'wrong'          => 'That code is not right. Check it and try again.',
                'code_locked'    => 'Too many wrong tries for that code. Sign in again for a new one.',
                'account_locked' => $lockMessage(StaffLogin::LOCK_MINUTES),
                'locked'         => $ipMessage($who),
                default          => 'That code has run out. Sign in again for a new one.',
            };
        }
    } else {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $recovery = $door === 'super' ? trim((string)($_POST['recovery'] ?? '')) : '';

        if ($username === '' || $password === '') {
            $error = 'Please fill in both fields.';
        } elseif (Auth::attempt($username, $password, $allowedRoles, $recovery)) {
            $signedIn();
        } elseif (Auth::outcome() === 'code') {
            // The code step below; the address is shown masked.
        } elseif (Auth::outcome() === 'code_error') {
            $error = Auth::codeError();
        } elseif (Auth::wrongDoor() !== null) {
            // The password was right; this account signs in at the other page.
            $error = $door === 'super'
                ? 'This page is for the super admin only. Use the staff sign-in.'
                : 'This is the super admin account. Sign in at the super admin page instead.';
            $errorLink = $door === 'super'
                ? ['Go to the staff sign-in', url('login.php')]
                : ['Go to the super admin sign-in', url('super/login.php')];
        } elseif (Auth::outcome() === 'account_locked') {
            $error = $lockMessage(Auth::accountLockMinutes());
        } elseif ($recovery !== '') {
            // A recovery code is judged past the lock, so the lock is not the answer.
            $error = 'The details or the recovery code did not match.';
        } elseif (Auth::lockSecondsLeft($username) > 0) {
            $error = $ipMessage($username);
        } else {
            $error = 'The details did not match.';
        }
    }
}

$pending = Auth::pending($door);
$step = $pending ? 'code' : 'password';
