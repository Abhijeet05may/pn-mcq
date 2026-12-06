<?php
/**
 * One teacher user's devices and sign-ins (1.81.0, lib/TutorSession.php),
 * for an admin with people.tutors (1.82.0): each device with its sign-in IP,
 * last IP and last activity, and the latest sign-ins with IP and device.
 * They may sign one device or all of them out; each is a line in Staff activity.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('tutors');

$me = Auth::user();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$t = Tutor::find($id);
if (!$t) {
    flash('That teacher account no longer exists.', 'error');
    redirect('admin/tutors.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'device_out' && TutorSession::signOutDevice($id, (int)($_POST['device'] ?? 0))) {
        StaffAudit::log('tutor.signout', (string)$t['name'], ['tutor' => $id, 'device' => (int)$_POST['device']], $me);
        flash('That device is signed out.');
    } elseif ($action === 'all_out') {
        $n = TutorSession::signOutAll($id);
        StaffAudit::log('tutor.signout', (string)$t['name'], ['tutor' => $id, 'devices' => $n], $me);
        flash($n ? 'Signed out on ' . $n . ' device' . ($n === 1 ? '' : 's') . '.' : 'No device was signed in.');
    }
    redirect('admin/tutor_devices.php?id=' . $id);
}
$devices = TutorSession::devices($id);
$history = TutorSession::history($id, 50);

$pageTitle = 'Devices: ' . (string)$t['name'];
$area      = AREA_ADMIN;
$navKey    = 'tutors';
require __DIR__ . '/../includes/header.php';
?>
<p><a href="tutors.php">← Teacher users</a></p>
<div class="panel">
    <div class="panel-head"><?= e((string)$t['name']) ?> <span class="cell-sub"><?= e((string)$t['email']) ?> · signed in on <?= count($devices) ?> of <?= TutorSession::limit() ?> devices</span></div>
    <div class="panel-body">
        <?php if (!$devices): ?>
            <span class="cell-sub">Not signed in on any device.</span>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Device</th><th>Signed in</th><th>Sign-in IP</th><th>Last active</th><th>Last IP</th><th>How</th><th class="actions"></th></tr></thead>
                    <tbody>
                        <?php foreach ($devices as $d): ?>
                            <tr>
                                <td class="cell-main"><?= e((string)$d['label']) ?></td>
                                <td><?= e(fmt_datetime((string)$d['created_at'])) ?></td>
                                <td><?= e((string)($d['ip_address'] ?: '—')) ?></td>
                                <td><?= e(fmt_datetime((string)$d['last_seen_at'])) ?></td>
                                <td><?= e((string)($d['last_ip'] ?: '—')) ?></td>
                                <td><?= e(TutorSession::methodLabel($d['method'])) ?></td>
                                <td class="actions">
                                    <form method="post" action="tutor_devices.php" class="inline-form">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="device_out"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="device" value="<?= (int)$d['id'] ?>">
                                        <button type="submit" class="btn btn-sm">Sign out</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <form method="post" action="tutor_devices.php" style="margin-top: var(--space-3);" onsubmit="return confirm('Sign this teacher out on every device?');">
                <?= csrf_field() ?><input type="hidden" name="action" value="all_out"><input type="hidden" name="id" value="<?= $id ?>">
                <button type="submit" class="btn btn-sm btn-danger">Sign out on every device</button>
            </form>
        <?php endif; ?>
    </div>
</div>
<div class="panel">
    <div class="panel-head">Sign-ins <span class="cell-sub">latest <?= count($history) ?>, kept <?= (int)Privacy::LOGIN_RECORD_DAYS ?> days</span></div>
    <div class="panel-body">
        <?php if (!$history): ?>
            <span class="cell-sub">None recorded.</span>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>When</th><th>IP address</th><th>Device</th><th>How</th></tr></thead>
                    <tbody>
                        <?php foreach ($history as $h): ?>
                            <tr><td><?= e(fmt_datetime((string)$h['created_at'])) ?></td><td><?= e((string)($h['ip_address'] ?: '—')) ?></td><td><?= e((string)$h['label']) ?></td><td><?= e(TutorSession::methodLabel($h['method'])) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
