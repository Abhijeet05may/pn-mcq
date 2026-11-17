<?php

/**
 * Super admin: outgoing email, and how students sign up and sign in.
 *
 * Here and not under admin/ because each setting can shut students out:
 * a wrong mail password stops every sign-in code, and requiring a code
 * on the guest form stops every guest when mail is down.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'mail' && !Mailer::fromCredentials()) {
            $driver = ($_POST['mail_driver'] ?? '') === 'mail' ? 'mail' : 'smtp';
            $from = trim((string)($_POST['mail_from'] ?? ''));
            if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('The "send from" address does not look like an email address.');
            }
            $port = (int)($_POST['mail_port'] ?? 465);
            if ($port < 1 || $port > 65535) {
                throw new RuntimeException('The port is a number such as 465 or 587.');
            }
            set_setting('mail_driver', $driver);
            set_setting('mail_host', mb_substr(trim((string)($_POST['mail_host'] ?? '')), 0, 120));
            set_setting('mail_port', (string)$port);
            set_setting('mail_secure', in_array($_POST['mail_secure'] ?? '', ['ssl', 'tls', 'none'], true) ? $_POST['mail_secure'] : 'ssl');
            set_setting('mail_user', mb_substr(trim((string)($_POST['mail_user'] ?? '')), 0, 160));
            set_setting('mail_from', mb_substr($from, 0, 160));
            set_setting('mail_from_name', mb_substr(trim((string)($_POST['mail_from_name'] ?? '')), 0, 80));
            // An empty box keeps the saved password; it is never shown back.
            $pass = (string)($_POST['mail_pass'] ?? '');
            if ($pass !== '') {
                set_setting('mail_pass', Secret::encrypt($pass));
            }
            if (!empty($_POST['mail_pass_clear'])) {
                set_setting('mail_pass', '');
            }
            flash('Email settings saved. Send a test email to check them.');
        }

        if ($action === 'guest') {
            $on = ($_POST['guest_verify'] ?? '') === 'email';
            if ($on && !Mailer::configured()) {
                throw new RuntimeException('Set up outgoing email first: with no way to send the code, every guest would be shut out.');
            }
            set_setting('guest_verify', $on ? 'email' : 'off');
            flash($on ? 'Guests now confirm their email with a code before a test.' : 'Guests start without a code, as before.');
        }

        if ($action === 'accounts') {
            $on = !empty($_POST['student_signup']);
            if ($on && !Mailer::configured()) {
                throw new RuntimeException('Set up outgoing email first: a new account is confirmed by a code sent to the student\'s email.');
            }
            set_setting('student_signup', $on ? '1' : '0');
            flash($on ? 'Students can now create their own account.' : 'Only staff make student accounts now.');
        }

        if ($action === 'google') {
            if (!Google::fromCredentials()) {
                $id = trim((string)($_POST['google_client_id'] ?? ''));
                if ($id !== '' && !preg_match('/^[0-9A-Za-z._-]+\.apps\.googleusercontent\.com$/', $id)) {
                    throw new RuntimeException('A Client ID ends in .apps.googleusercontent.com. Copy it again from Google Cloud Console.');
                }
                set_setting('google_client_id', $id);
                $secret = trim((string)($_POST['google_client_secret'] ?? ''));
                if ($secret !== '') {
                    set_setting('google_client_secret', Secret::encrypt($secret));
                }
                if (!empty($_POST['google_secret_clear'])) {
                    set_setting('google_client_secret', '');
                }
            }
            $on = !empty($_POST['google_signin']);
            if ($on && !Google::configured()) {
                throw new RuntimeException('Enter the Client ID and Client secret before switching Google sign-in on.');
            }
            set_setting('google_signin', $on ? '1' : '0');
            flash($on ? 'Google sign-in is on. Try it once yourself from the student sign-in page.' : 'Google settings saved. The button is hidden.');
        }

        // Where the staff summary goes, and the address links in emails use.
        if ($action === 'notify') {
            $to = array_map('trim', preg_split('/[,\s;]+/', (string)($_POST['staff_digest_to'] ?? '')) ?: []);
            $to = array_values(array_filter($to, static fn(string $a): bool => $a !== ''));
            foreach ($to as $a) {
                if (!filter_var($a, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('"' . $a . '" does not look like an email address.');
                }
            }
            $site = rtrim(trim((string)($_POST['site_address'] ?? '')), '/');
            if ($site !== '' && !preg_match('#^https?://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#i', $site)) {
                throw new RuntimeException('The site address is the address of the homepage, such as https://www.example.com.');
            }
            set_setting('staff_digest_to', implode(', ', $to));
            set_setting('site_address', $site);
            flash('Saved.');
        }

        if ($action === 'mail_run') {
            $r = Notify::sendDue();
            flash($r['note'] ?? ($r['sent'] . ' sent, ' . $r['retry'] . ' to retry, ' . $r['failed'] . ' failed.'));
        }

        if ($action === 'mail_test') {
            $to = trim((string)($_POST['test_to'] ?? ''));
            Notify::sendNow($to, 'mail_test', 'Test email from ' . brand_name(),
                "This is a test from the Sign-in & email page of " . brand_name() . ".\n\nIf you can read this, students will get their sign-in codes.");
            flash(Mailer::config()['driver'] === 'file'
                ? 'Written to logs/mail-outbox on this machine (nothing is sent from here until email is set up).'
                : 'Test email sent to ' . $to . '. If it is not in the inbox in a minute, look in spam.');
        }

        redirect('super/signin.php');
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$s = settings_cache();
$mc = Mailer::config();
$passHint = Secret::hint($mc['pass'] ?? null);
$ns = Notify::status();
$mailCron = '/usr/bin/php ' . str_replace('\\', '/', (string)realpath(APP_ROOT)) . '/cron/mail.php';
$gHint = Secret::hint(Google::clientSecret());
$failed = $errors ? match ((string)($_POST['action'] ?? '')) {
    'mail' => 'mail', 'mail_test' => 'test', 'notify' => 'notify', 'accounts' => 'accounts', 'google' => 'google', 'guest' => 'guest', default => '',
} : '';
$mailOk = Mailer::configured();
$stuck = $ns['queued'] > 0 && (!$ns['lastRun'] || strtotime((string)$ns['lastRun']) < time() - 1800);
$signupOn = ($s['student_signup'] ?? '') === '1';
$googleOn = ($s['google_signin'] ?? '') === '1';
$guestOn = ($s['guest_verify'] ?? '') === 'email';
$show = static fn(?string $val, string $empty = 'Not set'): string => trim((string)$val) !== '' ? e((string)$val) : '<span class="is-empty">' . e($empty) . '</span>';
$ico = static fn(string $p): string => '<span class="ps-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $p . '</svg></span>';
$state = static fn(bool $on, string $yes, string $no, string $offClass = ''): string =>
    '<span class="ps-state ' . ($on ? 'is-ok' : $offClass) . '"><i></i>' . e($on ? $yes : $no) . '</span>';

$pageTitle = 'Sign-in & email';
$area      = AREA_SUPER;
$navKey    = 'super-signin';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<style>
    .si-chips { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-bottom: var(--space-4); }
    .si-chip { display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border: 1px solid var(--border); border-radius: var(--radius-pill); background: var(--surface-raised); font-size: 13px; color: var(--text-secondary); text-decoration: none; }
    .si-chip:hover { border-color: var(--accent); }
    .si-chip i { width: 8px; height: 8px; border-radius: 50%; background: var(--text-faint); }
    .si-chip.is-ok i { background: var(--state-success); }
    .si-chip.is-warn i { background: var(--state-warning); }
    .si-chip.is-bad i { background: var(--state-danger); }
    .si-nums { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: var(--space-2); margin-bottom: var(--space-3); }
    .si-nums div { padding: var(--space-3); border: 1px solid var(--border); border-radius: var(--radius); text-align: center; }
    .si-nums b { display: block; font-size: 20px; color: var(--text-primary); }
    .si-nums span { font-size: 12px; color: var(--text-muted); }
    .si-code { margin: var(--space-2) 0 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius); background: var(--surface-sunken); font-family: var(--font-mono); font-size: 12px; white-space: pre-wrap; overflow-wrap: anywhere; }
    .si-big { display: flex; align-items: center; gap: var(--space-3); padding: var(--space-3) var(--space-4); border-radius: var(--radius); margin-bottom: var(--space-3); background: var(--surface-sunken); }
    .si-big b { font-size: 16px; color: var(--text-primary); }
    .si-big.is-on { background: var(--state-success-soft); }
    .si-big.is-on b { color: var(--state-success); }
    .si-check { display: flex; gap: var(--space-3); align-items: flex-start; margin: 0; cursor: pointer; font-weight: 400; }
    .si-check input { margin-top: 4px; width: 18px; height: 18px; }
    .si-check b { display: block; color: var(--text-primary); }
    .si-check small { display: block; color: var(--text-muted); font-size: 13px; }
    .si-card-text { margin: 0 0 var(--space-3); font-size: 14px; color: var(--text-secondary); line-height: 1.5; }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="si-chips">
    <a class="si-chip <?= !$mailOk ? 'is-bad' : ($mc['driver'] === 'file' ? 'is-warn' : 'is-ok') ?>" href="#mail"><i></i><?= !$mailOk ? 'Email not set up' : ($mc['driver'] === 'file' ? 'Email kept on this computer' : 'Email set up') ?></a>
    <a class="si-chip <?= $stuck ? 'is-warn' : 'is-ok' ?>" href="#notify"><i></i><?= $stuck ? $ns['queued'] . ' emails waiting' : 'Mail queue moving' ?></a>
    <a class="si-chip <?= $signupOn ? 'is-ok' : '' ?>" href="#accounts"><i></i>Self sign-up <?= $signupOn ? 'on' : 'off' ?></a>
    <a class="si-chip <?= $googleOn ? 'is-ok' : '' ?>" href="#google"><i></i>Google <?= $googleOn ? 'on' : 'off' ?></a>
    <a class="si-chip <?= $guestOn ? 'is-ok' : '' ?>" href="#guest"><i></i>Guest code <?= $guestOn ? 'on' : 'off' ?></a>
</div>

<div class="ps-cards">
    <section class="ps-card" id="mail">
        <div class="ps-card-head"><?= $ico('<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 6-10 7L2 6"/>') ?><div class="grow"><h3>Outgoing email</h3><p>Sign-in codes, results, receipts and news go out this way.</p></div></div>
        <div class="ps-card-body">
            <?php if (Mailer::fromCredentials()): ?>
                <p class="si-card-text">Set in the credentials file, so it cannot be changed here. Sending from <?= e((string)$mc['from']) ?>.</p>
            <?php else: ?>
                <dl class="ps-dl">
                    <dt>Send by</dt><dd><?= e(match ($mc['driver']) { 'mail' => 'PHP mail()', 'file' => 'Written to logs/mail-outbox, not sent', default => 'SMTP' }) ?></dd>
                    <dt>Mail server</dt><dd><?= $show($s['mail_host'] ?? '') ?><?= ($s['mail_host'] ?? '') !== '' ? ':' . e((string)($s['mail_port'] ?? '465')) . ' · ' . e(strtoupper((string)($s['mail_secure'] ?? 'ssl'))) : '' ?></dd>
                    <dt>Account</dt><dd><?= $show($s['mail_user'] ?? '') ?></dd>
                    <dt>Password</dt><dd><?= $passHint ? 'Saved (' . e($passHint) . ')' : '<span class="is-empty">Not saved</span>' ?></dd>
                    <dt>Send from</dt><dd><?= $show($s['mail_from'] ?? '') ?><?= ($s['mail_from_name'] ?? '') !== '' ? ' · ' . e((string)$s['mail_from_name']) : '' ?></dd>
                </dl>
            <?php endif; ?>
        </div>
        <div class="ps-card-foot">
            <span class="grow"><?= $state($mailOk, 'Ready to send', 'No codes can be sent', 'is-bad') ?></span>
            <?= pp_button('test', 'Send a test', 'btn btn-sm') ?>
            <?php if (!Mailer::fromCredentials()): ?><?= pp_button('mail', 'Edit', 'btn btn-sm btn-primary') ?><?php endif; ?>
        </div>
    </section>

    <section class="ps-card" id="notify">
        <div class="ps-card-head"><?= $ico('<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0"/>') ?><div class="grow"><h3>Emails with news</h3><p>Answered doubts, new mock papers, welcomes, the staff's morning summary. Sent every five minutes by a cron job.</p></div></div>
        <div class="ps-card-body">
            <div class="si-nums">
                <div><b><?= (int)$ns['queued'] ?></b><span>Waiting</span></div>
                <div><b><?= (int)$ns['sent24'] ?></b><span>Sent today</span></div>
                <div><b><?= (int)$ns['failed'] ?></b><span>Failed this week</span></div>
            </div>
            <dl class="ps-dl">
                <dt>Last run</dt><dd><?= $ns['lastRun'] ? e(fmt_datetime($ns['lastRun'])) : '<span class="is-empty">Never</span>' ?></dd>
                <dt>Summary goes to</dt><dd><?= $show($s['staff_digest_to'] ?? '', 'The contact email') ?></dd>
                <dt>Site address</dt><dd><?= $show($s['site_address'] ?? '', 'Not saved: no links in scheduled emails') ?></dd>
                <?php if ($ns['lastError']): ?><dt>Last error</dt><dd><code><?= e((string)$ns['lastError']) ?></code></dd><?php endif; ?>
            </dl>
            <p class="hint" style="margin: var(--space-3) 0 0;">Cron job (hPanel → Advanced → Cron Jobs → Custom, every 5 minutes: <code>*/5 * * * *</code>):</p>
            <pre class="si-code"><?= e($mailCron) ?></pre>
        </div>
        <div class="ps-card-foot">
            <span class="grow"><?= $stuck ? '<span class="ps-state is-warn"><i></i>Emails are waiting: check the cron job</span>' : '' ?></span>
            <form method="post" action="signin.php" style="margin: 0;">
                <?= csrf_field() ?><input type="hidden" name="action" value="mail_run">
                <button type="submit" class="btn btn-sm"<?= $ns['queued'] ? '' : ' disabled' ?>>Send waiting now</button>
            </form>
            <a class="btn btn-sm" href="<?= e(url('super/mail_log.php')) ?>">Email log</a>
            <?= pp_button('notify', 'Edit', 'btn btn-sm btn-primary') ?>
        </div>
    </section>

    <section class="ps-card" id="accounts">
        <div class="ps-card-head"><?= $ico('<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-7 7-7s7 3 7 7M19 8v6M16 11h6"/>') ?><div class="grow"><h3>Student accounts</h3><p>Whether students can make their own account.</p></div></div>
        <div class="ps-card-body">
            <div class="si-big <?= $signupOn ? 'is-on' : '' ?>"><b><?= $signupOn ? 'On' : 'Off' ?></b><span><?= $signupOn ? 'Students may create their own account.' : 'Only staff make student accounts.' ?></span></div>
            <?php if (Student::loginMode() === Student::LOGIN_OFF): ?><p class="pp-warn" style="margin: 0;">Student sign-in is switched off under Settings, so this does not apply until it is on.</p><?php endif; ?>
            <p class="si-card-text">With email set up, every student with an email can already sign in with a code and reset a forgotten password.</p>
        </div>
        <div class="ps-card-foot"><span class="grow"></span><?= pp_button('accounts', 'Change', 'btn btn-sm btn-primary') ?></div>
    </section>

    <section class="ps-card" id="google">
        <div class="ps-card-head"><?= $ico('<circle cx="12" cy="12" r="9"/><path d="M12 12h8M16 12a4 4 0 1 1-1.2-2.8"/>') ?><div class="grow"><h3>Sign in with Google</h3><p>Only the name and email are asked of Google.</p></div></div>
        <div class="ps-card-body">
            <div class="si-big <?= $googleOn ? 'is-on' : '' ?>"><b><?= $googleOn ? 'On' : 'Off' ?></b><span><?= $googleOn ? '"Continue with Google" is shown to students.' : 'The Google button is hidden.' ?></span></div>
            <?php if (Google::fromCredentials()): ?>
                <p class="si-card-text">The Client ID and secret are set in the credentials file.</p>
            <?php else: ?>
                <dl class="ps-dl">
                    <dt>Client ID</dt><dd><?= $show($s['google_client_id'] ?? '') ?></dd>
                    <dt>Client secret</dt><dd><?= $gHint ? 'Saved (' . e($gHint) . ')' : '<span class="is-empty">Not saved</span>' ?></dd>
                </dl>
            <?php endif; ?>
        </div>
        <div class="ps-card-foot"><span class="grow"></span><?= pp_button('google', 'Set up', 'btn btn-sm btn-primary') ?></div>
    </section>

    <section class="ps-card" id="guest">
        <div class="ps-card-head"><?= $ico('<rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>') ?><div class="grow"><h3>Guest form</h3><p>Whether a guest confirms their email with a code before a test.</p></div></div>
        <div class="ps-card-body">
            <div class="si-big <?= $guestOn ? 'is-on' : '' ?>"><b><?= $guestOn ? 'On' : 'Off' ?></b><span><?= $guestOn ? 'Guests confirm their email with a code.' : 'Guests start without a code.' ?></span></div>
            <p class="si-card-text">Without a code, a test limited to a few sittings can be sat again under a made-up number.</p>
        </div>
        <div class="ps-card-foot"><span class="grow"></span><?= pp_button('guest', 'Change', 'btn btn-sm btn-primary') ?></div>
    </section>
</div>

<?php if (!Mailer::fromCredentials()): ?>
<?= pp_open('mail', 'Outgoing email', 'Your hosting\'s mail server. The password is stored encrypted and never shown again.', $failed === 'mail', 'wide') ?>
<form method="post" action="signin.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="mail">
    <div class="pp-body">
        <div class="form-group">
            <label class="form-label" for="m-driver">Send by</label>
            <select id="m-driver" name="mail_driver" class="form-control">
                <option value="smtp" <?= ($s['mail_driver'] ?? 'smtp') !== 'mail' ? 'selected' : '' ?>>SMTP, the hosting's mail server (recommended)</option>
                <option value="mail" <?= ($s['mail_driver'] ?? '') === 'mail' ? 'selected' : '' ?>>PHP mail(), no settings, more often in spam</option>
            </select>
        </div>
        <div class="pp-grid" style="grid-template-columns: minmax(0, 2fr) minmax(90px, 1fr) minmax(150px, 1fr);">
            <div class="form-group"><label class="form-label" for="m-host">Mail server</label><input type="text" id="m-host" name="mail_host" class="form-control" maxlength="120" placeholder="smtp.hostinger.com" value="<?= e($s['mail_host'] ?? '') ?>"></div>
            <div class="form-group"><label class="form-label" for="m-port">Port</label><input type="number" id="m-port" name="mail_port" class="form-control" min="1" max="65535" value="<?= e($s['mail_port'] ?? '465') ?>"></div>
            <div class="form-group"><label class="form-label" for="m-sec">Security</label>
                <select id="m-sec" name="mail_secure" class="form-control">
                    <?php foreach (['ssl' => 'SSL (port 465)', 'tls' => 'STARTTLS (port 587)', 'none' => 'None'] as $k => $label): ?>
                        <option value="<?= e($k) ?>" <?= ($s['mail_secure'] ?? 'ssl') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="pp-grid">
            <div class="form-group"><label class="form-label" for="m-user">Email account</label><input type="text" id="m-user" name="mail_user" class="form-control" maxlength="160" autocomplete="off" placeholder="noreply@yourdomain.in" value="<?= e($s['mail_user'] ?? '') ?>"></div>
            <div class="form-group"><label class="form-label" for="m-pass">Password</label><input type="password" id="m-pass" name="mail_pass" class="form-control" autocomplete="new-password" placeholder="<?= $passHint ? 'Saved (' . e($passHint) . '). Leave empty to keep it.' : '' ?>"></div>
        </div>
        <div class="pp-grid">
            <div class="form-group"><label class="form-label" for="m-from">Send from</label><input type="email" id="m-from" name="mail_from" class="form-control" maxlength="160" placeholder="noreply@yourdomain.in" value="<?= e($s['mail_from'] ?? '') ?>"><span class="pp-sub">Usually the same as the email account.</span></div>
            <div class="form-group"><label class="form-label" for="m-name">Sender name</label><input type="text" id="m-name" name="mail_from_name" class="form-control" maxlength="80" placeholder="<?= e(brand_name()) ?>" value="<?= e($s['mail_from_name'] ?? '') ?>"></div>
        </div>
        <?php if ($passHint): ?>
            <label class="si-check"><input type="checkbox" name="mail_pass_clear" value="1"><span><b>Remove the saved password</b></span></label>
        <?php endif; ?>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save email settings</button></div>
</form>
<?= pp_close() ?>
<?php endif; ?>

<?= pp_open('test', 'Send a test email', 'Check that sign-in codes will arrive.', $failed === 'test', 'small') ?>
<form method="post" action="signin.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="mail_test">
    <div class="pp-body">
        <div class="form-group">
            <label class="form-label" for="m-test">Send it to</label>
            <input type="email" id="m-test" name="test_to" class="form-control" required value="<?= e((string)($_POST['test_to'] ?? (Auth::user()['email'] ?? ''))) ?>">
            <span class="pp-sub">If it is not in the inbox in a minute, look in spam.</span>
        </div>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Send test</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('notify', 'Emails with news', 'Where the morning summary goes, and the address links in emails use.', $failed === 'notify') ?>
<form method="post" action="signin.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="notify">
    <div class="pp-body">
        <div class="form-group">
            <label class="form-label" for="n-staff">Morning summary goes to</label>
            <input type="text" id="n-staff" name="staff_digest_to" class="form-control" autocomplete="off" placeholder="<?= e(trim((string)($s['contact_email'] ?? '')) ?: 'office@your-domain') ?>" value="<?= e((string)($_POST['staff_digest_to'] ?? ($s['staff_digest_to'] ?? ''))) ?>">
            <span class="pp-sub">One address or several, separated by commas. Empty: the contact email from App details.</span>
        </div>
        <div class="form-group">
            <label class="form-label" for="n-site">Site address for links in emails</label>
            <input type="url" id="n-site" name="site_address" class="form-control" autocomplete="off" placeholder="<?= e(rtrim(public_url(''), '/')) ?>" value="<?= e((string)($_POST['site_address'] ?? ($s['site_address'] ?? ''))) ?>">
            <span class="pp-sub">The homepage of the live site, such as https://www.example.com. The cron job has no address of its own.</span>
        </div>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('accounts', 'Student accounts', 'Students who make their own account are users on the free limits or a plan.', $failed === 'accounts') ?>
<form method="post" action="signin.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="accounts">
    <div class="pp-body">
        <label class="si-check">
            <input type="checkbox" name="student_signup" value="1"<?= $signupOn ? ' checked' : '' ?>>
            <span><b>Students may create their own account</b><small>A "Create an account" link appears on the sign-in page. The student gives a name, email and password and confirms the email with a code. Needs outgoing email.</small></span>
        </label>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('google', 'Sign in with Google', 'An account with the same email is signed in; a new student gets an account if sign-up is on.', $failed === 'google', 'wide') ?>
<form method="post" action="signin.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="google">
    <div class="pp-body">
        <details>
            <summary style="cursor: pointer;"><strong>Setting it up in Google Cloud Console (once)</strong></summary>
            <ol style="margin: var(--space-2) 0 0; font-size: 14px; line-height: 1.6;">
                <li>Open console.cloud.google.com and create a project (any name).</li>
                <li>APIs &amp; Services → OAuth consent screen: External, the app name, a support email and the website address. Scopes: only email, profile and openid.</li>
                <li>APIs &amp; Services → Credentials → Create credentials → OAuth client ID → Web application.</li>
                <li>Under Authorised redirect URIs add exactly: <code><?= e(Google::redirectUri()) ?></code></li>
                <li>Copy the Client ID and Client secret into the boxes below.</li>
                <li>On the consent screen press Publish app. While it says Testing, only listed test users can sign in.</li>
            </ol>
            <p class="hint">The redirect address is this site's own: open this page on the live site to see the live one.</p>
        </details>
        <?php if (Google::fromCredentials()): ?>
            <div class="pp-warn">The Client ID and secret are set in the credentials file, so they cannot be changed here.</div>
        <?php else: ?>
            <div class="form-group">
                <label class="form-label" for="g-id">Client ID</label>
                <input type="text" id="g-id" name="google_client_id" class="form-control" autocomplete="off" placeholder="1234567890-abc.apps.googleusercontent.com" value="<?= e((string)($_POST['google_client_id'] ?? ($s['google_client_id'] ?? ''))) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="g-secret">Client secret</label>
                <input type="password" id="g-secret" name="google_client_secret" class="form-control" autocomplete="new-password" placeholder="<?= $gHint ? 'Saved (' . e($gHint) . '). Leave empty to keep it.' : '' ?>">
                <span class="pp-sub">Stored encrypted and never shown again.</span>
            </div>
            <?php if ($gHint): ?>
                <label class="si-check"><input type="checkbox" name="google_secret_clear" value="1"><span><b>Remove the saved secret</b></span></label>
            <?php endif; ?>
        <?php endif; ?>
        <label class="si-check">
            <input type="checkbox" name="google_signin" value="1"<?= $googleOn ? ' checked' : '' ?>>
            <span><b>Show "Continue with Google" to students</b><small>Try it once yourself from the student sign-in page after switching it on.</small></span>
        </label>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('guest', 'Guest form', 'A guest gives a name and, optionally, a phone and email.', $failed === 'guest') ?>
<form method="post" action="signin.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="guest">
    <div class="pp-body">
        <label class="si-check">
            <input type="checkbox" name="guest_verify" value="email"<?= $guestOn ? ' checked' : '' ?>>
            <span><b>Guests confirm their email with a code before a test</b><small>The email becomes required on the guest form. Continue with Google needs no code. If email stops working this switches itself off rather than shutting guests out.</small></span>
        </label>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
