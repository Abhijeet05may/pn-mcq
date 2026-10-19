<?php
/**
 * Student sign-in by roll number.
 *
 * Accounts are made by staff under admin/students.php; there is no
 * sign-up here. With sign-in switched off this page sends everyone to
 * the guest form.
 */
require_once __DIR__ . '/../config/config.php';

$loginMode = Student::loginMode();
if ($loginMode === Student::LOGIN_OFF) {
    redirect('student/info.php');
}
if (Student::id() !== null && Student::refresh()) {
    redirect('student/home.php');
}

$instituteName = get_setting('institute_name') ?? 'Physics Navigator';
$error = null;
$roll  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $roll = (string)($_POST['roll_no'] ?? '');

    $wait = Student::lockSecondsLeft($roll);
    if ($wait > 0) {
        $error = 'Too many wrong tries. Please wait ' . (int)ceil($wait / 60) . ' minutes and try again, or ask your teacher to reset your password.';
    } elseif (Student::attempt($roll, (string)($_POST['password'] ?? ''))) {
        redirect('student/home.php');
    } else {
        // One message for both, so the page does not tell a stranger
        // which roll numbers exist.
        $error = 'That roll number and password do not match. Check both and try again.';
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
            <p>Use the roll number and password your institute gave you</p>
        </div>

        <?php if ($error !== null): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="">
            <?= csrf_field() ?>
            <div class="form-group">
                <input type="text" name="roll_no" id="roll_no" class="form-control" required placeholder=" "
                       autocomplete="username" autocapitalize="characters" value="<?= e($roll) ?>">
                <label for="roll_no" class="form-label">Roll number</label>
            </div>
            <div class="form-group">
                <input type="password" name="password" id="password" class="form-control" required placeholder=" "
                       autocomplete="current-password">
                <label for="password" class="form-label">Password</label>
            </div>
            <button type="submit" class="btn">Sign in</button>
        </form>

        <p class="alt-link">Forgot your password? Ask your teacher to set a new one.</p>
        <?php if ($loginMode === Student::LOGIN_OPTIONAL): ?>
            <p class="alt-link" style="margin-top: 8px;">No roll number? <a href="<?= e(url('student/info.php')) ?>">Continue as a guest</a></p>
        <?php endif; ?>
    </div>
</body>
</html>
