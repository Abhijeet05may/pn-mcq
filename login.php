<?php
/**
 * One sign-in page for both staff areas. Where you land afterwards
 * depends on your role, not on which link you clicked.
 */

declare(strict_types=1);

require __DIR__ . '/config/config.php';

if (Auth::check()) {
    redirect(Auth::homeFor(Auth::role()));
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (Auth::isLocked()) {
        $mins = (int)ceil(Auth::lockSecondsLeft() / 60);
        $error = "Too many attempts. Try again in about $mins minute"
               . ($mins === 1 ? '' : 's') . '.';
    } elseif (Auth::attempt((string)($_POST['username'] ?? ''),
                            (string)($_POST['password'] ?? ''))) {
        $next = $_SESSION['_after_login'] ?? null;
        unset($_SESSION['_after_login']);

        // Only follow a remembered path if the role can actually open it.
        if ($next && str_starts_with($next, BASE_URL . '/')) {
            $wantsAdmin = str_contains($next, '/admin/');
            if (!$wantsAdmin || Auth::isAdmin()) {
                header('Location: ' . $next);
                exit;
            }
        }
        redirect(Auth::homeFor(Auth::role()));
    } else {
        $error = 'That username and password do not match.';
    }
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Sign in · Physics Navigator</title>
<link rel="stylesheet" href="<?= e(url('assets/css/admin.css')) ?>">
</head>
<body>
<main class="wrap" style="max-width:380px;padding-top:14vh">

  <h1>Sign in</h1>
  <p class="sub">Question bank and results.</p>

  <?php if ($error): ?>
    <div class="notice notice-error"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="post" class="panel" autocomplete="off">
    <?= csrf_field() ?>
    <div class="field">
      <label for="u">Username</label>
      <input type="text" id="u" name="username" required autofocus
             value="<?= e((string)($_POST['username'] ?? '')) ?>">
    </div>
    <div class="field">
      <label for="p">Password</label>
      <input type="password" id="p" name="password" required>
    </div>
    <button class="btn btn-primary" style="width:100%;justify-content:center">Sign in</button>
  </form>

</main>
</body>
</html>
