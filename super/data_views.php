<?php
/**
 * Who opened a student's record (lib/StudentRecord.php, migration 068): each
 * time a staff member opened a student's page, window or paper, newest
 * first, with filters. Super admin only; lines older than
 * Privacy::DATA_VIEW_MONTHS are deleted by Retention.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

$f = [
    'q'     => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80),
    'staff' => max(0, (int)($_GET['staff'] ?? 0)),
    'from'  => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : '',
    'to'    => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : '',
];
$page = max(1, (int)($_GET['page'] ?? 1));
$per = 50;
$log = StudentRecord::views($f, $page, $per);
$pages = max(1, (int)ceil($log['total'] / $per));
$people = Db::all('SELECT id, display_name, role FROM admin_users WHERE role IN (?, ?, ?, ?) ORDER BY display_name', [ROLE_SUPER, ROLE_ADMIN, ROLE_EDITOR, ROLE_TEACHER]);
$here = static function (array $change = []) use ($f): string {
    $q = array_filter($change + $f, static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return 'data_views.php' . ($q ? '?' . http_build_query($q) : '');
};

$pageTitle = 'Who opened records';
$area      = AREA_SUPER;
$navKey    = 'super-data-views';
require __DIR__ . '/../includes/header.php';
?>
<div class="panel">
    <form method="get" action="data_views.php" class="panel-body field-row" style="align-items: flex-end;">
        <div class="form-group grow-2"><label class="form-label" for="dv-q">Student</label>
            <input type="search" id="dv-q" name="q" class="form-control" value="<?= e($f['q']) ?>" placeholder="Name, roll or admission number"></div>
        <div class="form-group"><label class="form-label" for="dv-staff">Staff</label>
            <select id="dv-staff" name="staff" class="form-control"><option value="0">Everyone</option>
                <?php foreach ($people as $p): ?><option value="<?= (int)$p['id'] ?>" <?= $f['staff'] === (int)$p['id'] ? 'selected' : '' ?>><?= e((string)$p['display_name']) ?> (<?= e(StaffLogin::roleLabel((string)$p['role'])) ?>)</option><?php endforeach; ?>
            </select></div>
        <div class="form-group"><label class="form-label" for="dv-from">From</label><input type="date" id="dv-from" name="from" class="form-control" value="<?= e($f['from']) ?>"></div>
        <div class="form-group"><label class="form-label" for="dv-to">To</label><input type="date" id="dv-to" name="to" class="form-control" value="<?= e($f['to']) ?>"></div>
        <div class="form-group"><button type="submit" class="btn">Show</button></div>
    </form>
</div>

<div class="panel">
    <div class="panel-head"><?= number_format($log['total']) ?> opening<?= $log['total'] === 1 ? '' : 's' ?> <span class="cell-sub">kept <?= Privacy::DATA_VIEW_MONTHS ?> months; one line per person, student and page in <?= StudentRecord::VIEW_GAP_MIN ?> minutes</span></div>
    <?php if (!$log['rows']): ?>
        <div class="panel-body"><span class="cell-sub">Nothing here yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>When</th><th>Staff</th><th>Student</th><th>Opened</th><th>From</th></tr></thead>
                <tbody>
                <?php foreach ($log['rows'] as $r): ?>
                    <tr>
                        <td><?= e(fmt_datetime((string)$r['viewed_at'])) ?></td>
                        <td><?= e((string)($r['staff_name'] ?? 'A former staff member')) ?><span class="cell-sub" style="display: block;"><?= e(StaffLogin::roleLabel((string)($r['staff_role'] ?? ''))) ?></span></td>
                        <td><?= e((string)$r['student_name']) ?><span class="cell-sub" style="display: block;"><?= e((string)$r['roll_no']) ?></span></td>
                        <td><?= e(StudentRecord::PAGES[$r['page']] ?? (string)$r['page']) ?></td>
                        <td class="cell-sub"><?= e((string)($r['ip_address'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
            <div class="panel-body" style="display: flex; gap: 6px;">
                <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= e($here(['page' => $page - 1])) ?>">← Newer</a><?php endif; ?>
                <span class="cell-sub" style="align-self: center;">Page <?= $page ?> of <?= $pages ?></span>
                <?php if ($page < $pages): ?><a class="btn btn-sm" href="<?= e($here(['page' => $page + 1])) ?>">Older →</a><?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
