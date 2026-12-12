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
require_once __DIR__ . '/../includes/entry_shell.php';
require_once __DIR__ . '/../includes/google_button.php';

if (!Student::signupOpen()) {
    redirect(Student::loginMode() === Student::LOGIN_OFF ? 'student/info.php' : 'student/login.php');
}
if (Student::id() !== null && Student::refresh()) {
    redirect('student/home.php');
}

$errors = [];
$in = ['name' => '', 'email' => '', 'phone' => ''];
// A guest who goes on to make an account has typed these once already.
$guest = Student::id() === null ? ($_SESSION['student'] ?? null) : null;
if (is_array($guest)) {
    foreach ($in as $k => $_) {
        $in[$k] = (string)($guest[$k] ?? '');
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!Captcha::check('signup', (string)($_POST['captcha'] ?? ''), (string)($_POST['website'] ?? ''))) {
        $errors['captcha'] = Captcha::WRONG;
    }
    $in = [
        'name'  => (string)($_POST['name'] ?? ''),
        'email' => (string)($_POST['email'] ?? ''),
        'phone' => (string)($_POST['phone'] ?? ''),
    ];
    $in['name']  = (string)(Validate::collect($errors, 'name', fn() => Validate::name($in['name'])) ?? $in['name']);
    $in['email'] = (string)(Validate::collect($errors, 'email', fn() => Validate::email($in['email'])) ?? $in['email']);
    $in['phone'] = (string)(Validate::collect($errors, 'phone', fn() => Validate::phone($in['phone'])) ?? $in['phone']);
    $password = (string)Validate::collect($errors, 'password_confirm',
        fn() => Validate::password((string)($_POST['password'] ?? ''), (string)($_POST['password_confirm'] ?? '')));
    $given = Consent::fromPost($_POST, $errors);
    if (!$errors && Guest::isBlocked($in['phone'], $in['email'])) {
        $errors['form'] = Guest::BLOCKED_MESSAGE;
    }
    if (!$errors) {
        try {
            Otp::send('email', $in['email'], 'signup');
            $_SESSION['otp_flow'] = ['purpose' => 'signup', 'channel' => 'email', 'target' => mb_strtolower($in['email']),
                'data' => ['name' => $in['name'], 'phone' => $in['phone'], 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                           'consent' => $given]];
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
    <?= entry_head() ?>
</head>
<body class="s-themed">
    <?= entry_top() ?>
    <?= entry_open() ?>
    <div class="card">
        <?= entry_tabs('signup', 'student') ?>
        <div class="header-logo">
            <h1>Create your account</h1>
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
            <?= ff_name($in['name'], $errors['name'] ?? null) ?>
            <?= ff_email($in['email'], $errors['email'] ?? null) ?>
            <?= ff_phone($in['phone'], $errors['phone'] ?? null) ?>
            <?= ff_password('password', 'Choose a password', null) ?>
            <?= ff_password('password_confirm', 'Confirm password', $errors['password_confirm'] ?? null, true) ?>
            <?= consent_field($errors, $_POST, true) ?>
            <?= captcha_field('signup', $errors['captcha'] ?? null) ?>
            <button type="submit" class="btn">Send me a code</button>
        </form>

        <p class="alt-link">Already have an account? <a href="<?= e(url('student/login.php')) ?>">Sign in</a></p>
        <?php if (Guardian::on()): ?>
            <?php // A parent fills no form: the child gives their email (below, under 18, or on the Profile), or the institute adds them. ?>
            <p class="alt-link">A parent? There is no form for you: your account is made when your child gives your email, or by the institute. <a href="<?= e(url('parent/login.php')) ?>">Parent sign-in</a></p>
        <?php endif; ?>
    </div>
    <?= entry_close() ?>
    <?= entry_foot() ?>
</body>
</html>
