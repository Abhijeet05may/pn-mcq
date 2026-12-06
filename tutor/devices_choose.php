<?php
/**
 * A teacher user's sign-in past their device limit (TutorSession::limit(),
 * two by default; 1.81.0) stops here: Tutor::signIn() proved who it is and
 * left only the account, the way in and the time in
 * $_SESSION['tutor_device_pick'] for ten minutes. They sign one device out
 * and the sign-in finishes, or cancel and nothing about it is kept.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/entry_shell.php';

$pick = Tutor::devicePick();
if ($pick === null) {
    flash('That sign-in waited too long. Please sign in again.', 'error');
    redirect('tutor/login.php');
}
$account = Tutor::find((int)$pick['id']);
if (!$account || $account['status'] !== 'active') {
    unset($_SESSION['tutor_device_pick']);
    redirect('tutor/login.php');
}
$tid = (int)$account['id'];

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'cancel') {
        unset($_SESSION['tutor_device_pick']);
        flash('Not signed in. Your other devices stay signed in.');
        redirect('tutor/login.php');
    }
    $device = (int)($_POST['device'] ?? 0);
    if ($device <= 0) {
        $error = 'Choose the device to sign out.';
    } elseif (!TutorSession::signOutDevice($tid, $device)) {
        $error = 'That device is no longer signed in. Choose another, or try again.';
    } elseif (TutorSession::full($tid)) {
        $error = 'Another device signed in meanwhile. Choose one more to sign out.';
    } else {
        Tutor::completeSignIn($tid, (string)$pick['method']);
        flash('Signed in. The device you chose was signed out.', 'success');
        redirect('tutor/index.php');
    }
}

$devices = TutorSession::devices($tid);
if (!TutorSession::full($tid)) {
    // Room again: a device signed out or went idle meanwhile.
    Tutor::completeSignIn($tid, (string)$pick['method']);
    redirect('tutor/index.php');
}
$max = TutorSession::limit();
$left = max(0, TutorSession::PICK_SECONDS - (time() - (int)$pick['at']));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign out a device - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
    <?= entry_head() ?>
    <style>
        .dv-list { display: grid; gap: 10px; margin: 0 0 16px; padding: 0; list-style: none; }
        .dv-item { position: relative; display: block; margin: 0; cursor: pointer; }
        .dv-item input { position: absolute; opacity: 0; width: 1px; height: 1px; }
        .dv-item > span { display: grid; grid-template-columns: 40px minmax(0, 1fr); gap: 12px; align-items: center; padding: 12px 14px; border: 1px solid var(--s-line); border-radius: 12px; background: var(--s-card); }
        .dv-item:hover > span { border-color: var(--s-ink-dim); }
        .dv-item input:checked + span { border-color: var(--s-primary); box-shadow: 0 0 0 1px var(--s-primary); }
        .dv-item input:focus-visible + span { outline: 2px solid var(--s-primary); outline-offset: 2px; }
        .dv-ico { display: grid; place-items: center; width: 40px; height: 40px; border-radius: 10px; background: var(--s-primary-soft); color: var(--s-primary); }
        .dv-ico svg { width: 20px; height: 20px; }
        .dv-name { display: block; font-weight: 600; color: var(--s-ink); }
        .dv-meta { display: block; font-size: 13px; color: var(--s-ink-dim); line-height: 1.45; overflow-wrap: anywhere; }
        .dv-actions { display: grid; gap: 8px; }
        .dv-cancel { background: none; border: 0; color: var(--s-ink-dim); font: inherit; font-size: 14px; text-decoration: underline; cursor: pointer; padding: 6px; }
        .dv-time { font-size: 13px; color: var(--s-ink-dim); text-align: center; margin: 12px 0 0; }
    </style>
</head>
<body class="s-themed">
    <?= entry_top() ?>
    <?= entry_open('teacher') ?>
    <div class="card">
        <div class="header-logo">
            <h1>Sign out a device</h1>
            <p><?= e((string)$account['name']) ?>, your teacher account is already signed in on <?= count($devices) ?> <?= count($devices) === 1 ? 'device' : 'devices' ?>, and can be on <?= $max ?> at a time. Choose one to sign out, and this device signs in instead.</p>
        </div>
        <?php if ($error !== null): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" action="">
            <?= csrf_field() ?>
            <ul class="dv-list" role="radiogroup" aria-label="Signed-in devices">
                <?php foreach ($devices as $i => $d): $phone = preg_match('/iPhone|Android phone/', $d['label']); ?>
                    <li>
                        <label class="dv-item">
                            <input type="radio" name="device" value="<?= (int)$d['id'] ?>"<?= $i === count($devices) - 1 ? ' checked' : '' ?> required>
                            <span>
                                <span class="dv-ico" aria-hidden="true"><?php if ($phone): ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M11 18h2"/></svg><?php else: ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg><?php endif; ?></span>
                                <span>
                                    <span class="dv-name"><?= e((string)$d['label']) ?></span>
                                    <span class="dv-meta">IP <?= e((string)($d['last_ip'] ?: $d['ip_address'] ?: 'not known')) ?> · signed in <?= e(fmt_datetime((string)$d['created_at'])) ?></span>
                                    <span class="dv-meta">Last active <?= e(fmt_datetime((string)$d['last_seen_at'])) ?></span>
                                </span>
                            </span>
                        </label>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="dv-actions">
                <button type="submit" name="action" value="revoke" class="btn">Sign that device out and continue</button>
                <button type="submit" name="action" value="cancel" class="dv-cancel" formnovalidate>Cancel, do not sign in here</button>
            </div>
        </form>
        <p class="dv-time">This waits <?= (int)ceil($left / 60) ?> more <?= (int)ceil($left / 60) === 1 ? 'minute' : 'minutes' ?>. A device signed out here is told so on its next page.</p>
    </div>
    <?= entry_close() ?>
    <?= entry_foot() ?>
</body>
</html>
