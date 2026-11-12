<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/google_button.php';
$instituteName = get_setting('institute_name') ?? 'Physics Navigator';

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

    $name  = mb_substr(trim($_POST['name'] ?? ''), 0, 120);
    $phone = mb_substr(trim($_POST['phone'] ?? ''), 0, 30);
    $email = mb_substr(trim($_POST['email'] ?? ''), 0, 160);

    if ($name === '') {
        $errors['name'] = 'Name is required.';
    }
    if ($verify && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter your email address. We send a code to it.';
    }
    if (Guest::isBlocked($phone, $email)) {
        $errors['form'] = Guest::BLOCKED_MESSAGE;
    }

    if (!$errors && $verify) {
        try {
            Otp::send('email', $email, 'guest');
            $_SESSION['otp_flow'] = ['purpose' => 'guest', 'channel' => 'email', 'target' => $email,
                                     'data' => ['name' => $name, 'phone' => $phone, 'email' => $email]];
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
    <link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
</head>
<body>
    <div class="card">
        <div class="header-logo">
            <?php if (brand_logo_url()): ?>
                <img src="<?= e(brand_logo_url()) ?>" alt="" style="max-height: 56px; max-width: 100%; margin-bottom: 8px;">
            <?php endif; ?>
            <h1 style="font-size: 24px; font-weight: 800; color: var(--s-primary); margin-bottom: 8px;"><?= e($instituteName) ?></h1>
            <?php if (trim((string)get_setting('brand_tagline')) !== ''): ?>
                <p style="margin: 0 0 12px;"><?= e(get_setting('brand_tagline')) ?></p>
            <?php endif; ?>
            <h2 style="font-size: 18px; color: var(--s-text-primary); margin-bottom: 4px;">Welcome</h2>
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
            <div class="form-group">
                <input type="text" name="name" id="name" class="form-control" required placeholder=" " value="<?= e($_POST['name'] ?? '') ?>">
                <label for="name" class="form-label">Full Name</label>
                <?php if (isset($errors['name'])): ?>
                    <div class="error"><?= e($errors['name']) ?></div>
                <?php endif; ?>
            </div>
            <div class="form-group">
                <input type="text" name="phone" id="phone" class="form-control" placeholder=" " value="<?= e($_POST['phone'] ?? '') ?>">
                <label for="phone" class="form-label">Phone Number (Optional)</label>
                <div style="margin: 6px 4px 0; font-size: 12px; color: var(--s-ink-dim);">Some tests can be taken only a set number of times and need your ten-digit number to count them.</div>
            </div>
            <div class="form-group">
                <input type="email" name="email" id="email" class="form-control" placeholder=" " <?= $verify ? 'required' : '' ?>
                       autocomplete="email" value="<?= e($_POST['email'] ?? '') ?>">
                <label for="email" class="form-label"><?= $verify ? 'Email' : 'Email (Optional)' ?></label>
                <?php if (isset($errors['email'])): ?>
                    <div class="error"><?= e($errors['email']) ?></div>
                <?php elseif ($verify): ?>
                    <div style="margin: 6px 4px 0; font-size: 12px; color: var(--s-ink-dim);">We email you a six-digit code to confirm it. No password needed.</div>
                <?php endif; ?>
            </div>
            <button type="submit" class="btn">Proceed</button>
        </form>
        <?php if ($loginMode === Student::LOGIN_OPTIONAL): ?>
            <p class="alt-link">Have an account? <a href="<?= e(url('student/login.php')) ?>">Sign in</a> to keep all your results in one place.</p>
            <?php if (Student::signupOpen()): ?>
                <p class="alt-link" style="margin-top: 8px;">New here? <a href="<?= e(url('student/signup.php')) ?>">Create an account</a></p>
            <?php endif; ?>
        <?php endif; ?>
        <?php
        $contact = array_filter([
            trim((string)get_setting('contact_phone')),
            trim((string)get_setting('contact_email')),
        ]);
        if ($contact): ?>
            <p style="margin: 20px 0 0; text-align: center; font-size: 13px; color: var(--s-ink-dim);">
                Need help? <?= e(implode(' · ', $contact)) ?>
            </p>
        <?php endif; ?>
    </div>
</body>
</html>
