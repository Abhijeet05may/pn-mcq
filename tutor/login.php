<?php
/**
 * A teacher user's sign-in and sign-up (lib/Tutor.php, migration 063): their
 * email, then a six-digit code sent to it (lib/Otp.php, purpose "tutor"). No
 * password. With an account they are in; without one, the code proves the
 * email and they go on to make the account (tutor/signup.php).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/entry_shell.php';
require_once __DIR__ . '/../includes/google_button.php';

if (!Tutor::on()) {
    http_response_code(404);
    exit('Not available.');
}
if (!empty($_SESSION['tutor']['id']) && ($t = Tutor::find((int)$_SESSION['tutor']['id'])) && $t['status'] === 'active') {
    redirect('tutor/index.php');
}

$error = null;
$email = '';
$pending = $_SESSION['tutor_code'] ?? null;
if ($pending && time() - (int)$pending['at'] > Otp::TTL) {
    unset($_SESSION['tutor_code']);
    $pending = null;
}
$mailOk = Mailer::configured();
// The same page is the Teacher tab of the sign-in page and, with ?new=1, of
// the sign-up page (signup.php): one code either way, so only the words change.
$new = ($_GET['new'] ?? '') === '1';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $step = (string)($_POST['step'] ?? 'email');
    try {
        if ($step === 'again') {
            unset($_SESSION['tutor_code']);
            redirect('tutor/login.php');
        }
        if ($step === 'code' && $pending) {
            $result = Otp::check('email', (string)$pending['email'], 'tutor', (string)($_POST['code'] ?? ''));
            if ($result !== 'ok') {
                throw new RuntimeException(Otp::message($result));
            }
            unset($_SESSION['tutor_code']);
            $t = Tutor::byEmail((string)$pending['email']);
            if ($t && $t['status'] !== 'active') {
                throw new RuntimeException('This teacher account is closed. Please contact the institute.');
            }
            if ($t) {
                Tutor::signIn((int)$t['id'], 'code');
                redirect('tutor/index.php');
            }
            // A proven email with no account yet: make one next, within the code's own time.
            $_SESSION['tutor_new'] = ['email' => (string)$pending['email'], 'at' => time()];
            redirect('tutor/signup.php');
        }
        if ($step === 'email') {
            $email = mb_substr(trim((string)($_POST['email'] ?? '')), 0, 160);
            if (!Captcha::check('tutor', (string)($_POST['captcha'] ?? ''), (string)($_POST['website'] ?? ''))) {
                throw new RuntimeException(Captcha::WRONG);
            }
            $email = mb_strtolower((string)Validate::email($email));
            Otp::send('email', $email, 'tutor');
            $_SESSION['tutor_code'] = ['email' => $email, 'at' => time()];
            redirect('tutor/login.php');
        }
    } catch (RuntimeException | InvalidArgumentException $e) {
        $error = error_text($e);
        $pending = $_SESSION['tutor_code'] ?? null;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $new ? 'Create a teacher account' : 'Teacher sign-in' ?> - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
    <?= entry_head() ?>
</head>
<body class="s-themed">
    <?= entry_top() ?>
    <?= entry_open('teacher') ?>
    <div class="card">
        <?= entry_tabs($new ? 'signup' : 'signin', 'teacher') ?>
        <div class="header-logo">
            <h1><?= $new ? 'Create a teacher account' : 'For teachers' ?></h1>
            <?php if ($pending): ?>
                <p>A six-digit code is on its way to <b><?= e((string)$pending['email']) ?></b>. It works for ten minutes.</p>
            <?php elseif ($new): ?>
                <p>Make test papers from our question bank and print them with your own institute's name. Enter your email and we send you a code; with it you make your account. There is no password.</p>
            <?php else: ?>
                <p>Make test papers from our question bank and print them with your own institute's name. Enter your email and we send you a code; there is no password. New here? The same code makes your account.</p>
            <?php endif; ?>
        </div>
        <?php if (!$pending): ?>
            <?php // This tab is for teacher users; a teacher on the institute's own staff signs in at the staff sign-in (rule 5). Said first, where they look. ?>
            <div class="notice notice-info staff-door">
                <b>Teach at <?= e(brand_name()) ?>?</b> Your account is made by the institute. Sign in there, not here.
                <a class="btn btn-outline" href="<?= e(url('login.php')) ?>" rel="nofollow">Staff sign-in</a>
            </div>
        <?php endif; ?>
        <?php foreach (flash_take() as $f): ?>
            <div class="notice notice-<?= $f['type'] === 'error' ? 'error' : 'info' ?>" role="status"><?= e($f['text']) ?></div>
        <?php endforeach; ?>
        <?php if ($error !== null): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <?php if (!$mailOk): ?>
            <div class="notice notice-error" role="alert">Sign-in codes by email are not available right now. Please try again later.</div>
        <?php elseif ($pending): ?>
            <form method="post" action="">
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="code">
                <div class="form-group">
                    <input type="text" name="code" id="code" class="form-control" required placeholder=" "
                           inputmode="numeric" autocomplete="one-time-code" pattern="\s*\d{6}\s*" maxlength="10" autofocus
                           style="font-size: 22px; letter-spacing: 6px; text-align: center;">
                    <label for="code" class="form-label">Six-digit code</label>
                </div>
                <button type="submit" class="btn">Continue</button>
            </form>
            <form method="post" action="" style="margin-top: 10px;">
                <?= csrf_field() ?><input type="hidden" name="step" value="again">
                <button type="submit" class="alt-link" style="background: none; border: 0; cursor: pointer; padding: 0;">Use another email, or send a new code</button>
            </form>
        <?php else: ?>
            <?php if (Tutor::googleOffered()): ?>
                <?= google_button('btn btn-outline', 'Continue with Google', false, 'tutor/google.php') ?>
                <div class="or-line">or</div>
            <?php endif; ?>
            <form method="post" action="">
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="email">
                <?= ff_email($email, null) ?>
                <?= captcha_field('tutor') ?>
                <button type="submit" class="btn">Send me a code</button>
            </form>
            <p class="alt-link">A student? <a href="<?= e(url('student/login.php')) ?>">Sign in as a student</a>. The two accounts are separate, even with the same email.</p>
        <?php endif; ?>
    </div>
    <?= entry_close() ?>
    <?= entry_foot() ?>
</body>
</html>
