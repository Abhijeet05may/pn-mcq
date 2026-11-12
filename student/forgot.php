<?php
/**
 * Forgot password: a code to the account's email, then a new password
 * (student/reset.php). A code goes to any address asked for, so the page
 * does not tell a stranger which emails have accounts. An account with
 * no email is reset by staff, as before.
 */
require_once __DIR__ . '/../config/config.php';

if (Student::loginMode() === Student::LOGIN_OFF) {
    redirect('student/info.php');
}
if (!Mailer::configured()) {
    redirect('student/login.php');
}

$error = null;
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = mb_substr(trim((string)($_POST['email'] ?? '')), 0, 160);
    try {
        Otp::send('email', $email, 'reset');
        $_SESSION['otp_flow'] = ['purpose' => 'reset', 'channel' => 'email', 'target' => mb_strtolower($email), 'data' => []];
        redirect('student/verify.php');
    } catch (RuntimeException $e) {
        $error = error_text($e);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot password - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
</head>
<body>
    <div class="card">
        <div class="header-logo">
            <h1 style="font-size: 24px; font-weight: 800; color: var(--s-primary); margin-bottom: 8px;"><?= e(get_setting('institute_name') ?? brand_name()) ?></h1>
            <h2 style="font-size: 18px; color: var(--s-ink); margin-bottom: 4px;">Forgot your password?</h2>
            <p>Enter the email on your account. We send you a code, then you choose a new password.</p>
        </div>
        <?php if ($error !== null): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" action="">
            <?= csrf_field() ?>
            <div class="form-group">
                <input type="email" name="email" id="email" class="form-control" required placeholder=" " maxlength="160"
                       autocomplete="email" value="<?= e($email) ?>">
                <label for="email" class="form-label">Email</label>
            </div>
            <button type="submit" class="btn">Send me a code</button>
        </form>
        <p class="alt-link">No email on your account? Ask your teacher to set a new password.</p>
        <p class="alt-link" style="margin-top: 8px;"><a href="<?= e(url('student/login.php')) ?>">Back to sign-in</a></p>
    </div>
</body>
</html>
