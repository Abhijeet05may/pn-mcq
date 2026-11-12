<?php
/**
 * A guest's result link (lib/ResultLink.php): r.php?t=<token>. The visitor
 * types the name and the email or mobile on the paper; a match opens the
 * result page. Also where a guest deletes their own details (POST
 * action=forget, from the result page).
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/entry_shell.php';

// A guest deleting their details, from their own result page.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'forget') {
    csrf_check();
    if (isset($_SESSION['student']) && Student::id() === null) {
        ResultLink::forgetGuest($_SESSION['student']);
        Student::logout();
        flash('Your details are deleted from every test you sat as a guest, and your result links no longer open. Your marks stay without a name.');
    }
    redirect('student/info.php');
}

$token = (string)($_REQUEST['t'] ?? '');
$link = ResultLink::find($token);
$error = null;
$locked = $link ? ResultLink::lockedMinutes($link) : 0;

if ($link && $_SERVER['REQUEST_METHOD'] === 'POST' && $locked === 0) {
    csrf_check();
    if (!Captcha::check('result', (string)($_POST['captcha'] ?? ''), (string)($_POST['website'] ?? ''))) {
        $error = Captcha::WRONG;
    } elseif (Student::id() !== null) {
        $error = 'You are signed in to an account. Sign out first to open a guest\'s result.';
    } else {
        $by = ResultLink::check($link, (string)($_POST['name'] ?? ''), (string)($_POST['contact'] ?? ''));
        if ($by !== null) {
            ResultLink::restore($link, $by);
            redirect('student/result.php');
        }
        $link = ResultLink::find($token);
        $locked = $link ? ResultLink::lockedMinutes($link) : 0;
        $error = $locked > 0
            ? 'Too many tries. This link is locked for ' . $locked . ' minutes.'
            : 'Those details do not match this test. Type the name, and the email or mobile number, exactly as on the test.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Your result - <?= e(brand_name()) ?></title>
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
            <h1>Open your result</h1>
            <p>Type the details you used on the test</p>
        </div>
        <?php if (!$link): ?>
            <div class="notice notice-error" role="alert">This link does not open a result. It may be incomplete, or its details were deleted. Copy the whole link from the email again.</div>
            <p class="alt-link"><a href="<?= e(url('')) ?>">Go to the homepage</a></p>
        <?php else: ?>
            <?php if ($error !== null): ?>
                <div class="notice notice-error" role="alert"><?= e($error) ?></div>
            <?php elseif ($locked > 0): ?>
                <div class="notice notice-error" role="alert">Too many tries. This link is locked for <?= (int)$locked ?> minutes.</div>
            <?php endif; ?>
            <form method="post" action="">
                <?= csrf_field() ?>
                <input type="hidden" name="t" value="<?= e($token) ?>">
                <?= ff_name((string)($_POST['name'] ?? ''), null, 'Your name, as on the test') ?>
                <?= ff_group('<input type="text" name="contact" id="contact" class="form-control" required placeholder=" " maxlength="160"'
                    . ' autocomplete="email" autocapitalize="none" spellcheck="false" value="' . e((string)($_POST['contact'] ?? '')) . '">',
                    'contact', 'Email or mobile number you used', null, '', 'mail') ?>
                <?= captcha_field('result') ?>
                <button type="submit" class="btn" <?= $locked > 0 ? 'disabled' : '' ?>>Open my result</button>
            </form>
            <p class="alt-link">Want every result in one place? <a href="<?= e(url(Student::signupOpen() ? 'student/signup.php' : 'student/login.php')) ?>"><?= Student::signupOpen() ? 'Create an account' : 'Sign in' ?></a></p>
        <?php endif; ?>
    </div>
    <?= entry_close() ?>
    <?= entry_foot() ?>
</body>
</html>
