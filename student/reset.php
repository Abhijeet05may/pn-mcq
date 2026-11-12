<?php
/**
 * Choose a new password, after a code proved the account's email
 * (student/verify.php leaves $_SESSION['reset_student'] for ten
 * minutes). Saving it signs the student in.
 */
require_once __DIR__ . '/../config/config.php';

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
    $p1 = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    try {
        if ($p1 !== $p2) {
            throw new RuntimeException('The two passwords are not the same.');
        }
        Student::setPassword((int)$account['id'], $p1);
        unset($_SESSION['reset_student']);
        Db::run('DELETE FROM login_attempts WHERE username IN (?, ?)', [
            mb_substr('student:' . $account['roll_no'], 0, 60),
            mb_substr('student:' . mb_strtolower(trim((string)$account['email'])), 0, 60),
        ]);
        Student::signIn($account);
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
</head>
<body>
    <div class="card">
        <div class="header-logo">
            <h1 style="font-size: 24px; font-weight: 800; color: var(--s-primary); margin-bottom: 8px;"><?= e(get_setting('institute_name') ?? brand_name()) ?></h1>
            <h2 style="font-size: 18px; color: var(--s-ink); margin-bottom: 4px;">Choose a new password</h2>
            <p>For <?= e($account['name']) ?>, roll number <?= e($account['roll_no']) ?></p>
        </div>
        <?php if ($error !== null): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" action="">
            <?= csrf_field() ?>
            <div class="form-group">
                <input type="password" name="password" id="password" class="form-control" required placeholder=" " minlength="6" autocomplete="new-password" autofocus>
                <label for="password" class="form-label">New password</label>
            </div>
            <div class="form-group">
                <input type="password" name="password2" id="password2" class="form-control" required placeholder=" " minlength="6" autocomplete="new-password">
                <label for="password2" class="form-label">The same again</label>
            </div>
            <button type="submit" class="btn">Save and sign in</button>
        </form>
    </div>
</body>
</html>
