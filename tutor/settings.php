<?php
/**
 * A teacher user's Settings (1.81.0): the emails they get, the devices they
 * are signed in on with each one's IP (sign one out, or every other one),
 * their recent sign-ins with IP and device (lib/TutorSession.php), and their
 * data: a copy of what is kept, and deleting the account (type DELETE). The
 * old My account page sends here.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$id = (int)$tutor['id'];
$email = (string)$tutor['email'];
$error = null;

if (($_GET['download'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="my-teacher-account.json"');
    header('Cache-Control: private, no-store');
    echo json_encode(Tutor::export($id), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'emails') {
        // Receipts are essential and always go; the reminder before access ends may be stopped.
        empty($_POST['tutor_access']) ? Notify::stop($email, 'tutor_access') : Notify::resume($email, 'tutor_access');
        flash('Email settings saved.', 'success');
        redirect('tutor/settings.php#emails');
    }
    if ($action === 'device_out') {
        flash(TutorSession::signOutDevice($id, (int)($_POST['device'] ?? 0)) ? 'That device is signed out.' : 'That device was already signed out.', 'success');
        redirect('tutor/settings.php#devices');
    }
    if ($action === 'others_out') {
        $n = TutorSession::signOutOthers($id);
        flash($n ? 'Signed out on ' . $n . ' other device' . ($n === 1 ? '' : 's') . '.' : 'No other device was signed in.', 'success');
        redirect('tutor/settings.php#devices');
    }
    if ($action === 'delete') {
        if (trim((string)($_POST['confirm'] ?? '')) === 'DELETE') {
            Tutor::deleteSelf($id);
            session_regenerate_id(true);
            flash('Your teacher account is deleted.');
            redirect('tutor/login.php');
        }
        $error = 'Type DELETE in capitals to delete your account.';
    }
}
$devices = TutorSession::devices($id);
$history = TutorSession::history($id, 20);
$limit = TutorSession::limit();
$remind = !Notify::stopped($email, 'tutor_access');

tutor_open('Settings', $tutor, 'settings');
?>
<h1 style="margin: 0;">Settings</h1>
<?php /* Rows (1.83.1): devices beside emails, sign-ins beside your data, the delete strip under both; one column on a phone. */ ?>
<div class="ts-grid">
<section class="s-card ts-devices-card" id="devices">
    <div class="th-card-head"><div class="s-label">Signed-in devices · <?= count($devices) ?> of <?= $limit ?></div></div>
    <p class="th-note" style="margin: 0 0 10px;">Your account can be signed in on <?= $limit ?> device<?= $limit === 1 ? '' : 's' ?> at a time. Signing in on another one asks which to sign out. A device unused for <?= TutorSession::IDLE_DAYS ?> days frees its place by itself.</p>
    <?php if (!$devices): ?>
        <p class="th-empty">No device is listed.</p>
    <?php else: ?>
        <ul class="ts-devices">
            <?php foreach ($devices as $d): ?>
                <li class="<?= $d['this'] ? 'this' : '' ?>">
                    <span class="th-ico"><?= tutor_icon(preg_match('/iPhone|Android phone/', (string)$d['label']) ? 'phone' : 'computer') ?></span>
                    <div>
                        <span class="ts-head"><b><?= e((string)$d['label']) ?></b><?= $d['this'] ? '<span class="ts-this">This device</span>' : '' ?></span>
                        <span>Signed in <?= e(fmt_datetime((string)$d['created_at'])) ?> from IP <b><?= e((string)($d['ip_address'] ?: 'not known')) ?></b> · <?= e(TutorSession::methodLabel($d['method'])) ?></span>
                        <span>Last active <?= e(fmt_datetime((string)$d['last_seen_at'])) ?><?= $d['last_ip'] && $d['last_ip'] !== $d['ip_address'] ? ' from IP <b>' . e((string)$d['last_ip']) . '</b>' : '' ?></span>
                    </div>
                    <?php if (!$d['this']): ?>
                        <form method="post" action="<?= e(url('tutor/settings.php')) ?>#devices">
                            <?= csrf_field() ?><input type="hidden" name="action" value="device_out"><input type="hidden" name="device" value="<?= (int)$d['id'] ?>">
                            <button type="submit" class="s-btn quiet sm">Sign out</button>
                        </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if (count($devices) > 1): ?>
            <form method="post" action="<?= e(url('tutor/settings.php')) ?>#devices" style="margin-top: 12px;">
                <?= csrf_field() ?><input type="hidden" name="action" value="others_out">
                <button type="submit" class="s-btn quiet sm">Sign out all other devices</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="s-card ts-emails-card" id="emails">
    <div class="s-label">Emails</div>
    <form method="post" action="<?= e(url('tutor/settings.php')) ?>#emails" style="margin-top: 8px;">
        <?= csrf_field() ?><input type="hidden" name="action" value="emails">
        <label class="ts-check"><input type="checkbox" name="tutor_access" value="1" <?= $remind ? 'checked' : '' ?>> <span>Remind me before my access ends, and when it has</span></label>
        <p class="s-small s-muted" style="margin: 0 0 12px;">Sign-in codes and receipts for what you buy always come. Emails go to <b><?= e($email) ?></b>.</p>
        <button type="submit" class="s-btn sm">Save</button>
    </form>
</section>

<section class="s-card ts-signins-card" id="sign-ins">
    <div class="th-card-head"><div class="s-label">Recent sign-ins</div></div>
    <p class="th-note" style="margin: 0 0 10px;">Each sign-in to your teacher account, with the IP address and device it came from. Not you? Sign the device out above and contact the institute.</p>
    <?php if (!$history): ?>
        <p class="th-empty">None yet.</p>
    <?php else: ?>
        <div class="ts-table-wrap">
            <table class="ts-table">
                <thead><tr><th scope="col">When</th><th scope="col">IP address</th><th scope="col">Device</th><th scope="col">How</th></tr></thead>
                <tbody>
                    <?php foreach ($history as $h): ?>
                        <tr><td><?= e(fmt_datetime((string)$h['created_at'])) ?></td><td><?= e((string)($h['ip_address'] ?: '–')) ?></td><td><?= e((string)$h['label']) ?></td><td><?= e(TutorSession::methodLabel($h['method'])) ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <p class="s-small s-muted" style="margin: 10px 0 0;">Sign-ins are kept for <?= (int)Privacy::LOGIN_RECORD_DAYS ?> days.</p>
</section>

<section class="s-card ts-data-card" id="data">
    <div class="s-label">Your data</div>
    <ul class="t-list" style="margin-top: 8px;">
        <li><span>Name</span><b><?= e((string)$tutor['name']) ?></b></li>
        <li><span>Email</span><b><?= e($email) ?></b></li>
        <?php if ($tutor['phone']): ?><li><span>Mobile</span><b><?= e((string)$tutor['phone']) ?></b></li><?php endif; ?>
        <li><span>Since</span><b><?= e(date('j M Y', (int)strtotime((string)$tutor['created_at']))) ?></b></li>
    </ul>
    <a class="s-btn quiet sm" href="<?= e(url('tutor/settings.php?download=1')) ?>" style="margin-top: 12px;"><?= tutor_icon('download') ?> Download what is kept about me</a>
</section>

<section class="s-card ts-delete-card" id="delete">
    <div class="ts-delete-text">
        <div class="s-label">Delete my teacher account</div>
        <p class="s-small" style="margin: 4px 0 0;">Your account, logo, papers and sign-in records are deleted at once. A student account with the same email is not touched.</p>
        <?php if ($error): ?><div class="notice notice-error" role="alert" style="margin-top: 8px;"><?= e($error) ?></div><?php endif; ?>
    </div>
    <form method="post" action="<?= e(url('tutor/settings.php')) ?>#delete" class="ts-delete-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete">
        <input type="text" name="confirm" class="s-input" placeholder="Type DELETE" aria-label="Type DELETE to confirm">
        <button type="submit" class="s-btn danger">Delete my account</button>
    </form>
</section>
</div>
<?php tutor_close(); ?>
