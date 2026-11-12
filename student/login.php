<?php
/**
 * Student sign-in: roll number or email with a password, or a code sent
 * to the email (?code=1). Accounts are made by staff under
 * admin/students.php, or by the student on student/signup.php when the
 * super admin allows it. With sign-in switched off this page sends
 * everyone to the guest form.
 *
 * Neither way says whether an account exists: a wrong password gets one
 * message for both, and a code is sent to any address asked for (the
 * code page settles it, once the address is proved).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/entry_shell.php';
require_once __DIR__ . '/../includes/google_button.php';

$loginMode = Student::loginMode();
if ($loginMode === Student::LOGIN_OFF) {
    redirect('student/info.php');
}
if (Student::id() !== null && Student::refresh()) {
    redirect('student/home.php');
}

$codeOn = Mailer::configured();
// From the homepage's choice: the same sign-in, worded for who is signing in.
$as = in_array($_GET['as'] ?? '', ['student', 'account'], true) ? (string)$_GET['as'] : '';
$byCode = $codeOn && (($_GET['code'] ?? '') === '1' || ($_POST['action'] ?? '') === 'code');
// A message from the way back from Google, shown once.
$error = $_SESSION['entry_error'] ?? null;
unset($_SESSION['entry_error']);
$roll  = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if ($byCode) {
        $email = mb_substr(trim((string)($_POST['email'] ?? '')), 0, 160);
        try {
            if (!Captcha::check('login_code', (string)($_POST['captcha'] ?? ''), (string)($_POST['website'] ?? ''))) {
                throw new RuntimeException(Captcha::WRONG);
            }
            $email = Validate::email($email);
            Otp::send('email', $email, 'login');
            $_SESSION['otp_flow'] = ['purpose' => 'login', 'channel' => 'email', 'target' => mb_strtolower($email), 'data' => []];
            redirect('student/verify.php');
        } catch (RuntimeException $e) {
            $error = error_text($e);
        }
    } else {
        $roll = (string)($_POST['roll_no'] ?? '');
        $wait = Student::lockSecondsLeft($roll);
        if (!Captcha::check('login', (string)($_POST['captcha'] ?? ''), (string)($_POST['website'] ?? ''))) {
            // Before the password is tried, so a wrong picture never counts as a wrong password.
            $error = Captcha::WRONG;
        } elseif ($wait > 0) {
            $error = 'Too many wrong tries. Please wait ' . (int)ceil($wait / 60) . ' minutes and try again'
                . ($codeOn ? ', or sign in with an email code.' : ', or ask your teacher to reset your password.');
        } elseif (Student::attempt($roll, (string)($_POST['password'] ?? ''))) {
            redirect('student/home.php');
        } else {
            // One message for both, so the page does not tell a stranger
            // which roll numbers exist.
            $error = 'That roll number or email and password do not match. Check both and try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign in - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
    <?= entry_head() ?>
</head>
<body class="s-themed">
    <?= entry_top() ?>
    <main class="entry-main">
    <div class="card">
        <div class="header-logo">
            <h1><?= e($as === 'account' ? 'Sign in to your account' : ($as === 'student' ? 'Sign in as a student' : 'Student sign-in')) ?></h1>
            <p><?= e($byCode ? 'We email you a six-digit code. No password needed.'
                : ($as === 'account' ? 'Use the email and password you signed up with'
                : ($as === 'student' ? 'Use the roll number and password from the institute' : 'Use your roll number or email, and your password'))) ?></p>
        </div>

        <?php if ($error !== null): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if (Google::enabled()): ?>
            <?= google_button() ?>
            <div class="or-line">or</div>
        <?php endif; ?>

        <?php if ($byCode): ?>
            <form method="post" action="<?= e(url('student/login.php?code=1')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="code">
                <?= ff_email($email, null) ?>
                <?= captcha_field('login_code') ?>
                <button type="submit" class="btn">Send me a code</button>
            </form>
            <p class="alt-link"><a href="<?= e(url('student/login.php')) ?>">Sign in with a password instead</a></p>
        <?php else: ?>
            <form method="post" action="<?= e(url('student/login.php' . ($as !== '' ? '?as=' . $as : ''))) ?>">
                <?= csrf_field() ?>
                <div class="form-group">
                    <input type="<?= $as === 'account' ? 'email' : 'text' ?>" name="roll_no" id="roll_no" class="form-control" required placeholder=" "
                           autocomplete="username" autocapitalize="none" spellcheck="false" value="<?= e($roll) ?>">
                    <label for="roll_no" class="form-label"><?= e($as === 'account' ? 'Email' : ($as === 'student' ? 'Roll number' : 'Roll number or email')) ?></label>
                </div>
                <div class="form-group">
                    <input type="password" name="password" id="password" class="form-control" required placeholder=" "
                           autocomplete="current-password">
                    <label for="password" class="form-label">Password</label>
                </div>
                <?= captcha_field('login') ?>
                <button type="submit" class="btn">Sign in</button>
            </form>

            <?php if ($codeOn): ?>
                <div class="or-line">or</div>
                <a class="btn btn-outline" href="<?= e(url('student/login.php?code=1')) ?>">Sign in with an email code</a>
                <p class="alt-link"><a href="<?= e(url('student/forgot.php')) ?>">Forgot your password?</a></p>
            <?php else: ?>
                <p class="alt-link">Forgot your password? Ask your teacher to set a new one.</p>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (Student::signupOpen()): ?>
            <p class="alt-link" style="margin-top: 8px;">New here? <a href="<?= e(url('student/signup.php')) ?>">Create an account</a></p>
        <?php endif; ?>
        <?php if ($loginMode === Student::LOGIN_OPTIONAL): ?>
            <p class="alt-link" style="margin-top: 8px;">Just want to try a test? <a href="<?= e(url('student/info.php')) ?>">Continue as a guest</a></p>
        <?php endif; ?>
    </div>
    </main>
    <?= entry_foot() ?>
</body>
</html>
