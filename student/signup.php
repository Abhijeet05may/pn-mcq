<?php
/**
 * A student makes their own account: name, email, a password, and the
 * code we email to prove the address. The account is made only after
 * the code (student/verify.php), with a roll number made up for it.
 *
 * Open only when the super admin allows sign-up (Student::signupOpen()).
 * Nothing here says whether an email already has an account; that is
 * settled after the code, where it is safe to.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/google_button.php';

if (!Student::signupOpen()) {
    redirect(Student::loginMode() === Student::LOGIN_OFF ? 'student/info.php' : 'student/login.php');
}
if (Student::id() !== null && Student::refresh()) {
    redirect('student/home.php');
}

$errors = [];
$in = ['name' => '', 'email' => '', 'phone' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $in = [
        'name'  => mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120),
        'email' => mb_substr(trim((string)($_POST['email'] ?? '')), 0, 160),
        'phone' => mb_substr(trim((string)($_POST['phone'] ?? '')), 0, 30),
    ];
    $password = (string)($_POST['password'] ?? '');
    if ($in['name'] === '') {
        $errors['name'] = 'Please enter your name.';
    }
    if (!filter_var($in['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter a valid email address.';
    }
    if ($in['phone'] !== '' && strlen(preg_replace('/\D+/', '', $in['phone'])) < 10) {
        $errors['phone'] = 'Enter a ten-digit mobile number, or leave it empty.';
    }
    if (mb_strlen($password) < 6) {
        $errors['password'] = 'Choose a password of at least six characters.';
    }
    if (Guest::isBlocked($in['phone'], $in['email'])) {
        $errors['form'] = Guest::BLOCKED_MESSAGE;
    }
    if (!$errors) {
        try {
            Otp::send('email', $in['email'], 'signup');
            $_SESSION['otp_flow'] = ['purpose' => 'signup', 'channel' => 'email', 'target' => mb_strtolower($in['email']),
                'data' => ['name' => $in['name'], 'phone' => $in['phone'], 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]];
            redirect('student/verify.php');
        } catch (RuntimeException $e) {
            $errors['form'] = error_text($e);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create an account - <?= e(brand_name()) ?></title>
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
            <h1 style="font-size: 24px; font-weight: 800; color: var(--s-primary); margin-bottom: 8px;"><?= e(get_setting('institute_name') ?? brand_name()) ?></h1>
            <h2 style="font-size: 18px; color: var(--s-ink); margin-bottom: 4px;">Create your account</h2>
            <p>Keep every test, result and your mistake notebook in one place</p>
        </div>

        <?php if (isset($errors['form'])): ?>
            <div class="notice notice-error" role="alert"><?= e($errors['form']) ?></div>
        <?php endif; ?>

        <?php if (Google::enabled()): ?>
            <?= google_button('btn btn-outline', 'Sign up with Google') ?>
            <div class="or-line">or with your email</div>
        <?php endif; ?>

        <form method="post" action="">
            <?= csrf_field() ?>
            <div class="form-group">
                <input type="text" name="name" id="name" class="form-control" required placeholder=" " maxlength="120"
                       autocomplete="name" value="<?= e($in['name']) ?>">
                <label for="name" class="form-label">Full name</label>
                <?php if (isset($errors['name'])): ?><div class="error"><?= e($errors['name']) ?></div><?php endif; ?>
            </div>
            <div class="form-group">
                <input type="email" name="email" id="email" class="form-control" required placeholder=" " maxlength="160"
                       autocomplete="email" value="<?= e($in['email']) ?>">
                <label for="email" class="form-label">Email</label>
                <?php if (isset($errors['email'])): ?><div class="error"><?= e($errors['email']) ?></div><?php endif; ?>
            </div>
            <div class="form-group">
                <input type="tel" name="phone" id="phone" class="form-control" placeholder=" " maxlength="20"
                       autocomplete="tel" inputmode="tel" value="<?= e($in['phone']) ?>">
                <label for="phone" class="form-label">Mobile number (optional)</label>
                <?php if (isset($errors['phone'])): ?><div class="error"><?= e($errors['phone']) ?></div><?php endif; ?>
            </div>
            <div class="form-group">
                <input type="password" name="password" id="password" class="form-control" required placeholder=" " minlength="6"
                       autocomplete="new-password">
                <label for="password" class="form-label">Choose a password</label>
                <?php if (isset($errors['password'])): ?><div class="error"><?= e($errors['password']) ?></div><?php endif; ?>
            </div>
            <button type="submit" class="btn">Send me a code</button>
        </form>

        <p class="alt-link">Already have an account? <a href="<?= e(url('student/login.php')) ?>">Sign in</a></p>
    </div>
</body>
</html>
