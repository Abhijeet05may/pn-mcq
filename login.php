<?php
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';

if (Auth::check()) {
    redirect(Auth::homeFor(Auth::role()));
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Please fill in both fields.';
    } elseif (Auth::attempt($username, $password)) {
        $next = $_SESSION['_after_login'] ?? Auth::homeFor(Auth::role());
        unset($_SESSION['_after_login']);
        redirect($next);
    } else {
        $left = Auth::lockSecondsLeft($username);
        if ($left > 0) {
            $mins = ceil($left / 60);
            $error = "Too many failed attempts. Try again in $mins minute" . ($mins > 1 ? 's' : '') . ".";
        } else {
            $error = 'The details did not match.';
        }
    }
}

$themeVal = $_COOKIE[THEME_COOKIE] ?? 'system';
?><!doctype html>
<html lang="en"<?= theme_attr() ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Sign In · Physics Navigator</title>
<link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/admin.css')) ?>">
<script>window.BASE_URL = <?= json_encode(url()) ?>;</script>
<script src="<?= e(url('assets/js/theme.js')) ?>"></script>
<style>
.login-wrap {
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--space-4);
    background: var(--surface-page);
}
.login-card {
    width: 100%;
    max-width: 400px;
}
.login-logo {
    text-align: center;
    font-size: 24px;
    font-weight: 700;
    margin-bottom: var(--space-5);
}
.login-logo span {
    color: var(--accent);
}
</style>
</head>
<body>

<div class="login-wrap">
    <div class="login-card panel">
        <div class="panel-body">
            <div class="login-logo">Physics <span>Navigator</span></div>
            
            <?php if ($error): ?>
                <div class="notice notice-error"><?= e($error) ?></div>
            <?php endif; ?>
            <?php foreach (flash_take() as $f): ?>
                <div class="notice notice-<?= e($f['type']) ?>"><?= e($f['text']) ?></div>
            <?php endforeach; ?>

            <form method="post" action="<?= e(url('login.php')) ?>">
                <?= csrf_field() ?>
                <div class="form-group">
                    <label class="form-label" for="username">Username</label>
                    <input class="form-control" type="text" id="username" name="username" value="<?= e($username) ?>" required autofocus>
                </div>
                <div class="form-group">
                    <label class="form-label" for="password">Password</label>
                    <input class="form-control" type="password" id="password" name="password" required>
                </div>
                <button class="btn btn-primary" type="submit" style="width: 100%">Sign In</button>
            </form>
        </div>
    </div>
</div>

</body>
</html>
