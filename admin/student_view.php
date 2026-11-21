<?php
/**
 * Everything about one account, for staff: the eye button on Students and
 * Users opens it in a window (?part=1 returns the inside only), and the
 * page works on its own without script. Account details, plan and
 * payments, tests, doubts, the devices it is signed in on with their IP,
 * and its recent sign-ins. Staff may sign a device out.
 *
 * Personal data: admin/ only (AGENTS.md), never qbank/.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$part = !empty($_GET['part']) || !empty($_POST['part']);
$s = $id > 0 ? Db::one('SELECT s.*, b.name AS batch_name FROM students s LEFT JOIN batches b ON b.id = s.batch_id WHERE s.id = ? AND s.deleted_at IS NULL', [$id]) : null;
// An admin kept to some branches opens only theirs (lib/Branch.php).
if ($s && !Branch::allows(isset($s['branch_id']) ? (int)$s['branch_id'] : null)) {
    $s = null;
}
if ($s && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // Opening a student's record is logged for the super admin (migration 068).
    StudentRecord::viewed(Auth::user(), (int)$s['id'], 'admin/student_view.php');
}
if (!$s) {
    http_response_code(404);
    if ($part) {
        exit('<p class="hint">That account is no longer here.</p>');
    }
    flash('That account is no longer here.', 'error');
    redirect('admin/students.php');
}

$note = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $by = (string)(Auth::user()['name'] ?? 'Staff');
    if (($_POST['action'] ?? '') === 'device_out') {
        $note = Access::revoke($id, (int)($_POST['device'] ?? 0)) ? 'That device is signed out.' : 'That device was already signed out.';
    } elseif (($_POST['action'] ?? '') === 'devices_all') {
        $n = Access::revokeAll($id);
        $note = $n ? 'Signed out of ' . $n . ($n === 1 ? ' device.' : ' devices.') : 'No device was signed in.';
    }
    if ($note !== null) {
        error_log('Devices of student #' . $id . ' signed out by ' . $by);
    }
    if (!$part) {
        flash((string)$note);
        redirect('admin/student_view.php?id=' . $id);
    }
}

$type = Student::type($s);
$isUser = $type === Student::TYPE_USER;
$devices = Access::devices($id);
$limit = Access::deviceLimit($id);
$plan = Plans::active($id);
$paid = Db::one("SELECT COUNT(*) AS n, COALESCE(SUM(amount_paise), 0) AS total FROM payments WHERE student_id = ? AND status = 'paid'", [$id]) ?? ['n' => 0, 'total' => 0];
$tests = Db::one(
    "SELECT COUNT(*) AS n, AVG(CASE WHEN max_score > 0 THEN score / max_score * 100 END) AS avg_pct,
            MAX(CASE WHEN max_score > 0 THEN score / max_score * 100 END) AS best_pct, MAX(started_at) AS last_at
       FROM quiz_attempts WHERE student_id = ? AND status <> 'in_progress'",
    [$id]
) ?? [];
$openDoubts = (int)Db::value("SELECT COUNT(*) FROM doubts WHERE student_id = ? AND status = 'open'", [$id]);
$logins = [];
try {
    $logins = Db::all('SELECT method, ip_address, user_agent, created_at FROM student_logins WHERE student_id = ? ORDER BY created_at DESC, id DESC LIMIT 10', [$id]);
} catch (PDOException $e) {
}
$method = ['password' => 'Password', 'code' => 'Email code', 'google' => 'Google'];
$source = ['staff' => 'Made by staff', 'self' => 'Signed up', 'google' => 'Signed up with Google', 'import' => 'CSV import'];
$self = 'student_view.php';

ob_start();
?>
<div class="sv">
    <div class="sv-top">
        <span class="sv-av" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string)$s['name'], 0, 1))) ?></span>
        <div class="sv-who">
            <h2><?= e((string)$s['name']) ?></h2>
            <p>
                <span class="pill <?= $isUser ? '' : 'pill-ok' ?>"><?= e(Student::TYPE_LABELS[$type] ?? $type) ?></span>
                <span class="pill <?= (int)$s['is_active'] ? 'pill-ok' : 'pill-warn' ?>"><?= (int)$s['is_active'] ? 'Active' : 'Switched off' ?></span>
                <?php if ($devices): ?><span class="pill"><?= count($devices) ?> <?= count($devices) === 1 ? 'device' : 'devices' ?> signed in</span><?php endif; ?>
            </p>
        </div>
        <a class="btn btn-sm" href="<?= e(url('admin/student_edit.php?id=' . $id)) ?>">Edit</a>
    </div>
    <?php if ($note !== null): ?><div class="notice notice-success" role="status"><?= e($note) ?></div><?php endif; ?>

    <div class="sv-figs">
        <div><b><?= number_format((int)($tests['n'] ?? 0)) ?></b><span>Tests</span></div>
        <div><b><?= $tests['avg_pct'] !== null ? number_format((float)$tests['avg_pct'], 1) . '%' : '—' ?></b><span>Average</span></div>
        <div><b><?= $tests['best_pct'] !== null ? number_format((float)$tests['best_pct'], 1) . '%' : '—' ?></b><span>Best</span></div>
        <div><b><?= e(Plans::money((int)$paid['total'])) ?></b><span>Paid<?= (int)$paid['n'] ? ' (' . (int)$paid['n'] . ')' : '' ?></span></div>
    </div>

    <h3 class="sv-h">Account</h3>
    <dl class="sv-dl">
        <?php if (Student::showsRoll($s)): ?><dt>Roll number</dt><dd><?= e((string)$s['roll_no']) ?></dd><?php endif; ?>
        <dt>Email</dt><dd><?= $s['email'] ? e((string)$s['email']) . ($s['email_verified_at'] ? ' <span class="sv-ok">confirmed</span>' : '') : '—' ?></dd>
        <dt>Mobile</dt><dd><?= $s['phone'] ? e((string)$s['phone']) . ($s['phone_verified_at'] ? ' <span class="sv-ok">confirmed</span>' : '') : '—' ?></dd>
        <?php if ($svBatches = Batch::namesOf((int)$s['id'])): ?><dt>Batches</dt><dd><?= e($svBatches) ?></dd><?php endif; ?>
        <?php if (!empty($s['course'])): ?><dt>Course</dt><dd><?= e((string)$s['course']) ?></dd><?php endif; ?>
        <dt>Made</dt><dd><?= e(fmt_datetime((string)$s['created_at'])) ?> · <?= e($source[(string)$s['signup_source']] ?? (string)$s['signup_source']) ?><?= $s['google_sub'] ? ' · Google joined' : '' ?></dd>
        <dt>Last sign-in</dt><dd><?= $s['last_login_at'] ? e(fmt_datetime((string)$s['last_login_at'])) : 'Never' ?></dd>
        <dt>Last test</dt><dd><?= !empty($tests['last_at']) ? e(fmt_datetime((string)$tests['last_at'])) : '—' ?></dd>
        <dt>Plan</dt><dd><?= $plan ? e((string)$plan['plan_name']) . ' until ' . e(fmt_datetime((string)$plan['ends_at'])) : ($isUser ? 'Free account' : 'Not needed (institute student)') ?></dd>
        <dt>Agreement</dt><dd><?= $s['consent_at'] ? 'Version ' . e((string)$s['consent_version']) . ', ' . e(fmt_datetime((string)$s['consent_at'])) : 'Not given yet' ?></dd>
        <dt>Open doubts</dt><dd><?= $openDoubts && Features::visible('doubts') ? '<a href="' . e(url('admin/doubts.php')) . '">' . $openDoubts . '</a>' : (int)$openDoubts ?></dd>
    </dl>
    <?php $rec = StudentRecord::of((int)$s['id']);
    if (array_filter($rec)): ?>
        <h3 class="sv-h">Details</h3>
        <dl class="sv-dl">
            <?php if ($rec['admission_no']): ?><dt>Admission</dt><dd><?= e((string)$rec['admission_no']) ?><?= $rec['admitted_on'] ? ', ' . e(date('j M Y', (int)strtotime((string)$rec['admitted_on']))) : '' ?></dd><?php endif; ?>
            <?php if ($rec['dob']): ?><dt>Date of birth</dt><dd><?= e(date('j M Y', (int)strtotime((string)$rec['dob']))) ?></dd><?php endif; ?>
            <?php if ($rec['school'] || $rec['class_level']): ?><dt>School</dt><dd><?= e(implode(', ', array_filter([(string)$rec['school'], (string)$rec['class_level']]))) ?></dd><?php endif; ?>
            <?php if ($rec['emergency_phone']): ?><dt>Emergency</dt><dd><?= e(implode(' · ', array_filter([(string)$rec['emergency_name'], (string)$rec['emergency_relation'], (string)$rec['emergency_phone']]))) ?></dd><?php endif; ?>
        </dl>
    <?php endif; ?>

    <div class="sv-hrow">
        <h3 class="sv-h">Signed-in devices <span class="hint"><?= count($devices) ?><?= $limit !== null ? ' of ' . $limit : '' ?></span></h3>
        <?php if ($devices): ?>
            <form method="post" action="<?= e($self) ?>" class="sv-form" data-confirm="Sign this account out of every device? The student signs in again on the next page.">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="action" value="devices_all">
                <?php if ($part): ?><input type="hidden" name="part" value="1"><?php endif; ?>
                <button type="submit" class="btn btn-sm">Sign out everywhere</button>
            </form>
        <?php endif; ?>
    </div>
    <?php if (!$devices): ?>
        <p class="hint">Not signed in on any device now.</p>
    <?php else: ?>
        <ul class="sv-devices">
            <?php foreach ($devices as $d): ?>
                <li>
                    <div>
                        <b><?= e($d['label']) ?></b>
                        <span>IP <strong><?= e((string)($d['last_ip'] ?: $d['ip_address'] ?: 'not known')) ?></strong><?= $d['ip_address'] && $d['last_ip'] && $d['ip_address'] !== $d['last_ip'] ? ' · signed in from ' . e((string)$d['ip_address']) : '' ?></span>
                        <span>Signed in <?= e(fmt_datetime((string)$d['created_at'])) ?><?= isset($method[(string)$d['method']]) ? ' with ' . e(mb_strtolower($method[(string)$d['method']])) : '' ?> · last active <?= e(fmt_datetime((string)$d['last_seen_at'])) ?></span>
                    </div>
                    <form method="post" action="<?= e($self) ?>" class="sv-form" data-confirm="Sign this device out?">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= $id ?>">
                        <input type="hidden" name="action" value="device_out">
                        <input type="hidden" name="device" value="<?= (int)$d['id'] ?>">
                        <?php if ($part): ?><input type="hidden" name="part" value="1"><?php endif; ?>
                        <button type="submit" class="btn btn-sm">Sign out</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <h3 class="sv-h">Recent sign-ins</h3>
    <?php if (!$logins): ?>
        <p class="hint">None recorded in the last <?= (int)Privacy::LOGIN_RECORD_DAYS ?> days.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>When</th><th>Device</th><th>IP</th><th>How</th></tr></thead>
                <tbody>
                    <?php foreach ($logins as $l): ?>
                        <tr>
                            <td style="white-space: nowrap;"><?= e(fmt_datetime((string)$l['created_at'])) ?></td>
                            <td><?= e(Access::deviceLabel((string)$l['user_agent'])) ?></td>
                            <td style="font-family: var(--font-mono);"><?= e((string)$l['ip_address']) ?></td>
                            <td><?= e($method[(string)$l['method']] ?? (string)$l['method']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <p class="sv-links">
        <a href="<?= e(url('admin/attempts.php?q=' . urlencode((string)$s['name']))) ?>">Their tests</a>
        <?php if ($isUser): ?> · <a href="<?= e(url('admin/payments.php')) ?>">Payments</a><?php endif; ?>
    </p>
</div>
<?php
$body = (string)ob_get_clean();
if ($part) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo $body;
    exit;
}

$pageTitle = (string)$s['name'];
$area      = AREA_ADMIN;
$navKey    = $isUser ? 'users' : 'students';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/student-view.css')) ?>">
<p><a class="btn btn-sm" href="<?= e(url($isUser ? 'admin/users.php' : 'admin/students.php')) ?>">&larr; Back to <?= $isUser ? 'users' : 'students' ?></a></p>
<div class="panel"><div class="panel-body"><?= $body ?></div></div>
<script src="<?= e(asset_url('assets/js/student-view.js')) ?>"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
