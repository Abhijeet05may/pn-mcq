<?php
/**
 * Super admin: Staff security. Every staff sign-in and failed try, a tab
 * per account (a new account gets its tab by itself), the usernames that
 * are no account, one IP across every account, unlocking, deleting
 * history, and where the alert emails go.
 *
 * Owner's request (Nov 2026). Reads and writes only through StaffLogin.
 * Nothing here is shown to an admin or editor: AREA_SUPER.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

$me = Auth::user() ?? [];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $back = (string)($_POST['back'] ?? '');
    $back = preg_match('/^[a-z0-9=&_.:%-]*$/i', $back) ? $back : '';
    $to = 'super/staff_logins.php' . ($back !== '' ? '?' . $back : '');

    try {
        if ($action === 'unlock') {
            if (StaffLogin::unlock((int)($_POST['id'] ?? 0), $me)) {
                flash('Unlocked. They can sign in now.', 'success');
            }
            redirect($to);
        }

        if ($action === 'purge') {
            if (trim((string)($_POST['confirm'] ?? '')) !== 'DELETE') {
                throw new RuntimeException('Type DELETE in capitals to delete history.');
            }
            $who = (string)($_POST['who'] ?? '');
            $who = in_array($who, ['all', 'unknown'], true) ? $who : (int)$who;
            if ($who === 0) {
                throw new RuntimeException('Choose whose history to delete.');
            }
            $before = ($_POST['range'] ?? '') === 'before' ? trim((string)($_POST['before'] ?? '')) : null;
            $n = StaffLogin::purge($who, $before, $me);
            flash('Deleted ' . number_format($n) . ' ' . ($n === 1 ? 'row' : 'rows') . '. The deletion itself is kept under Settings.', 'success');
            redirect($to);
        }

        if ($action === 'alert_email') {
            $err = StaffLogin::setAlertEmail((string)($_POST['email'] ?? ''));
            if ($err !== null) {
                throw new RuntimeException($err);
            }
            flash(StaffLogin::alertEmail() === '' ? 'Alert emails switched off.' : 'Saved. Every staff sign-in will be emailed there.', 'success');
            redirect('super/staff_logins.php?tab=settings');
        }

        if ($action === 'test_mail') {
            $addr = StaffLogin::alertEmail();
            if ($addr === '') {
                throw new RuntimeException('Save an alert email first.');
            }
            Notify::sendNow($addr, 'mail_test', 'Test from Staff security on ' . brand_name(),
                "This is a test. Staff sign-in alerts for " . brand_name() . " will come to this address.\n\n— " . brand_name());
            if (StaffLogin::mailIsFileOnly()) {
                // Kept on the server, never sent: not a test that mail reaches anyone.
                flash('Not sent: email is set to "Written to logs/mail-outbox" on Sign-in & email, so the test was only saved as a file on the server. Choose SMTP there, then send the test again.', 'error');
                redirect('super/staff_logins.php?tab=settings');
            }
            set_setting(StaffLogin::ALERT_TESTED, (string)time());
            flash('Test email sent to ' . $addr . '. Check its inbox, and the spam folder.', 'success');
            redirect('super/staff_logins.php?tab=settings');
        }

        if ($action === 'two_step') {
            $on = ($_POST['on'] ?? '') === '1';
            $err = StaffLogin::setTwoStep($on, (int)($me['id'] ?? 0));
            if ($err !== null) {
                throw new RuntimeException($err);
            }
            flash($on ? 'Sign-in codes are on. From the next sign-in, every staff account needs the code sent to its email.' : 'Sign-in codes are off. A password alone signs in again.', 'success');
            redirect('super/staff_logins.php?tab=settings');
        }

        if ($action === 'recovery') {
            // Shown once, on the next page, then gone: only their hashes are kept.
            $_SESSION['staff_recovery_show'] = StaffLogin::makeRecoveryCodes((int)($me['id'] ?? 0));
            redirect('super/staff_logins.php?tab=settings');
        }
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

// ---- what to show ------------------------------------------------------------------
$accounts = StaffLogin::accounts();
$byId = [];
foreach ($accounts as $a) {
    $byId[(int)$a['id']] = $a;
}
$uid = (int)($_GET['u'] ?? 0);
$ip = trim((string)($_GET['ip'] ?? ''));
$ip = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
$tab = match (true) {
    $uid > 0 && isset($byId[$uid])          => 'account',
    $ip !== ''                              => 'ip',
    ($_GET['tab'] ?? '') === 'unknown'      => 'unknown',
    ($_GET['tab'] ?? '') === 'settings'     => 'settings',
    default                                 => 'overview',
};
$filter = [
    'result' => (string)($_GET['result'] ?? ''),
    'from'   => (string)($_GET['from'] ?? ''),
    'to'     => (string)($_GET['to'] ?? ''),
];
if ($tab !== 'ip') {
    $filter['ip'] = trim((string)($_GET['fip'] ?? ''));
} else {
    $filter['ip'] = $ip;
}
$page = max(1, (int)($_GET['page'] ?? 1));
$hist = null;
if ($tab === 'account') {
    $hist = StaffLogin::history($uid, $filter, $page);
} elseif ($tab === 'unknown') {
    $hist = StaffLogin::history('unknown', $filter, $page);
} elseif ($tab === 'ip') {
    $hist = StaffLogin::history('any', $filter, $page);
}
$pages = $hist ? max(1, (int)ceil($hist['total'] / StaffLogin::PER_PAGE)) : 1;
$day = StaffLogin::lastDay();
$unknownCount = StaffLogin::unknownCount();

/** This page's address with some query values changed. */
$here = static function (array $change = []) use ($tab, $uid, $ip, $filter): string {
    $q = match ($tab) {
        'account' => ['u' => $uid],
        'ip'      => ['ip' => $ip],
        'unknown', 'settings' => ['tab' => $tab],
        default   => [],
    };
    if (in_array($tab, ['account', 'unknown', 'ip'], true)) {
        $q += array_filter(['result' => $filter['result'], 'from' => $filter['from'], 'to' => $filter['to'], 'fip' => $tab !== 'ip' ? $filter['ip'] : '']);
    }
    $q = array_filter($change + $q, static fn($v) => $v !== null && $v !== '');
    return 'staff_logins.php' . ($q ? '?' . http_build_query($q) : '');
};
$backQuery = (string)parse_url($here(), PHP_URL_QUERY);
$name = static fn(array $a): string => (string)($a['display_name'] ?: $a['username']);
$ago = static function (?string $at): string {
    if (!$at) {
        return 'Never';
    }
    $s = max(0, time() - (int)strtotime($at));
    return match (true) {
        $s < 90    => 'just now',
        $s < 3600  => round($s / 60) . ' min ago',
        $s < 86400 => ($h = (int)round($s / 3600)) . ($h === 1 ? ' hour ago' : ' hours ago'),
        default    => ($d = (int)round($s / 86400)) . ($d === 1 ? ' day ago' : ' days ago'),
    };
};
$pillClass = ['ok' => 'pill-ok', 'bad' => 'pill-danger', 'warn' => 'pill-warn', 'info' => 'pill-live'];

$pageTitle = 'Staff security';
$area      = AREA_SUPER;
$navKey    = 'super-staff-logins';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<style>
    .sl-tabs { display: flex; flex-wrap: wrap; max-width: 100%; }
    .sl-tab-sub { margin-left: 6px; font-size: 12px; color: var(--text-faint); }
    .sl-tab.is-locked { color: var(--state-danger); }
    .sl-who { display: flex; align-items: center; gap: var(--space-3); min-width: 0; }
    .sl-av { flex: 0 0 auto; display: grid; place-items: center; width: 34px; height: 34px; border-radius: 50%; background: var(--surface-sunken); color: var(--text-primary); font-weight: 700; font-size: 14px; border: 1px solid var(--border); }
    .sl-who b { display: block; color: var(--text-primary); font-weight: 600; }
    .sl-who small { display: block; font-size: 12px; color: var(--text-muted); font-family: var(--font-mono); overflow-wrap: anywhere; }
    .sl-ip { font-family: var(--font-mono); font-size: 13px; }
    .sl-dev { font-size: 13px; color: var(--text-secondary); }
    .sl-note { display: block; font-size: 12px; color: var(--text-muted); }
    .sl-filters { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: flex-end; padding: var(--space-4) var(--space-5); border-bottom: 1px solid var(--border); }
    .sl-filters .form-group { margin: 0; }
    .sl-filters .form-label { font-size: 12px; margin-bottom: 4px; }
    .sl-filters .form-control { width: auto; min-width: 140px; }
    .sl-lock { display: flex; align-items: center; justify-content: space-between; gap: var(--space-3); flex-wrap: wrap; margin-bottom: var(--space-4); }
    .sl-empty { padding: var(--space-6) var(--space-5); text-align: center; color: var(--text-muted); }
    .sl-range { display: grid; gap: var(--space-2); }
    .sl-range label { display: flex; align-items: center; gap: var(--space-2); font-weight: 400; margin: 0; }
    .sl-fail { color: var(--state-danger); font-weight: 600; }
    .ps-fig.is-full { border-color: var(--state-danger); }
    .sl-codes { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: var(--space-2) var(--space-4); margin: 0; padding-left: 1.4em; font-family: var(--font-mono); font-size: 16px; font-weight: 600; letter-spacing: .04em; }
    .sl-codes-card { margin-bottom: var(--space-5); border-color: var(--state-warning); }
    .sl-list { margin: 4px 0 0; padding-left: 1.2em; }
    @media print {
        body * { visibility: hidden; }
        .sl-codes-card, .sl-codes-card * { visibility: visible; }
        .sl-codes-card { position: absolute; left: 0; top: 0; }
    }
    /* A narrow screen scrolls the table sideways rather than breaking a pill or a time. */
    .sl-hist .pill, .sl-hist td:first-child, .sl-hist .sl-ip { white-space: nowrap; }
    .sl-hist .pill + .pill { margin-left: 4px; }
    @media (max-width: 640px) {
        .sl-filters .form-control { min-width: 0; width: 100%; }
        .sl-filters .form-group { flex: 1 1 140px; }
    }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="ui-head">
    <div>
        <h1>Staff security</h1>
        <p>Every staff sign-in and failed try, with its IP and device. Passwords are never kept, right or wrong. Only you see this page.</p>
    </div>
</div>

<div class="ps-figs">
    <div class="ps-fig"><b><?= number_format($day['ok']) ?></b><span>Sign-ins, last 24 hours</span></div>
    <div class="ps-fig<?= $day['failed'] ? ' is-full' : '' ?>"><b><?= number_format($day['failed']) ?></b><span>Failed tries, last 24 hours<?= $day['fail_ips'] ? ', from ' . $day['fail_ips'] . ' ' . ($day['fail_ips'] === 1 ? 'IP' : 'IPs') : '' ?></span></div>
    <div class="ps-fig<?= $day['locked'] ? ' is-full' : '' ?>"><b><?= count($day['locked']) ?></b><span>Accounts locked now</span></div>
    <div class="ps-fig"><b><?= StaffLogin::alertEmail() !== '' ? 'On' : 'Off' ?></b><span>Sign-in emails to you</span></div>
</div>

<nav class="ui-tabs-list sl-tabs" aria-label="Staff security">
    <a class="ui-tab" href="staff_logins.php" aria-selected="<?= $tab === 'overview' ? 'true' : 'false' ?>">Overview</a>
    <?php foreach ($accounts as $a): $locked = StaffLogin::lockedUntil($a) > 0; ?>
        <a class="ui-tab sl-tab<?= $locked ? ' is-locked' : '' ?>" href="staff_logins.php?u=<?= (int)$a['id'] ?>" aria-selected="<?= $tab === 'account' && $uid === (int)$a['id'] ? 'true' : 'false' ?>"><?= e($name($a)) ?><span class="sl-tab-sub"><?= $locked ? 'locked' : e(StaffLogin::roleLabel((string)$a['role'])) ?></span></a>
    <?php endforeach; ?>
    <a class="ui-tab" href="staff_logins.php?tab=unknown" aria-selected="<?= $tab === 'unknown' ? 'true' : 'false' ?>">Unknown names<span class="sl-tab-sub"><?= number_format($unknownCount) ?></span></a>
    <a class="ui-tab" href="staff_logins.php?tab=settings" aria-selected="<?= $tab === 'settings' ? 'true' : 'false' ?>">Settings</a>
</nav>

<?php if ($tab === 'overview'): ?>
    <div class="panel">
        <div class="panel-head">Every staff account · <?= count($accounts) ?></div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Account</th><th class="num">Sign-ins</th><th>Last sign-in</th><th class="num">Failed, 30 days</th><th class="num">IPs</th><th>Now</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($accounts as $a): $locked = StaffLogin::lockedUntil($a); ?>
                    <tr>
                        <td><div class="sl-who"><span class="sl-av" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($name($a), 0, 1))) ?></span><span><b><?= e($name($a)) ?></b><small><?= e(StaffLogin::roleLabel((string)$a['role'])) ?> · <?= e((string)$a['username']) ?></small></span></div></td>
                        <td class="num"><?= number_format((int)$a['signins']) ?></td>
                        <td><?= e($ago($a['last_ok'])) ?><?php if ($a['last_ip'] !== ''): ?><span class="sl-note">from <a class="sl-ip" href="staff_logins.php?ip=<?= e(rawurlencode((string)$a['last_ip'])) ?>"><?= e((string)$a['last_ip']) ?></a></span><?php endif; ?></td>
                        <td class="num<?= (int)$a['fails30'] ? ' sl-fail' : '' ?>"><?= number_format((int)$a['fails30']) ?></td>
                        <td class="num"><?= number_format((int)$a['ips']) ?></td>
                        <td>
                            <?php if ($locked): ?><span class="pill pill-danger">Locked until <?= e(date('h:i A', $locked)) ?></span>
                            <?php elseif (!(int)$a['is_active']): ?><span class="pill pill-warn">Switched off</span>
                            <?php else: ?><span class="pill pill-ok">Can sign in</span><?php endif; ?>
                        </td>
                        <td class="actions">
                            <?php if ($locked): ?>
                                <form method="post" action="staff_logins.php" style="display: inline;">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="unlock"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                    <button type="submit" class="btn btn-sm">Unlock</button>
                                </form>
                            <?php endif; ?>
                            <a class="btn btn-sm" href="staff_logins.php?u=<?= (int)$a['id'] ?>">History</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <p class="hint">A new staff account gets its own tab here by itself. Accounts are switched off, never deleted, so their history stays.</p>

<?php elseif ($tab === 'settings'):
    $meId = (int)($me['id'] ?? 0);
    $twoOn = StaffLogin::twoStepOn();
    $blockers = StaffLogin::twoStepBlockers($meId);
    $noEmail = StaffLogin::withoutEmail();
    $codesNow = $_SESSION['staff_recovery_show'] ?? null;
    unset($_SESSION['staff_recovery_show']);
    $left = StaffLogin::recoveryLeft($meId);
?>
    <?php if (is_array($codesNow)): ?>
        <div class="ui-card sl-codes-card">
            <div class="ui-card-header"><div><h2 class="ui-card-title">Your recovery codes</h2><p class="ui-card-desc">Shown only now. Write them down or print them, and keep them away from this computer. Each signs you in once, with your password, when the email code will not come or this IP is locked. Making new ones stops these.</p></div></div>
            <div class="ui-card-content">
                <ol class="sl-codes"><?php foreach ($codesNow as $c): ?><li><?= e($c) ?></li><?php endforeach; ?></ol>
            </div>
            <div class="ui-card-footer"><span class="ui-hint">Nobody can show these again, not even you.</span><button type="button" class="ui-btn ui-btn-outline ui-btn-sm" onclick="window.print()">Print</button></div>
        </div>
    <?php endif; ?>

    <div class="ui-card" style="margin-bottom: var(--space-5);">
        <div class="ui-card-header">
            <div><h2 class="ui-card-title">Sign-in code by email</h2><p class="ui-card-desc">After the password, every staff account (yours too) types a 6-digit code sent to its own email. A stolen password alone then gets nobody in.</p></div>
            <span class="ui-badge <?= $twoOn ? 'ui-badge-success' : 'ui-badge-secondary' ?>"><span class="dot"></span><?= $twoOn ? 'On' : 'Off' ?></span>
        </div>
        <div class="ui-card-content">
            <?php if (StaffLogin::offByServer()): ?>
                <div class="ui-alert ui-alert-warning"><div><b>Switched off in the credentials file</b>The line 'staff_2step' => false in config/credentials.php keeps it off whatever is set here.</div></div>
            <?php elseif (!$twoOn && $blockers): ?>
                <div class="ui-alert ui-alert-warning"><div><b>Before it can be switched on</b><ul class="sl-list"><?php foreach ($blockers as $bl): ?><li><?= e($bl) ?></li><?php endforeach; ?></ul></div></div>
            <?php elseif ($twoOn && $noEmail): ?>
                <div class="ui-alert ui-alert-destructive"><div><b>These accounts cannot sign in</b>They have no email for the code: <?= e(implode(', ', array_map(static fn($a) => (string)$a['username'], $noEmail))) ?>.</div></div>
            <?php endif; ?>
            <?php if ($noEmail): ?>
                <p class="ui-hint" style="margin: var(--space-3) 0 0;">Add an email to each on the Staff page:
                    <?php foreach ($noEmail as $i => $a): ?><?= $i ? ', ' : '' ?><a href="<?= e(url('admin/staff.php?edit=' . (int)$a['id'])) ?>"><?= e((string)$a['username']) ?></a><?php endforeach; ?>.</p>
            <?php endif; ?>
            <p class="ui-hint" style="margin: var(--space-3) 0 0;">If email stops working, sign in at the super admin page with a recovery code. If none is left, whoever holds the server can add <code>'staff_2step' => false</code> to config/credentials.php.</p>
        </div>
        <div class="ui-card-footer">
            <span class="ui-hint">Recovery codes left for you: <b><?= $left ?></b> of <?= StaffLogin::RECOVERY_COUNT ?></span>
            <div class="ui-head-actions">
                <form method="post" action="staff_logins.php" style="display: inline;">
                    <?= csrf_field() ?><input type="hidden" name="action" value="recovery">
                    <button type="submit" class="ui-btn ui-btn-outline ui-btn-sm"<?= $left ? ' onclick="return confirm(\'Make new recovery codes? The ones you have stop working.\')"' : '' ?>><?= $left ? 'Make new recovery codes' : 'Make recovery codes' ?></button>
                </form>
                <form method="post" action="staff_logins.php" style="display: inline;">
                    <?= csrf_field() ?><input type="hidden" name="action" value="two_step"><input type="hidden" name="on" value="<?= $twoOn ? '0' : '1' ?>">
                    <button type="submit" class="ui-btn ui-btn-sm<?= $twoOn ? ' ui-btn-destructive-outline' : '' ?>"<?= !$twoOn && $blockers ? ' disabled' : '' ?>><?= $twoOn ? 'Switch off' : 'Switch on' ?></button>
                </form>
            </div>
        </div>
    </div>

    <div class="ui-grid-2">
        <div class="ui-card">
            <div class="ui-card-header"><div><h2 class="ui-card-title">Sign-in emails</h2><p class="ui-card-desc">Every staff sign-in, your own too, and every lock is emailed here with its time, IP and device. Use your own address, not a shared one.</p></div></div>
            <form method="post" action="staff_logins.php">
                <?= csrf_field() ?><input type="hidden" name="action" value="alert_email">
                <div class="ui-card-content">
                    <div class="form-group" style="margin: 0;">
                        <label class="form-label" for="sl-email">Your email</label>
                        <input type="email" id="sl-email" name="email" class="form-control" value="<?= e(StaffLogin::alertEmail()) ?>" placeholder="Empty: no emails" autocomplete="email">
                        <span class="hint">Usernames that belong to no account are summed up at most once an hour.<?= Mailer::configured() ? '' : ' Email is not set up yet (Sign-in & email), so nothing can be sent.' ?></span>
                        <?php if (StaffLogin::mailIsFileOnly()): ?>
                            <div class="notice notice-warn" style="margin: var(--space-3) 0 0;">Emails are not being sent: <a href="<?= e(url('super/signin.php')) ?>">Sign-in & email</a> is set to write them to logs/mail-outbox on the server. Choose SMTP there for them to reach your inbox.</div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ui-card-footer">
                    <button type="submit" class="ui-btn ui-btn-sm">Save</button>
                </div>
            </form>
            <?php if (StaffLogin::alertEmail() !== ''): ?>
                <form method="post" action="staff_logins.php" class="ui-card-footer" style="border-top: 1px solid var(--border);">
                    <?= csrf_field() ?><input type="hidden" name="action" value="test_mail">
                    <p class="ui-hint"><?= ($t = (int)get_setting('staff_alert_tested_at')) ? 'Last test sent ' . e($ago(date('Y-m-d H:i:s', $t))) . '.' : 'No test sent yet.' ?></p>
                    <button type="submit" class="ui-btn ui-btn-outline ui-btn-sm">Send a test email</button>
                </form>
            <?php endif; ?>
        </div>

        <div class="ui-card">
            <div class="ui-card-header"><div><h2 class="ui-card-title">Delete history</h2><p class="ui-card-desc">History is never deleted by itself. Delete one account's from its tab, or everyone's here. Each deletion is recorded below and cannot be deleted.</p></div></div>
            <div class="ui-card-footer"><span></span><?= pp_button('purge-all', 'Delete everyone\'s history', 'ui-btn ui-btn-destructive-outline ui-btn-sm') ?></div>
        </div>
    </div>

    <div class="panel" style="margin-top: var(--space-5);">
        <div class="panel-head">Deletions</div>
        <?php $purges = StaffLogin::purges(); if (!$purges): ?>
            <div class="sl-empty">No history has been deleted.</div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>When</th><th>By</th><th>What</th><th class="num">Rows</th><th>From IP</th></tr></thead>
                    <tbody>
                    <?php foreach ($purges as $p): ?>
                        <tr><td><?= e(fmt_datetime($p['created_at'])) ?></td><td><?= e($p['by_name']) ?></td><td><?= e($p['scope']) ?></td><td class="num"><?= number_format((int)$p['rows_deleted']) ?></td><td class="sl-ip"><?= e($p['ip_address']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

<?php else: /* account, unknown names, one IP */ ?>
    <?php if ($tab === 'account'): $a = $byId[$uid]; $locked = StaffLogin::lockedUntil($a); ?>
        <div class="sl-lock">
            <div class="sl-who"><span class="sl-av" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($name($a), 0, 1))) ?></span><span><b><?= e($name($a)) ?></b><small><?= e(StaffLogin::roleLabel((string)$a['role'])) ?> · <?= e((string)$a['username']) ?><?= !(int)$a['is_active'] ? ' · switched off' : '' ?></small></span></div>
            <div class="ps-actions">
                <?php if ($locked): ?>
                    <form method="post" action="staff_logins.php" style="display: inline;">
                        <?= csrf_field() ?><input type="hidden" name="action" value="unlock"><input type="hidden" name="id" value="<?= $uid ?>"><input type="hidden" name="back" value="<?= e($backQuery) ?>">
                        <button type="submit" class="btn btn-primary">Unlock now</button>
                    </form>
                <?php endif; ?>
                <?= pp_button('purge', 'Delete history', 'btn btn-danger') ?>
            </div>
        </div>
        <?php if ($locked): ?>
            <div class="notice notice-error">Locked until <?= e(date('h:i A', $locked)) ?> after <?= StaffLogin::LOCK_FAILS ?> wrong tries. Not even the right password works until then, unless you unlock it.</div>
        <?php endif; ?>
        <div class="ps-figs">
            <div class="ps-fig"><b><?= number_format((int)$a['signins']) ?></b><span>Sign-ins in all</span></div>
            <div class="ps-fig"><b><?= e($ago($a['last_ok'])) ?></b><span>Last sign-in<?= $a['last_ip'] !== '' ? ', from ' . e((string)$a['last_ip']) : '' ?></span></div>
            <div class="ps-fig<?= (int)$a['fails30'] ? ' is-full' : '' ?>"><b><?= number_format((int)$a['fails30']) ?></b><span>Wrong passwords and codes, 30 days</span></div>
            <div class="ps-fig"><b><?= number_format((int)$a['ips']) ?></b><span>Different IPs signed in from</span></div>
        </div>
    <?php elseif ($tab === 'unknown'): ?>
        <div class="sl-lock">
            <p class="hint" style="margin: 0;">Tries with a username that belongs to no account. Many from one IP usually mean someone is guessing; nobody gets in this way.</p>
            <div class="ps-actions"><?= pp_button('purge', 'Delete these', 'btn btn-danger') ?></div>
        </div>
    <?php else: ?>
        <div class="sl-lock">
            <p class="hint" style="margin: 0;">Every try from <b class="sl-ip"><?= e($ip) ?></b>, on every account.</p>
            <a class="btn" href="staff_logins.php">Back to the overview</a>
        </div>
    <?php endif; ?>

    <div class="panel">
        <form method="get" action="staff_logins.php" class="sl-filters">
            <?php if ($tab === 'account'): ?><input type="hidden" name="u" value="<?= $uid ?>"><?php elseif ($tab === 'unknown'): ?><input type="hidden" name="tab" value="unknown"><?php else: ?><input type="hidden" name="ip" value="<?= e($ip) ?>"><?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="f-result">Result</label>
                <select id="f-result" name="result" class="form-control">
                    <option value="">Everything</option>
                    <option value="failed"<?= $filter['result'] === 'failed' ? ' selected' : '' ?>>Failed and locks only</option>
                    <?php foreach (StaffLogin::RESULTS as $rk => [$rl]): ?>
                        <option value="<?= e($rk) ?>"<?= $filter['result'] === $rk ? ' selected' : '' ?>><?= e($rl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($tab !== 'ip'): ?>
                <div class="form-group">
                    <label class="form-label" for="f-ip">IP address</label>
                    <input type="text" id="f-ip" name="fip" class="form-control" value="<?= e($filter['ip']) ?>" placeholder="Any" inputmode="decimal">
                </div>
            <?php endif; ?>
            <div class="form-group"><label class="form-label" for="f-from">From</label><input type="date" id="f-from" name="from" class="form-control" value="<?= e($filter['from']) ?>"></div>
            <div class="form-group"><label class="form-label" for="f-to">To</label><input type="date" id="f-to" name="to" class="form-control" value="<?= e($filter['to']) ?>"></div>
            <button type="submit" class="btn">Show</button>
            <?php if ($filter['result'] !== '' || $filter['from'] !== '' || $filter['to'] !== '' || ($tab !== 'ip' && $filter['ip'] !== '')): ?>
                <a class="btn" href="<?= e($here(['result' => null, 'from' => null, 'to' => null, 'fip' => null, 'page' => null])) ?>">Clear</a>
            <?php endif; ?>
        </form>
        <?php if (!$hist['rows']): ?>
            <div class="sl-empty"><?= $hist['total'] === 0 && $page === 1 ? 'Nothing here yet.' : 'Nothing on this page.' ?></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table sl-hist">
                    <thead><tr><th>When</th><?php if ($tab !== 'account'): ?><th>Username tried</th><?php endif; ?><th>Result</th><th>IP address</th><th>Device</th><th>Page</th></tr></thead>
                    <tbody>
                    <?php foreach ($hist['rows'] as $r): [$rl, $rc] = StaffLogin::RESULTS[$r['result']] ?? [$r['result'], 'info']; ?>
                        <tr>
                            <td><?= e(date('d M Y', (int)strtotime((string)$r['created_at']))) ?><span class="sl-note"><?= e(date('h:i:s A', (int)strtotime((string)$r['created_at']))) ?></span></td>
                            <?php if ($tab !== 'account'): ?>
                                <td><?php if ($r['admin_user_id'] !== null && isset($byId[(int)$r['admin_user_id']])): ?><a href="staff_logins.php?u=<?= (int)$r['admin_user_id'] ?>"><?= e((string)$r['username_tried']) ?></a><?php else: ?><span class="sl-ip"><?= e((string)$r['username_tried']) ?></span><?php endif; ?></td>
                            <?php endif; ?>
                            <td><span class="pill <?= e($pillClass[$rc] ?? '') ?>"><?= e($rl) ?></span><?php if ($r['new_ip']): ?> <span class="pill pill-warn">New IP</span><?php endif; ?><?php if ($r['note']): ?><span class="sl-note"><?= e((string)$r['note']) ?></span><?php endif; ?></td>
                            <td><?php if ($r['ip_address'] !== ''): ?><a class="sl-ip" href="staff_logins.php?ip=<?= e(rawurlencode((string)$r['ip_address'])) ?>" title="Every try from this IP"><?= e((string)$r['ip_address']) ?></a><?php else: ?><span class="cell-sub">—</span><?php endif; ?></td>
                            <td class="sl-dev" title="<?= e((string)$r['user_agent']) ?>"><?= e(StaffLogin::device($r['user_agent'])) ?></td>
                            <td><?= $r['door'] === 'super' ? 'Super admin' : ($r['door'] === 'staff' ? 'Staff' : '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pages > 1): ?>
                <div class="pager">
                    <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= e($here(['page' => $page - 1 > 1 ? $page - 1 : null])) ?>">&lsaquo; Previous</a><?php endif;
                    $prev = null;
                    foreach (page_window($page, $pages) as $p):
                        if ($prev !== null && $p > $prev + 1): ?><span class="pager-gap">…</span><?php endif; ?>
                        <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="<?= e($here(['page' => $p > 1 ? $p : null])) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
                    <?php $prev = $p; endforeach;
                    if ($page < $pages): ?><a class="btn btn-sm" href="<?= e($here(['page' => $page + 1])) ?>">Next &rsaquo;</a><?php endif; ?>
                    <span class="pager-count">Page <?= $page ?> of <?= $pages ?> · <?= number_format($hist['total']) ?> <?= $hist['total'] === 1 ? 'row' : 'rows' ?></span>
                </div>
            <?php else: ?>
                <p class="hint" style="padding: 0 var(--space-5) var(--space-4); margin: var(--space-3) 0 0;"><?= number_format($hist['total']) ?> <?= $hist['total'] === 1 ? 'row' : 'rows' ?>.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php
// The delete window: one account's or the unknown names' from their tab, everyone's from Settings.
$purgeWindows = [];
if ($tab === 'account') {
    $purgeWindows['purge'] = [(string)$uid, 'Delete ' . $name($byId[$uid]) . '\'s history'];
} elseif ($tab === 'unknown') {
    $purgeWindows['purge'] = ['unknown', 'Delete the unknown names'];
} elseif ($tab === 'settings') {
    $purgeWindows['purge-all'] = ['all', 'Delete everyone\'s history'];
}
foreach ($purgeWindows as $winId => [$who, $title]): ?>
    <?= pp_open($winId, $title, 'This cannot be undone. The deletion itself is recorded under Settings, with your name.', false, 'small') ?>
    <form method="post" action="staff_logins.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="purge">
        <input type="hidden" name="who" value="<?= e($who) ?>">
        <input type="hidden" name="back" value="<?= e($backQuery) ?>">
        <div class="pp-body">
            <div class="sl-range">
                <label><input type="radio" name="range" value="all" checked> All of it</label>
                <label><input type="radio" name="range" value="before"> Only what is older than <input type="date" name="before" class="form-control" style="width: auto;" value="<?= e(date('Y-m-d', strtotime('-90 days'))) ?>" aria-label="Delete before this day"></label>
            </div>
            <div class="form-group" style="margin: var(--space-4) 0 0;">
                <label class="form-label" for="<?= e($winId) ?>-confirm">Type DELETE to confirm</label>
                <input type="text" id="<?= e($winId) ?>-confirm" name="confirm" class="form-control" autocomplete="off" required pattern="DELETE">
            </div>
        </div>
        <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-danger">Delete</button></div>
    </form>
    <?= pp_close() ?>
<?php endforeach; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
