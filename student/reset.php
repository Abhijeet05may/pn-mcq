<?php
/**
 * Choose a new password, after a code proved the account's email
 * (student/verify.php leaves $_SESSION['reset_student'] for ten
 * minutes). Saving it signs the student in.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/entry_shell.php';

$r = $_SESSION['reset_student'] ?? null;
if (!is_array($r) || (int)($r['until'] ?? 0) < time()) {
    unset($_SESSION['reset_student']);
    redirect('student/forgot.php');
}
$account = Student::accountRow((int)$r['id']);
if (!$account) {
    unset($_SESSION['reset_student']);
    redirect('student/login.php');
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $p1 = Validate::password((string)($_POST['password'] ?? ''), (string)($_POST['password_confirm'] ?? ''));
        Student::setPassword((int)$account['id'], $p1);
        unset($_SESSION['reset_student']);
        Db::run('DELETE FROM login_attempts WHERE username IN (?, ?)', [
            mb_substr('student:' . $account['roll_no'], 0, 60),
            mb_substr('student:' . mb_strtolower(trim((string)$account['email'])), 0, 60),
        ]);
        Student::signIn($account, 'code');
        redirect('student/home.php');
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
    <title>New password - <?= e(brand_name()) ?></title>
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
            <h1>Choose a new password</h1>
            <p>For <?= e($account['name']) ?><?= Student::showsRoll($account) ? ', roll number ' . e($account['roll_no']) : '' ?></p>
        </div>
        <?php if ($error !== null): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" action="">
            <?= csrf_field() ?>
            <?= ff_password('password', 'New password', null) ?>
            <?= ff_password('password_confirm', 'Confirm password', null, true) ?>
            <button type="submit" class="btn">Save and sign in</button>
        </form>
    </div>
    <?= entry_close() ?>
    <?= entry_foot() ?>
</body>
</html>
