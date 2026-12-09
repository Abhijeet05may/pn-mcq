<?php

/**
 * Super admin: the state of the install at a glance.
 *
 * What a super admin needs first: is the site open, did anything go
 * wrong (the health check: backups, errors, email, payments, files that
 * must not stay on a live server), what is waiting for someone, how busy
 * the site is today, who on the staff signs in, and who is locked out.
 * Everything here reads; the changes are unlocking a staff account and
 * clearing failed sign-ins.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (($_POST['action'] ?? '') === 'unlock') {
        if (StaffLogin::unlock((int)($_POST['id'] ?? 0), Auth::user() ?? [])) {
            flash('Unlocked. They can sign in now.', 'success');
        }
    }
    if (($_POST['action'] ?? '') === 'clear_locks') {
        foreach (Db::all('SELECT id FROM admin_users WHERE locked_until > NOW()') as $lockedRow) {
            StaffLogin::unlock((int)$lockedRow['id'], Auth::user() ?? []);
        }
        $n = Db::run('DELETE FROM login_attempts')->rowCount();
        flash($n === 0
            ? 'There were no failed sign-ins to clear.'
            : 'Cleared ' . $n . ' failed sign-in' . ($n === 1 ? '' : 's') . '. Anyone who was locked out can try again now.');
    }
    redirect('super/index.php');
}

/** "1.4 MB" from a byte count. */
function human_bytes(float $bytes): string
{
    $units = ['bytes', 'KB', 'MB', 'GB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }
    return ($i === 0 ? (string)(int)$bytes : number_format($bytes, 1)) . ' ' . $units[$i];
}

/** "3 hours ago", "2 days ago". */
function ago(int $ts): string
{
    $s = max(0, time() - $ts);
    return match (true) {
        $s < 90      => 'just now',
        $s < 3600    => round($s / 60) . ' min ago',
        $s < 86400   => ($h = (int)round($s / 3600)) . ($h === 1 ? ' hour ago' : ' hours ago'),
        default      => ($d = (int)round($s / 86400)) . ($d === 1 ? ' day ago' : ' days ago'),
    };
}

/** A query that may meet a table an older copy lacks: 0, not an error page. */
$count = static function (string $sql, array $p = []): int {
    try {
        return (int)Db::value($sql, $p);
    } catch (PDOException $e) {
        return 0;
    }
};

// ---- storage -------------------------------------------------------------------------
$dbBytes = (float)Db::value('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
$uploadBytes = 0.0;
$uploadFiles = 0;
foreach (['questions', 'solutions', 'options', 'passages', 'branding', 'posters', 'blog'] as $sub) {
    foreach (glob(UPLOAD_DIR . '/' . $sub . '/*') ?: [] as $file) {
        if (is_file($file) && basename($file) !== 'index.html') {
            $uploadBytes += (float)filesize($file);
            $uploadFiles++;
        }
    }
}
$logBytes = APP_LOG !== null && is_file(APP_LOG) ? (float)filesize(APP_LOG) : 0.0;

// Errors written to the log in the last day: read from its last part only.
$errors24 = 0;
$lastError = null;
if (APP_LOG !== null && is_file(APP_LOG) && ($fh = @fopen(APP_LOG, 'rb'))) {
    $size = (int)filesize(APP_LOG);
    fseek($fh, max(0, $size - 262144));
    $tail = (string)stream_get_contents($fh);
    fclose($fh);
    $since = time() - 86400;
    foreach (preg_split('/\R/', $tail) ?: [] as $line) {
        if (preg_match('/^\[(\d{2}-\w{3}-\d{4} \d{2}:\d{2}:\d{2})[^\]]*\]\s*(.*)$/', $line, $m)) {
            $ts = strtotime($m[1]);
            if ($ts !== false && $ts >= $since) {
                $errors24++;
                $lastError = [$ts, mb_substr($m[2], 0, 160)];
            }
        }
    }
}

// ---- settings and state --------------------------------------------------------------
$maintenance = get_setting('maintenance_mode') === '1';
$installedAt = (string)get_setting('installed_at');
$installedVersion = (string)get_setting('installed_version');
$lastDownload = get_setting('last_backup_at');
$copies = [];
try {
    $copies = Backup::files();
} catch (Throwable $e) {
    $copies = [];
}
$lastCopy = $copies[0]['at'] ?? null;
$lastBackupTs = max($lastCopy ?? 0, $lastDownload ? (int)strtotime((string)$lastDownload) : 0) ?: null;
$mail = ['queued' => 0, 'failed' => 0, 'sent24' => 0, 'lastRun' => null, 'lastError' => null];
try {
    $mail = Notify::status();
} catch (Throwable $e) {
}
$mailCfg = Mailer::config();
$isLive = APP_ENV === 'production';

// ---- the health check ----------------------------------------------------------------
// Each: [state ok|warn|bad, title, what it says, link, link text]
$checks = [];
$checks[] = $maintenance
    ? ['warn', 'Site closed', 'Maintenance mode is on: students and other staff see "come back later".', 'super/app.php#maintenance', 'Switch it off']
    : ['ok', 'Site open', 'Students can sign in and take tests.', null, null];
if (SiteProfile::needsSetup()) {
    $checks[] = ['warn', 'Site profile not set', 'Tell the site what kind of institute it is for; it sets up the subjects and courses.', 'super/setup.php', 'Open Site profile'];
}
if ($lastBackupTs === null) {
    $checks[] = ['bad', 'No backup yet', 'Neither a nightly copy nor a download. Take one now.', 'super/backup.php', 'Back up'];
} elseif (time() - $lastBackupTs > 3 * 86400) {
    $checks[] = ['warn', 'Backup is old', 'The newest backup is from ' . ago($lastBackupTs) . '. Check the nightly job, or download one.', 'super/backup.php', 'Back up'];
} else {
    $checks[] = ['ok', 'Backed up', 'Newest backup ' . ago($lastBackupTs) . ($copies ? ', ' . count($copies) . ' nightly ' . (count($copies) === 1 ? 'copy' : 'copies') . ' kept' : '') . '.', 'super/backup.php', 'Backups'];
}
if (APP_LOG === null) {
    $checks[] = ['warn', 'Error log not writable', 'Errors go to the server\'s own log, which you may not be able to read.', null, null];
} elseif ($errors24 > 0) {
    $checks[] = [$errors24 > 20 ? 'bad' : 'warn', $errors24 . ($errors24 === 1 ? ' error' : ' errors') . ' in the last day', 'Latest: ' . ($lastError ? ago($lastError[0]) . ', "' . $lastError[1] . '"' : ''), 'super/logs.php', 'Open the log'];
} else {
    $checks[] = ['ok', 'No errors in the last day', 'The error log is ' . human_bytes($logBytes) . '.', 'super/logs.php', 'Error log'];
}
if (!Mailer::configured()) {
    $checks[] = ['bad', 'Email not set up', 'Sign-in codes, results and receipts cannot be sent.', 'super/signin.php', 'Set up email'];
} elseif ($mailCfg['driver'] === 'file') {
    $checks[] = [$isLive ? 'bad' : 'ok', 'Email kept on this computer', 'Mail is written to logs/mail-outbox, not sent' . ($isLive ? '. Set up a mail server.' : ', as on any development copy.'), 'super/signin.php', 'Email settings'];
} elseif ($mail['failed'] > 0) {
    $checks[] = ['warn', $mail['failed'] . ' emails failed this week', (string)($mail['lastError'] ?? ''), 'super/signin.php', 'Email settings'];
} else {
    $checks[] = ['ok', 'Email working', number_format($mail['sent24']) . ' sent in the last day.', 'super/signin.php', 'Email settings'];
}
$lastRun = $mail['lastRun'] ? (int)strtotime((string)$mail['lastRun']) : null;
if ($mail['queued'] > 0 && ($lastRun === null || time() - $lastRun > 1800)) {
    $checks[] = ['warn', 'Emails waiting', number_format($mail['queued']) . ' queued and the mail job ' . ($lastRun ? 'last ran ' . ago($lastRun) : 'has never run') . '. Check the cron job for cron/mail.php.', 'super/mail_log.php', 'Email log'];
}
if (!Notify::canLink()) {
    $checks[] = ['warn', 'Site address not saved', 'Emails sent by the scheduled job carry no links until it is.', 'super/signin.php', 'Save it'];
}
if (Payments::ready()) {
    $checks[] = Payments::mode() === 'live'
        ? ['ok', 'Payments live', Payments::GATEWAYS[Payments::gateway()] . ' takes real payments.', 'admin/payment_settings.php', 'Payment settings']
        : [$isLive ? 'warn' : 'ok', 'Payments in test mode', 'No real money is taken. Switch to live before selling plans.', 'admin/payment_settings.php', 'Payment settings'];
} elseif (Plans::all(true)) {
    $checks[] = ['warn', 'Plans on sale, payment off', 'Students see plans but cannot pay online; only redeem codes work.', 'admin/payment_settings.php', 'Set up payment'];
}
$leftovers = array_values(array_filter(['install.php', 'pn_db_update.php', 'pn_check.php', 'pn_server_check.php', 'tools'], static fn(string $f): bool => file_exists(APP_ROOT . '/' . $f)));
if ($leftovers && $isLive) {
    $checks[] = ['bad', 'Files to delete from the server', implode(', ', $leftovers) . ': setup and test files must not stay on a live site.', null, null];
}
if (!extension_loaded('zip') || !extension_loaded('dom')) {
    $checks[] = ['bad', 'Word import unavailable', 'PHP lacks zip or dom; bulk upload will not work. Ask the host to enable them.', null, null];
}
$order = ['bad' => 0, 'warn' => 1, 'ok' => 2];
usort($checks, static fn($a, $b) => $order[$a[0]] <=> $order[$b[0]]);
$problems = count(array_filter($checks, static fn($c) => $c[0] !== 'ok'));

// ---- today ---------------------------------------------------------------------------
$testsToday = $count("SELECT COUNT(*) FROM quiz_attempts WHERE status <> 'in_progress' AND submitted_at >= CURDATE()");
$liveNow = $count("SELECT COUNT(*) FROM quiz_attempts WHERE status = 'in_progress' AND deadline_at > NOW()");
$newUsersToday = $count('SELECT COUNT(*) FROM students s WHERE ' . Student::typeSql(Student::TYPE_USER) . ' AND s.deleted_at IS NULL AND s.created_at >= CURDATE()');
$active7 = $count("SELECT COUNT(DISTINCT COALESCE(CONCAT('s', student_id), CONCAT('g', RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', ''), 10)), student_name))
                     FROM quiz_attempts WHERE started_at >= CURDATE() - INTERVAL 6 DAY");
$month = ['income' => 0, 'payers' => 0];
try {
    $month = Revenue::summary(date('Y-m-01'), date('Y-m-d'));
} catch (Throwable $e) {
}

// Tests finished on each of the last 14 days.
$days = [];
for ($i = 13; $i >= 0; $i--) {
    $days[date('Y-m-d', strtotime("-$i days"))] = 0;
}
try {
    foreach (Db::all("SELECT DATE(submitted_at) AS d, COUNT(*) AS n FROM quiz_attempts
                       WHERE status <> 'in_progress' AND submitted_at >= CURDATE() - INTERVAL 13 DAY GROUP BY DATE(submitted_at)") as $r) {
        if (isset($days[(string)$r['d']])) {
            $days[(string)$r['d']] = (int)$r['n'];
        }
    }
} catch (PDOException $e) {
}
$maxDay = max($days ?: [0]);
$topDay = $maxDay <= 0 ? 1 : (int)(10 ** floor(log10($maxDay)) * (int)ceil($maxDay / 10 ** floor(log10($maxDay))));

// ---- waiting for someone -------------------------------------------------------------
$waiting = [
    ['Doubts to answer', $count("SELECT COUNT(*) FROM doubts WHERE status = 'open'"), 'admin/doubts.php'],
    ['Question reports', $count("SELECT COUNT(*) FROM question_reports WHERE status = 'open'"), 'qbank/question_reports.php'],
    ['New messages', $count("SELECT COUNT(*) FROM contact_messages WHERE status = 'new'"), 'admin/messages.php'],
    ['Group tests to send', $count("SELECT COUNT(*) FROM group_tests WHERE made_by = 'staff' AND status = 'draft'"), 'admin/group_tests.php'],
    ['Emails failed this week', (int)$mail['failed'], 'super/mail_log.php?status=failed'],
];

// ---- people --------------------------------------------------------------------------
$staff = Db::all("SELECT display_name, username, role, last_login_at FROM admin_users WHERE is_active = 1
                   ORDER BY FIELD(role, 'editor', 'teacher', 'admin', 'superadmin') DESC, last_login_at IS NULL, last_login_at DESC LIMIT 12");
// Super admins first, then admins, teachers and editors. Listed backwards with DESC, so a role
// not named here (FIELD gives 0) goes last instead of first.
// The colour of each role's initial in the staff list.
$roleKind = ['superadmin' => 'indigo', 'admin' => 'blue', 'editor' => 'orange', 'teacher' => 'teal'];
$failed = Db::all(
    'SELECT username, ip_address, COUNT(*) AS tries, MAX(attempted_at) AS last_try
       FROM login_attempts
      WHERE attempted_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
      GROUP BY username, ip_address
      ORDER BY last_try DESC
      LIMIT 20'
);
try {
    $staffDay = StaffLogin::lastDay();
} catch (PDOException $e) {
    // An older copy before migration 039.
    $staffDay = ['ok' => 0, 'failed' => 0, 'fail_ips' => 0, 'locked' => []];
}
$counts = [
    'Questions' => $count('SELECT COUNT(*) FROM questions WHERE ' . Question::bankSql()),
    'Chapters'  => $count('SELECT COUNT(*) FROM chapters'),
    'Students and users' => $count('SELECT COUNT(*) FROM students WHERE deleted_at IS NULL'),
    'Tests sat' => $count('SELECT COUNT(*) FROM quiz_attempts'),
];

$me = (string)(Auth::user()['name'] ?? '');
$hour = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

$pageTitle = 'Super admin';
$area      = AREA_SUPER;
$navKey    = 'super-home';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/charts.css')) ?>">
<?php // For the kind colours (the k- classes) the three staff dashboards share. ?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/admin-dashboard.css')) ?>">
<script>
document.documentElement.classList.add('rc-js');
setTimeout(function () { document.querySelectorAll('.rc-anim').forEach(function (c) { c.classList.add('is-in'); }); }, 4000);
</script>
<style>
    .sa-hero { display: flex; align-items: center; gap: var(--space-4); flex-wrap: wrap; padding: var(--space-5); margin-bottom: var(--space-4); border: 1px solid var(--border); border-radius: 16px; background: linear-gradient(115deg, var(--kind-indigo-soft) 0%, var(--kind-violet-soft) 50%, var(--kind-pink-soft) 100%); box-shadow: var(--shadow-sm); }
    .sa-hero h2 { margin: 0; font-size: 22px; }
    .sa-hero p { margin: 4px 0 0; color: var(--text-secondary); font-size: 14px; }
    .sa-hero .grow { flex: 1; min-width: 240px; }
    .sa-chips { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-top: var(--space-3); }
    .sa-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: var(--radius-pill); border: 1px solid var(--border); background: var(--surface-raised); font-size: 12px; color: var(--text-secondary); }

    /* The four figures: a pale ground and an icon in the tile's kind colour (k- class). */
    .sa-tile { background-image: linear-gradient(160deg, var(--k-soft) 10%, var(--surface-raised) 90%); }
    .sa-tile .sub { color: var(--text-secondary); }
    .sa-tile .lbl { display: flex; align-items: center; gap: 10px; color: var(--text-secondary); font-weight: 500; }
    .sa-tile-ico { flex: none; display: grid; place-items: center; width: 32px; height: 32px; border-radius: 9px; background: var(--k); color: var(--surface-raised); }
    .sa-tile .val { margin-top: 8px; }
    .sa-chip i { width: 8px; height: 8px; border-radius: 50%; background: var(--text-faint); }
    .sa-chip.is-ok i { background: var(--state-success); }
    .sa-chip.is-warn i { background: var(--state-warning); }
    .sa-chip.is-bad i { background: var(--state-danger); }
    .sa-actions { display: flex; gap: var(--space-2); flex-wrap: wrap; }

    .sa-grid { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: var(--space-4); margin-bottom: var(--space-4); align-items: start; }
    @media (max-width: 1100px) { .sa-grid { grid-template-columns: minmax(0, 1fr); } }
    .sa-grid > .panel, .sa-col > .panel { margin: 0; }
    .sa-col { display: grid; gap: var(--space-4); }

    .sa-head { display: flex; align-items: center; justify-content: space-between; gap: var(--space-2); padding: var(--space-4) var(--space-4) var(--space-3); }
    .sa-head h3 { margin: 0; font-size: 15px; }
    .sa-head .hint { margin: 0; }

    .sa-checks { list-style: none; margin: 0; padding: 0 var(--space-4) var(--space-3); display: grid; gap: 2px; }
    .sa-check { display: grid; grid-template-columns: 28px minmax(0, 1fr) auto; gap: var(--space-3); align-items: center; padding: var(--space-2) var(--space-2); border-radius: var(--radius); }
    .sa-check:hover { background: var(--surface-sunken); }
    .sa-dot { display: grid; place-items: center; width: 26px; height: 26px; border-radius: 50%; font-size: 14px; font-weight: 700; color: var(--text-on-accent); }
    .sa-check.is-ok .sa-dot { background: var(--state-success); }
    .sa-check.is-warn .sa-dot { background: var(--state-warning); }
    .sa-check.is-bad .sa-dot { background: var(--state-danger); }
    .sa-check b { display: block; font-size: 14px; color: var(--text-primary); font-weight: 600; }
    .sa-check span.t { display: block; font-size: 13px; color: var(--text-muted); line-height: 1.4; overflow-wrap: anywhere; }

    .sa-wait { list-style: none; margin: 0; padding: 0 var(--space-4) var(--space-4); display: grid; gap: 6px; }
    .sa-wait a { display: flex; justify-content: space-between; align-items: center; gap: var(--space-2); padding: 10px 12px; border: 1px solid var(--border); border-radius: var(--radius); color: var(--text-secondary); text-decoration: none; font-size: 14px; }
    .sa-wait a:hover { border-color: var(--accent); color: var(--text-primary); }
    .sa-wait b { min-width: 28px; text-align: center; padding: 1px 8px; border-radius: var(--radius-pill); background: var(--surface-sunken); color: var(--text-muted); font-size: 13px; }
    .sa-wait a.is-on b { background: var(--state-warning-soft); color: var(--state-warning); }
    .sa-clear { margin: 0 var(--space-4) var(--space-4); font-size: 13px; color: var(--state-success); }

    .sa-staff { list-style: none; margin: 0; padding: 0 var(--space-4) var(--space-4); display: grid; gap: 4px; }
    .sa-staff li { display: grid; grid-template-columns: 34px minmax(0, 1fr) auto; gap: var(--space-3); align-items: center; padding: 6px 4px; }
    .sa-av { display: grid; place-items: center; width: 32px; height: 32px; border-radius: 50%; background: var(--k-soft, var(--accent-soft)); color: var(--k, var(--accent)); font-weight: 700; font-size: 13px; }
    .sa-staff b { display: block; font-size: 14px; color: var(--text-primary); font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .sa-staff small { font-size: 12px; color: var(--text-muted); }
    .sa-staff .when { font-size: 12px; color: var(--text-muted); text-align: right; white-space: nowrap; }

    .sa-store { padding: 0 var(--space-4) var(--space-4); display: grid; gap: var(--space-3); }
    .sa-store-row { display: grid; grid-template-columns: 110px minmax(0, 1fr) 80px; gap: var(--space-3); align-items: center; font-size: 13px; color: var(--text-secondary); }
    .sa-store-row b { text-align: right; color: var(--text-primary); font-weight: 600; font-variant-numeric: tabular-nums; }
    .sa-store-row .rb-track { height: 10px; }

    .sa-links { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: var(--space-2); padding: 0 var(--space-4) var(--space-4); }
    .sa-links a { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border: 1px solid var(--border); border-radius: var(--radius); color: var(--text-secondary); text-decoration: none; font-size: 14px; background: var(--surface-raised); }
    .sa-links a:hover { border-color: var(--k, var(--accent)); color: var(--text-primary); }
    .sa-links-ico { flex: 0 0 auto; display: grid; place-items: center; width: 30px; height: 30px; border-radius: 50%; background: var(--k-soft, var(--accent-soft)); color: var(--k, var(--accent)); }

    .sa-sys { margin: 0 var(--space-4) var(--space-4); }

    .sa-staffday { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: var(--space-2); padding: 0 var(--space-4) var(--space-3); }
    .sa-staffday a { display: block; padding: 10px 12px; border: 1px solid var(--border); border-radius: var(--radius); text-decoration: none; color: var(--text-muted); font-size: 12px; }
    .sa-staffday a:hover { border-color: var(--accent); }
    .sa-staffday b { display: block; font-size: 20px; color: var(--text-primary); font-variant-numeric: tabular-nums; }
    .sa-staffday a.is-bad { border-color: var(--state-danger); }
    .sa-staffday a.is-bad b { color: var(--state-danger); }
    .sa-sys summary { cursor: pointer; font-size: 13px; color: var(--text-secondary); padding: var(--space-2) 0; }
</style>

<div class="sa-hero">
    <div class="grow">
        <h2><?= e($greet) ?><?= $me !== '' ? ', ' . e($me) : '' ?></h2>
        <p><?= e(brand_name()) ?> · version <?= e(APP_VERSION) ?> · <?= $isLive ? 'Live site' : 'Local copy' ?><?= $installedAt ? ' · installed ' . e(date('j M Y', (int)strtotime($installedAt))) . ($installedVersion !== '' ? ' (' . e($installedVersion) . ')' : '') : '' ?></p>
        <div class="sa-chips">
            <span class="sa-chip <?= $maintenance ? 'is-warn' : 'is-ok' ?>"><i></i><?= $maintenance ? 'Closed for maintenance' : 'Site open' ?></span>
            <span class="sa-chip <?= $problems ? 'is-warn' : 'is-ok' ?>"><i></i><?= $problems ? $problems . ($problems === 1 ? ' thing to check' : ' things to check') : 'All checks pass' ?></span>
            <?php if ($liveNow): ?><span class="sa-chip is-ok"><i></i><?= $liveNow ?> <?= $liveNow === 1 ? 'test' : 'tests' ?> being sat now</span><?php endif; ?>
        </div>
    </div>
    <div class="sa-actions">
        <a class="btn" href="<?= e(url('')) ?>" target="_blank" rel="noopener">View the site</a>
        <a class="btn" href="<?= e(url('super/backup.php')) ?>">Back up</a>
        <a class="btn btn-primary" href="<?= e(url('super/revenue.php')) ?>">Revenue</a>
    </div>
</div>

<div class="rp-tiles">
    <div class="rp-tile sa-tile k-violet"><div class="lbl"><span class="sa-tile-ico"><?= nav_icon('attempts') ?></span>Tests finished today</div><div class="val" data-count="<?= $testsToday ?>"><?= number_format($testsToday) ?></div><div class="sub"><?= number_format($active7) ?> students active this week</div></div>
    <div class="rp-tile sa-tile k-blue"><div class="lbl"><span class="sa-tile-ico"><?= nav_icon('users') ?></span>New users today</div><div class="val" data-count="<?= $newUsersToday ?>"><?= number_format($newUsersToday) ?></div><div class="sub">By sign-up or Google</div></div>
    <div class="rp-tile sa-tile k-indigo"><div class="lbl"><span class="sa-tile-ico"><?= nav_icon('super-revenue') ?></span>Income this month</div><div class="val" data-count="<?= number_format($month['income'] / 100, 2, '.', '') ?>" data-dec="<?= $month['income'] % 100 === 0 ? 0 : 2 ?>" data-prefix="₹"><?= e(Plans::money((int)$month['income'])) ?></div><div class="sub"><?= number_format((int)$month['payers']) ?> paying <?= (int)$month['payers'] === 1 ? 'user' : 'users' ?></div></div>
    <div class="rp-tile sa-tile k-teal"><div class="lbl"><span class="sa-tile-ico"><?= nav_icon('super-backup') ?></span>Database</div><div class="val"><?= e(human_bytes($dbBytes)) ?></div><div class="sub"><?= number_format($uploadFiles) ?> pictures, <?= e(human_bytes($uploadBytes)) ?></div></div>
</div>

<div class="sa-grid">
    <div class="panel">
        <div class="sa-head"><h3>Health check</h3><p class="hint"><?= $problems ? $problems . ' to look at' : 'Everything looks right' ?></p></div>
        <ul class="sa-checks">
            <?php foreach ($checks as [$state, $title, $text, $link, $linkText]): ?>
                <li class="sa-check is-<?= e($state) ?>">
                    <span class="sa-dot" aria-hidden="true"><?= $state === 'ok' ? '✓' : '!' ?></span>
                    <span><b><?= e($title) ?><span class="visually-hidden"> (<?= $state === 'ok' ? 'fine' : ($state === 'warn' ? 'worth checking' : 'needs fixing') ?>)</span></b><span class="t"><?= e($text) ?></span></span>
                    <?php if ($link): ?><a class="btn btn-sm" href="<?= e(url($link)) ?>"><?= e($linkText) ?></a><?php else: ?><span></span><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>

    <div class="sa-col">
        <div class="panel">
            <div class="sa-head"><h3>Waiting for someone</h3></div>
            <?php $anyWaiting = array_sum(array_column($waiting, 1)) > 0; ?>
            <ul class="sa-wait">
                <?php foreach ($waiting as [$label, $n, $link]): ?>
                    <li><a class="<?= $n > 0 ? 'is-on' : '' ?>" href="<?= e(url($link)) ?>"><span><?= e($label) ?></span><b><?= number_format($n) ?></b></a></li>
                <?php endforeach; ?>
            </ul>
            <?php if (!$anyWaiting): ?><p class="sa-clear">Nothing waiting. All caught up.</p><?php endif; ?>
        </div>

        <div class="panel rc-anim">
            <div class="sa-head"><h3>Tests finished, last 14 days</h3><p class="hint"><?= number_format(array_sum($days)) ?> in all</p></div>
            <div class="rp-chart-body" style="padding-top: 0;">
                <div class="rc-plot" style="height: 120px;">
                    <div class="rc-grid" aria-hidden="true"><?php foreach (fmod($topDay, 2) == 0 ? [0, $topDay / 2, $topDay] : [0, $topDay] as $tk): ?><span style="bottom: <?= $tk / $topDay * 100 ?>%;"><em><?= number_format($tk) ?></em></span><?php endforeach; ?></div>
                    <div class="rc-cols" role="list" aria-label="Tests finished each day">
                        <?php $i = 0; foreach ($days as $d => $n): ?>
                            <div class="rc-col" role="listitem" tabindex="0" style="--i: <?= $i++ ?>;" data-v="<?= e(number_format($n) . ($n === 1 ? ' test' : ' tests')) ?>" data-l="<?= e(date('D j M', strtotime($d))) ?>" aria-label="<?= e(date('D j M', strtotime($d)) . ': ' . $n . ' tests') ?>"><i class="<?= $n === 0 ? 'is-zero' : '' ?>" style="height: <?= $n / $topDay * 100 ?>%;"></i></div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="rc-x" aria-hidden="true"><?php $keys = array_keys($days); foreach ([0, 7, 13] as $k): ?><span style="left: <?= ($k + .5) / 14 * 100 ?>%;"><?= e(date('j M', strtotime($keys[$k]))) ?></span><?php endforeach; ?></div>
            </div>
        </div>
    </div>
</div>

<div class="sa-grid">
    <div class="panel">
        <div class="sa-head"><h3>Staff</h3><a class="btn btn-sm" href="<?= e(url('super/admins.php')) ?>">Manage</a></div>
        <ul class="sa-staff">
            <?php foreach ($staff as $s): $name = (string)($s['display_name'] ?: $s['username']); ?>
                <li>
                    <span class="sa-av k-<?= e($roleKind[$s['role']] ?? 'indigo') ?>" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($name, 0, 1))) ?></span>
                    <span><b><?= e($name) ?></b><small><?= e(StaffLogin::roleLabel((string)$s['role'])) ?> · <?= e((string)$s['username']) ?></small></span>
                    <span class="when"><?= $s['last_login_at'] ? 'Signed in ' . e(ago((int)strtotime((string)$s['last_login_at']))) : 'Never signed in' ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>

    <div class="sa-col">
        <div class="panel rc-anim">
            <div class="sa-head"><h3>Storage</h3></div>
            <?php $maxB = max($dbBytes, $uploadBytes, $logBytes, 1); ?>
            <div class="sa-store">
                <?php foreach ([['Database', $dbBytes], ['Pictures', $uploadBytes], ['Error log', $logBytes]] as $i => [$l, $b]): ?>
                    <div class="sa-store-row"><span><?= e($l) ?></span><span class="rb-track" style="--i: <?= $i ?>;"><i style="width: <?= max(0.5, $b / $maxB * 100) ?>%;"></i></span><b><?= e(human_bytes($b)) ?></b></div>
                <?php endforeach; ?>
            </div>
            <details class="sa-sys">
                <summary>System details</summary>
                <div class="table-wrap">
                    <table class="table">
                        <tbody>
                            <tr><td>App version</td><td class="num"><?= e(APP_VERSION) ?></td></tr>
                            <?php if ($installedAt): ?><tr><td>Installed</td><td class="num"><?= e(fmt_datetime($installedAt)) ?><?= $installedVersion !== '' ? ', version ' . e($installedVersion) : '' ?></td></tr><?php endif; ?>
                            <?php foreach ($counts as $label => $n): ?><tr><td><?= e($label) ?></td><td class="num"><?= number_format($n) ?></td></tr><?php endforeach; ?>
                            <tr><td>Last backup downloaded</td><td class="num"><?= $lastDownload ? e(fmt_datetime($lastDownload)) : 'Never' ?></td></tr>
                            <tr><td>Mode</td><td class="num"><?= e(APP_ENV) ?></td></tr>
                            <tr><td>PHP</td><td class="num"><?= e(PHP_VERSION) ?></td></tr>
                            <tr><td>Database server</td><td class="num"><?= e((string)Db::value('SELECT VERSION()')) ?></td></tr>
                            <tr><td>Largest upload PHP accepts</td><td class="num"><?= e((string)ini_get('upload_max_filesize')) ?> per file, <?= e((string)ini_get('post_max_size')) ?> per request</td></tr>
                            <tr><td>Word import (zip, dom)</td><td class="num"><?= extension_loaded('zip') && extension_loaded('dom') ? 'Available' : 'Missing — bulk upload will not work' ?></td></tr>
                            <tr><td>Error log file</td><td class="num"><?= APP_LOG !== null ? 'logs/app-error.log' : 'Not writable — errors go to the server\'s own log' ?></td></tr>
                            <tr><td>Email</td><td class="num"><?= e(ucfirst((string)$mailCfg['driver'])) ?><?= $lastRun ? ', mail job ran ' . e(ago($lastRun)) : '' ?></td></tr>
                        </tbody>
                    </table>
                </div>
            </details>
        </div>

        <div class="panel">
            <div class="sa-head"><h3>Staff sign-ins, last 24 hours</h3><a class="btn btn-sm" href="<?= e(url('super/staff_logins.php')) ?>">Staff security</a></div>
            <div class="sa-staffday">
                <a href="<?= e(url('super/staff_logins.php')) ?>"><b><?= number_format($staffDay['ok']) ?></b><span>Sign-ins</span></a>
                <a class="<?= $staffDay['failed'] ? 'is-bad' : '' ?>" href="<?= e(url('super/staff_logins.php')) ?>"><b><?= number_format($staffDay['failed']) ?></b><span>Failed tries<?= $staffDay['fail_ips'] ? ', ' . $staffDay['fail_ips'] . ' ' . ($staffDay['fail_ips'] === 1 ? 'IP' : 'IPs') : '' ?></span></a>
                <a class="<?= $staffDay['locked'] ? 'is-bad' : '' ?>" href="<?= e(url('super/staff_logins.php')) ?>"><b><?= count($staffDay['locked']) ?></b><span>Locked now</span></a>
            </div>
            <?php if ($staffDay['locked']): ?>
                <ul class="sa-staff">
                    <?php foreach ($staffDay['locked'] as $lk): $lkName = (string)($lk['display_name'] ?: $lk['username']); ?>
                        <li>
                            <span class="sa-av" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($lkName, 0, 1))) ?></span>
                            <span><b><?= e($lkName) ?></b><small>Locked until <?= e(date('h:i A', (int)strtotime((string)$lk['locked_until']))) ?></small></span>
                            <form method="post" action="index.php"><?= csrf_field() ?><input type="hidden" name="action" value="unlock"><input type="hidden" name="id" value="<?= (int)$lk['id'] ?>"><button type="submit" class="btn btn-sm">Unlock</button></form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (!$failed): ?>
                <p class="sa-clear">No failed sign-ins in the last 30 minutes.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Username tried</th><th>From</th><th class="num">Tries</th><th>Last try</th></tr></thead>
                        <tbody>
                            <?php foreach ($failed as $row): ?>
                                <tr><td><?= e($row['username']) ?></td><td><?= e($row['ip_address']) ?></td><td class="num"><?= (int)$row['tries'] ?></td><td><?= e(fmt_datetime($row['last_try'])) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="panel-body">
                    <form method="post" action="index.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="clear_locks">
                        <button type="submit" class="btn">Clear these and let them try again</button>
                        <p class="hint">Five wrong passwords lock a sign-in for thirty minutes. Use this when a colleague has locked themselves out.</p>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="panel">
    <div class="sa-head"><h3>Super admin tools</h3></div>
    <div class="sa-links">
        <?php foreach ([
            'super-app' => ['App details and logo', 'super/app.php', 'indigo'], 'super-signin' => ['Sign-in and email', 'super/signin.php', 'pink'],
            'super-admins' => ['Admins', 'super/admins.php', 'blue'], 'super-staff-logins' => ['Staff security', 'super/staff_logins.php', 'violet'],
            'super-mail-log' => ['Email log', 'super/mail_log.php', 'pink'],
            'super-setup' => ['Site profile', 'super/setup.php', 'indigo'],
            'super-courses' => ['Courses', 'admin/courses.php', 'teal'], 'super-subjects' => ['Subjects', 'admin/subjects.php', 'teal'], 'super-staff-activity' => ['Staff activity', 'super/staff_activity.php', 'blue'],
            'super-ai' => ['AI helpers', 'super/ai.php', 'violet'], 'super-revenue' => ['Revenue', 'super/revenue.php', 'indigo'],
            'super-logs' => ['Error log', 'super/logs.php', 'orange'], 'super-backup' => ['Backup', 'super/backup.php', 'orange'],
        ] as $key => [$label, $path, $kind]): ?>
            <a class="k-<?= e($kind) ?>" href="<?= e(url($path)) ?>"><span class="sa-links-ico"><?= nav_icon($key) ?></span><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
</div>

<div class="rc-tip" id="rc-tip" role="status" hidden></div>
<script src="<?= e(asset_url('assets/js/report-charts.js')) ?>"></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
