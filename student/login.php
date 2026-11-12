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
require_once __DIR__ . '/../includes/google_button.php';

$loginMode = Student::loginMode();
if ($loginMode === Student::LOGIN_OFF) {
    redirect('student/info.php');
}
if (Student::id() !== null && Student::refresh()) {
    redirect('student/home.php');
}

$instituteName = get_setting('institute_name') ?? 'Physics Navigator';
$codeOn = Mailer::configured();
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
            Otp::send('email', $email, 'login');
            $_SESSION['otp_flow'] = ['purpose' => 'login', 'channel' => 'email', 'target' => mb_strtolower($email), 'data' => []];
            redirect('student/verify.php');
        } catch (RuntimeException $e) {
            $error = error_text($e);
        }
    } else {
        $roll = (string)($_POST['roll_no'] ?? '');
        $wait = Student::lockSecondsLeft($roll);
        if ($wait > 0) {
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
</head>
<body>
    <div class="card">
        <div class="header-logo">
            <?php if (brand_logo_url()): ?>
                <img src="<?= e(brand_logo_url()) ?>" alt="" style="max-height: 56px; max-width: 100%; margin-bottom: 8px;">
            <?php endif; ?>
            <h1 style="font-size: 24px; font-weight: 800; color: var(--s-primary); margin-bottom: 8px;"><?= e($instituteName) ?></h1>
            <h2 style="font-size: 18px; color: var(--s-ink); margin-bottom: 4px;">Student sign-in</h2>
            <p><?= $byCode ? 'We email you a six-digit code. No password needed.' : 'Use your roll number or email, and your password' ?></p>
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
                <div class="form-group">
                    <input type="email" name="email" id="email" class="form-control" required placeholder=" " maxlength="160"
                           autocomplete="email" value="<?= e($email) ?>">
                    <label for="email" class="form-label">Email</label>
                </div>
                <button type="submit" class="btn">Send me a code</button>
            </form>
            <p class="alt-link"><a href="<?= e(url('student/login.php')) ?>">Sign in with a password instead</a></p>
        <?php else: ?>
            <form method="post" action="<?= e(url('student/login.php')) ?>">
                <?= csrf_field() ?>
                <div class="form-group">
                    <input type="text" name="roll_no" id="roll_no" class="form-control" required placeholder=" "
                           autocomplete="username" autocapitalize="none" value="<?= e($roll) ?>">
                    <label for="roll_no" class="form-label">Roll number or email</label>
                </div>
                <div class="form-group">
                    <input type="password" name="password" id="password" class="form-control" required placeholder=" "
                           autocomplete="current-password">
                    <label for="password" class="form-label">Password</label>
                </div>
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
</body>
</html>
