<?php
/**
 * A parent's sign-in (lib/Guardian.php, migration 054): their email, then a
 * six-digit code sent to it (lib/Otp.php, purpose "parent"). No password.
 * The page says the same whether or not the email has a parent account, so
 * it tells a stranger nothing; a code is sent only to a parent's address.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/entry_shell.php';

if (!Guardian::on()) {
    http_response_code(404);
    exit('Not available.');
}
if (!empty($_SESSION['parent']['id']) && Guardian::find((int)$_SESSION['parent']['id'])) {
    redirect('parent/index.php');
}

$error = null;
$email = '';
$pending = $_SESSION['parent_code'] ?? null;
if ($pending && time() - (int)$pending['at'] > Otp::TTL) {
    unset($_SESSION['parent_code']);
    $pending = null;
}
$mailOk = Mailer::configured();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $step = (string)($_POST['step'] ?? 'email');
    try {
        if ($step === 'again') {
            unset($_SESSION['parent_code']);
            redirect('parent/login.php');
        }
        if ($step === 'code' && $pending) {
            $result = Otp::check('email', (string)$pending['email'], 'parent', (string)($_POST['code'] ?? ''));
            if ($result !== 'ok') {
                throw new RuntimeException(Otp::message($result));
            }
            $p = Guardian::byEmail((string)$pending['email']);
            unset($_SESSION['parent_code']);
            if (!$p || !Guardian::canSignIn((string)$p['email'])) {
                throw new RuntimeException('This parent account is not open. Please contact the institute.');
            }
            Guardian::signIn((int)$p['id']);
            redirect('parent/index.php');
        }
        if ($step === 'email') {
            $email = mb_substr(trim((string)($_POST['email'] ?? '')), 0, 160);
            if (!Captcha::check('parent', (string)($_POST['captcha'] ?? ''), (string)($_POST['website'] ?? ''))) {
                throw new RuntimeException(Captcha::WRONG);
            }
            $email = mb_strtolower((string)Validate::email($email));
            // Only a parent's address gets a code; the page answers alike either way.
            if (Guardian::canSignIn($email)) {
                Otp::send('email', $email, 'parent');
            }
            $_SESSION['parent_code'] = ['email' => $email, 'at' => time()];
            redirect('parent/login.php');
        }
    } catch (RuntimeException $e) {
        $error = error_text($e);
        $pending = $_SESSION['parent_code'] ?? null;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Parent sign-in - <?= e(brand_name()) ?></title>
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
            <h1>Parent sign-in</h1>
            <?php if ($pending): ?>
                <p>If <b><?= e((string)$pending['email']) ?></b> has a parent account, a six-digit code is on its way to it. It works for ten minutes.</p>
            <?php else: ?>
                <p>For parents and guardians the institute has added. Enter your email and we send you a code; there is no password.</p>
            <?php endif; ?>
        </div>
        <?php if ($error !== null): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <?php if (!$mailOk): ?>
            <div class="notice notice-error" role="alert">Sign-in codes by email are not available right now. Please contact the institute.</div>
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
                <button type="submit" class="btn">Sign in</button>
            </form>
            <form method="post" action="" style="margin-top: 10px;">
                <?= csrf_field() ?><input type="hidden" name="step" value="again">
                <button type="submit" class="alt-link" style="background: none; border: 0; cursor: pointer; padding: 0;">Use another email, or send a new code</button>
            </form>
        <?php else: ?>
            <form method="post" action="">
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="email">
                <?= ff_email($email, null) ?>
                <?= captcha_field('parent') ?>
                <button type="submit" class="btn">Send me a code</button>
            </form>
            <p class="alt-link">No parent account yet? Ask the institute to add you to your child's account.</p>
        <?php endif; ?>
    </div>
    <?= entry_close() ?>
    <?= entry_foot() ?>
</body>
</html>
