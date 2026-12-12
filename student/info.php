<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/entry_shell.php';
require_once __DIR__ . '/../includes/google_button.php';

$loginMode = Student::loginMode();
if ($loginMode === Student::LOGIN_REQUIRED) {
    redirect('student/login.php');
}
// A signed-in student has nothing to type here.
if (Student::id() !== null && Student::refresh()) {
    redirect('student/home.php');
}

$verify = Student::guestMustVerify();
$errors = [];
// A message from the way back from Google, shown once.
if (isset($_SESSION['entry_error'])) {
    $errors['form'] = (string)$_SESSION['entry_error'];
    unset($_SESSION['entry_error']);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (!Captcha::check('guest', (string)($_POST['captcha'] ?? ''), (string)($_POST['website'] ?? ''))) {
        $errors['captcha'] = Captcha::WRONG;
    }
    $name  = (string)Validate::collect($errors, 'name', fn() => Validate::name((string)($_POST['name'] ?? '')));
    $phone = (string)Validate::collect($errors, 'phone', fn() => Validate::phone((string)($_POST['phone'] ?? '')));
    $email = (string)Validate::collect($errors, 'email', fn() => Validate::email((string)($_POST['email'] ?? ''), $verify));

    $given = Consent::fromPost($_POST, $errors);
    if (!isset($errors['form']) && Guest::isBlocked($phone, $email)) {
        $errors['form'] = Guest::BLOCKED_MESSAGE;
    }

    if (!$errors && $verify) {
        try {
            Otp::send('email', $email, 'guest');
            $_SESSION['otp_flow'] = ['purpose' => 'guest', 'channel' => 'email', 'target' => $email,
                                     'data' => ['name' => $name, 'phone' => $phone, 'email' => $email, 'consent' => $given]];
            unset($_SESSION['student'], $_SESSION['attempt_id']);
            redirect('student/verify.php');
        } catch (RuntimeException $e) {
            $errors['form'] = error_text($e);
        }
    } elseif (!$errors) {
        $_SESSION['student'] = [
            'name'  => $name,
            'phone' => $phone,
            'email' => $email,
            'consent_id' => Consent::record(['name' => $name, 'email' => $email, 'phone' => $phone], 'guest', $given),
        ];
        redirect('student/select.php');
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Info - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
    <?= entry_head() ?>
</head>
<body class="s-themed">
    <?= entry_top() ?>
    <?= entry_open() ?>
    <div class="card">
        <div class="header-logo">
            <?php if (trim((string)get_setting('brand_tagline')) !== ''): ?>
                <p style="margin: 0 0 12px;"><?= e(get_setting('brand_tagline')) ?></p>
            <?php endif; ?>
            <h1>Welcome</h1>
            <p>Please enter your details to proceed</p>
        </div>
        <?php if (Google::enabled()): ?>
            <?= google_button() ?>
            <div class="or-line">or type your details</div>
        <?php endif; ?>
        <form method="post" action="">
            <?= csrf_field() ?>
            <?php if (isset($errors['form'])): ?>
                <div class="error" role="alert" style="margin-bottom: 16px;"><?= e($errors['form']) ?></div>
            <?php endif; ?>
            <?= ff_name((string)($_POST['name'] ?? ''), $errors['name'] ?? null) ?>
            <?= ff_phone((string)($_POST['phone'] ?? ''), $errors['phone'] ?? null, false,
                'Some tests can be taken only a set number of times and need your ten-digit number to count them.') ?>
            <?= ff_email((string)($_POST['email'] ?? ''), $errors['email'] ?? null, $verify,
                $verify ? 'We email you a six-digit code to confirm it. No password needed.' : '') ?>
            <?= consent_field($errors, $_POST) ?>
            <?= captcha_field('guest', $errors['captcha'] ?? null) ?>
            <button type="submit" class="btn">Proceed</button>
        </form>
        <?php if ($loginMode === Student::LOGIN_OPTIONAL): ?>
            <p class="alt-link">Have an account? <a href="<?= e(url('student/login.php')) ?>">Sign in</a> to keep all your results in one place.</p>
            <?php if (Student::signupOpen()): ?>
                <p class="alt-link" style="margin-top: 8px;">New here? <a href="<?= e(url('student/signup.php')) ?>">Create an account</a></p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (StudentDemo::offered()): ?>
            <p class="alt-link" style="margin-top: 8px;">Just looking? <a href="<?= e(url('demo/index.php')) ?>">Try the app first</a>, with nothing to type.</p>
        <?php endif; ?>
    </div>
    <?= entry_close() ?>
    <?= entry_foot() ?>
</body>
</html>
