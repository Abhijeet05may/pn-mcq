<?php
/**
 * Stop one kind of email, or every optional one, from the link at the foot
 * of the email (lib/Notify.php). No sign-in: a parent has none. The link is
 * signed for that address and kind, so it cannot stop anyone else's mail.
 * Opening the link changes nothing; pressing the button (POST) does, so a
 * mail program that opens links to scan them stops nothing.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/entry_shell.php';

$email = mb_strtolower(trim((string)($_REQUEST['e'] ?? '')));
$kind  = (string)($_REQUEST['k'] ?? '');
$token = (string)($_REQUEST['t'] ?? '');
$valid = filter_var($email, FILTER_VALIDATE_EMAIL)
    && isset(Notify::KINDS[$kind]) && Notify::KINDS[$kind]['optional']
    && hash_equals(Notify::token($email, $kind), $token);

$done = null;
if ($valid && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $what = (string)($_POST['what'] ?? '');
    if ($what === 'stop') {
        Notify::stop($email, !empty($_POST['all']) ? Notify::ALL : $kind);
        $done = !empty($_POST['all']) ? 'all' : 'kind';
    } elseif ($what === 'resume') {
        Notify::resume($email, $kind);
        Notify::resume($email, Notify::ALL);
        $done = 'resumed';
    }
}
$stoppedNow = $valid && Notify::stopped($email, $kind);
// Shown half hidden: the page may be on a shared screen.
$shown = $valid ? preg_replace('/^(.).*(@.*)$/u', '$1•••$2', $email) : '';
$label = $valid ? mb_strtolower(Notify::KINDS[$kind]['label']) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Email settings - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
    <?= entry_head() ?>
</head>
<body class="s-themed">
    <?= entry_top() ?>
    <main class="entry-main">
    <div class="card">
        <div class="header-logo">
            <h1>Email settings</h1>
        </div>
        <?php if (!$valid): ?>
            <div class="notice notice-error" role="alert">This link is not complete. Use the link at the foot of the email again, or write to us.</div>
        <?php else: ?>
            <?php if ($done === 'kind' || $done === 'all'): ?>
                <div class="notice notice-success" role="status">Done. <?= $done === 'all' ? 'We will send ' . e($shown) . ' no more optional emails.' : 'No more emails when ' . e($label) . '.' ?> Sign-in codes and replies to your own requests still come.</div>
            <?php elseif ($done === 'resumed'): ?>
                <div class="notice notice-success" role="status">These emails are back on for <?= e($shown) ?>.</div>
            <?php endif; ?>

            <?php if ($stoppedNow): ?>
                <p>Emails to <strong><?= e($shown) ?></strong> when <?= e($label) ?> are stopped.</p>
                <form method="post" action="">
                    <?= csrf_field() ?>
                    <input type="hidden" name="e" value="<?= e($email) ?>">
                    <input type="hidden" name="k" value="<?= e($kind) ?>">
                    <input type="hidden" name="t" value="<?= e($token) ?>">
                    <button type="submit" name="what" value="resume" class="btn btn-outline">Send them again</button>
                </form>
            <?php else: ?>
                <p>Stop emails to <strong><?= e($shown) ?></strong> when <?= e($label) ?>?</p>
                <form method="post" action="">
                    <?= csrf_field() ?>
                    <input type="hidden" name="e" value="<?= e($email) ?>">
                    <input type="hidden" name="k" value="<?= e($kind) ?>">
                    <input type="hidden" name="t" value="<?= e($token) ?>">
                    <label class="consent-agree" style="font-weight: 400; margin: 0 0 18px;">
                        <input type="checkbox" name="all" value="1">
                        <span>Stop every optional email from <?= e(brand_name()) ?></span>
                    </label>
                    <button type="submit" name="what" value="stop" class="btn">Stop these emails</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <p class="alt-link"><a href="<?= e(url('')) ?>">Go to the homepage</a></p>
    </div>
    </main>
    <?= entry_foot() ?>
</body>
</html>
