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

        if ($action === 'mail_test') {
            $to = trim((string)($_POST['test_to'] ?? ''));
            Mailer::send($to, 'Test email from ' . brand_name(),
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

$pageTitle = 'Sign-in & email';
$area      = AREA_SUPER;
$navKey    = 'super-signin';
require __DIR__ . '/../includes/header.php';
?>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel" id="mail">
    <div class="panel-head">Outgoing email</div>
    <div class="panel-body">
        <?php if (Mailer::fromCredentials()): ?>
            <div class="notice notice-info">Email is set in the credentials file, so it cannot be changed here.
                Sending from <?= e((string)$mc['from']) ?>.</div>
        <?php else: ?>
            <?php if (!Mailer::configured()): ?>
                <div class="notice notice-warn">Email is not set up, so no sign-in codes can be sent.</div>
            <?php elseif ($mc['driver'] === 'file'): ?>
                <div class="notice notice-info">On this machine, with nothing set up, emails are written to logs/mail-outbox instead of being sent.</div>
            <?php endif; ?>

            <form method="post" action="signin.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="mail">

                <div class="form-group">
                    <label class="form-label" for="m-driver">Send by</label>
                    <select id="m-driver" name="mail_driver" class="form-control">
                        <option value="smtp" <?= ($s['mail_driver'] ?? 'smtp') !== 'mail' ? 'selected' : '' ?>>SMTP, the hosting's mail server (recommended)</option>
                        <option value="mail" <?= ($s['mail_driver'] ?? '') === 'mail' ? 'selected' : '' ?>>PHP mail(), no settings, more often in spam</option>
                    </select>
                </div>

                <div class="field-row">
                    <div class="form-group grow-2">
                        <label class="form-label" for="m-host">Mail server</label>
                        <input type="text" id="m-host" name="mail_host" class="form-control" maxlength="120"
                            placeholder="smtp.hostinger.com" value="<?= e($s['mail_host'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="m-port">Port</label>
                        <input type="number" id="m-port" name="mail_port" class="form-control" min="1" max="65535"
                            value="<?= e($s['mail_port'] ?? '465') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="m-sec">Security</label>
                        <select id="m-sec" name="mail_secure" class="form-control">
                            <?php foreach (['ssl' => 'SSL (port 465)', 'tls' => 'STARTTLS (port 587)', 'none' => 'None'] as $k => $label): ?>
                                <option value="<?= e($k) ?>" <?= ($s['mail_secure'] ?? 'ssl') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="field-row">
                    <div class="form-group">
                        <label class="form-label" for="m-user">Email account</label>
                        <input type="text" id="m-user" name="mail_user" class="form-control" maxlength="160" autocomplete="off"
                            placeholder="noreply@yourdomain.in" value="<?= e($s['mail_user'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="m-pass">Password</label>
                        <input type="password" id="m-pass" name="mail_pass" class="form-control" autocomplete="new-password"
                            placeholder="<?= $passHint ? 'Saved (' . e($passHint) . '). Leave empty to keep it.' : '' ?>">
                    </div>
                </div>

                <div class="field-row">
                    <div class="form-group">
                        <label class="form-label" for="m-from">Send from</label>
                        <input type="email" id="m-from" name="mail_from" class="form-control" maxlength="160"
                            placeholder="noreply@yourdomain.in" value="<?= e($s['mail_from'] ?? '') ?>">
                        <p class="hint">Usually the same as the email account.</p>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="m-name">Sender name</label>
                        <input type="text" id="m-name" name="mail_from_name" class="form-control" maxlength="80"
                            placeholder="<?= e(brand_name()) ?>" value="<?= e($s['mail_from_name'] ?? '') ?>">
                    </div>
                </div>

                <?php if ($passHint): ?>
                    <label style="display: flex; gap: 8px; align-items: center; margin-bottom: var(--space-3);">
                        <input type="checkbox" name="mail_pass_clear" value="1"> Remove the saved password
                    </label>
                <?php endif; ?>

                <div class="row">
                    <button type="submit" class="btn btn-primary">Save email settings</button>
                </div>
            </form>
        <?php endif; ?>

        <form method="post" action="signin.php" style="margin-top: var(--space-4);">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="mail_test">
            <div class="field-row" style="align-items: flex-end;">
                <div class="form-group grow-2">
                    <label class="form-label" for="m-test">Send a test email to</label>
                    <input type="email" id="m-test" name="test_to" class="form-control" required
                        value="<?= e(Auth::user()['email'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <button type="submit" class="btn">Send test</button>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="panel" id="accounts">
    <div class="panel-head">Student accounts</div>
    <div class="panel-body">
        <?php if (Student::loginMode() === Student::LOGIN_OFF): ?>
            <div class="notice notice-warn">Student sign-in is switched off (Settings), so nothing in this box applies until it is on.</div>
        <?php endif; ?>
        <p>With email set up, every student with an email on their account can already sign in with a code and reset a forgotten password themselves.</p>
        <form method="post" action="signin.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="accounts">
            <div class="form-group">
                <label style="display: flex; gap: 8px; align-items: center; font-weight: 600;">
                    <input type="checkbox" name="student_signup" value="1" <?= ($s['student_signup'] ?? '') === '1' ? 'checked' : '' ?>>
                    Students may create their own account
                </label>
                <p class="hint">A "Create an account" link appears on the sign-in page. The student gives a name, email and password, and confirms the email with a code; a roll number starting with S is made for them. Their accounts appear under Students like any other, with no batch.</p>
            </div>
            <div class="row">
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<div class="panel" id="google">
    <div class="panel-head">Sign in with Google</div>
    <div class="panel-body">
        <?php $gHint = Secret::hint(Google::clientSecret()); ?>
        <p>Students sign in with their Google account: an account with the same email is signed in (and joined to Google), a new student gets an account if sign-up is allowed, and otherwise a guest's email is confirmed by Google with no code needed. Only the name and email are asked of Google.</p>
        <details style="margin-bottom: var(--space-3);">
            <summary><strong>Setting it up in Google Cloud Console (once)</strong></summary>
            <ol style="margin-top: var(--space-2);">
                <li>Open console.cloud.google.com, create a project (any name, for example the institute's).</li>
                <li>APIs &amp; Services → OAuth consent screen: choose External, enter the app name, a support email and the website address. Scopes: only email, profile and openid.</li>
                <li>APIs &amp; Services → Credentials → Create credentials → OAuth client ID → Web application.</li>
                <li>Under Authorised redirect URIs add exactly: <code><?= e(Google::redirectUri()) ?></code></li>
                <li>Copy the Client ID and Client secret into the boxes below.</li>
                <li>Back on the consent screen, press Publish app (In production). While it says Testing, only the test users you list can sign in.</li>
            </ol>
            <p class="hint">The redirect address above is this site's own. Open this page on the live site to see the live one; the address on this computer is only for testing here.</p>
        </details>

        <form method="post" action="signin.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="google">
            <?php if (Google::fromCredentials()): ?>
                <div class="notice notice-info">The Client ID and secret are set in the credentials file, so they cannot be changed here.</div>
            <?php else: ?>
                <div class="form-group">
                    <label class="form-label" for="g-id">Client ID</label>
                    <input type="text" id="g-id" name="google_client_id" class="form-control" autocomplete="off"
                        placeholder="1234567890-abc.apps.googleusercontent.com" value="<?= e($s['google_client_id'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="g-secret">Client secret</label>
                    <input type="password" id="g-secret" name="google_client_secret" class="form-control" autocomplete="new-password"
                        placeholder="<?= $gHint ? 'Saved (' . e($gHint) . '). Leave empty to keep it.' : '' ?>">
                    <p class="hint">Stored encrypted and never shown again.</p>
                </div>
                <?php if ($gHint): ?>
                    <label style="display: flex; gap: 8px; align-items: center; margin-bottom: var(--space-3);">
                        <input type="checkbox" name="google_secret_clear" value="1"> Remove the saved secret
                    </label>
                <?php endif; ?>
            <?php endif; ?>
            <div class="form-group">
                <label style="display: flex; gap: 8px; align-items: center; font-weight: 600;">
                    <input type="checkbox" name="google_signin" value="1" <?= ($s['google_signin'] ?? '') === '1' ? 'checked' : '' ?>>
                    Show "Continue with Google" to students
                </label>
            </div>
            <div class="row">
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<div class="panel" id="guest">
    <div class="panel-head">Guest form</div>
    <div class="panel-body">
        <p>A guest sits a test without an account, giving a name and, optionally, a phone and email. Nothing checks those today, so a test limited to a few sittings can be sat again under a made-up number.</p>
        <form method="post" action="signin.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="guest">
            <div class="form-group">
                <label style="display: flex; gap: 8px; align-items: center; font-weight: 600;">
                    <input type="checkbox" name="guest_verify" value="email" <?= ($s['guest_verify'] ?? '') === 'email' ? 'checked' : '' ?>>
                    Guests confirm their email with a code before a test
                </label>
                <p class="hint">The email becomes required on the guest form and the homepage. A guest who uses Continue with Google needs no code. If email stops working, this switches itself off rather than shutting guests out.</p>
            </div>
            <div class="row">
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
