<?php
/**
 * Staff activity (lib/StaffAudit.php): every change staff made to who may
 * open what, newest first, with filters. Super admin only; never deleted
 * by a schedule. More kinds of line (fees, results) will join as they come.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

$f = [
    'action' => isset(StaffAudit::ACTIONS[$_GET['action'] ?? '']) ? (string)$_GET['action'] : '',
    'staff'  => max(0, (int)($_GET['staff'] ?? 0)),
    'from'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : '',
    'to'     => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : '',
];
$page = max(1, (int)($_GET['page'] ?? 1));
$log = StaffAudit::list($f, $page);
$pages = max(1, (int)ceil($log['total'] / StaffAudit::PER_PAGE));
$people = StaffAudit::people();

/** This page's address with some query values changed. */
$here = static function (array $change = []) use ($f): string {
    $q = array_filter($change + $f, static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return 'staff_activity.php' . ($q ? '?' . http_build_query($q) : '');
};

$pageTitle = 'Staff activity';
$area      = AREA_SUPER;
$navKey    = 'super-staff-activity';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .sa-filters { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: flex-end; padding: var(--space-4) var(--space-5); border-bottom: 1px solid var(--border); }
    .sa-filters .form-group { margin: 0; }
    .sa-filters .form-label { font-size: 12px; margin-bottom: 4px; }
    .sa-filters .form-control { width: auto; min-width: 140px; }
    .sa-sub { display: block; font-size: 12px; color: var(--text-muted); }
    .sa-table td:first-child { white-space: nowrap; }
    .sa-lines { margin: 0; padding-left: 18px; font-size: 13px; color: var(--text-secondary); }
    .sa-empty { padding: var(--space-6) var(--space-5); text-align: center; color: var(--text-muted); }
</style>

<div class="ui-head">
    <div>
        <h1>Staff activity</h1>
        <p>Every change staff made to what editors and admins may open (Control access). Kept until you decide otherwise; nothing here is deleted on a schedule.</p>
    </div>
    <div class="ui-head-actions"><a class="ui-btn ui-btn-sm" href="<?= e(url('admin/control_access.php')) ?>">Control access</a></div>
</div>

<div class="panel">
    <form method="get" action="staff_activity.php" class="sa-filters">
        <div class="form-group"><label class="form-label" for="f-action">What</label>
            <select id="f-action" name="action" class="form-control">
                <option value="">Everything</option>
                <?php foreach (StaffAudit::ACTIONS as $ak => $al): ?>
                    <option value="<?= e($ak) ?>"<?= $f['action'] === $ak ? ' selected' : '' ?>><?= e($al) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group"><label class="form-label" for="f-staff">By</label>
            <select id="f-staff" name="staff" class="form-control">
                <option value="">Anyone</option>
                <?php foreach ($people as $pp): ?>
                    <option value="<?= (int)$pp['staff_id'] ?>"<?= $f['staff'] === (int)$pp['staff_id'] ? ' selected' : '' ?>><?= e((string)$pp['name']) ?> (<?= (int)$pp['n'] ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group"><label class="form-label" for="f-from">From</label><input type="date" id="f-from" name="from" class="form-control" value="<?= e($f['from']) ?>"></div>
        <div class="form-group"><label class="form-label" for="f-to">To</label><input type="date" id="f-to" name="to" class="form-control" value="<?= e($f['to']) ?>"></div>
        <button type="submit" class="btn">Show</button>
        <?php if ($f['action'] !== '' || $f['staff'] || $f['from'] !== '' || $f['to'] !== ''): ?>
            <a class="btn" href="staff_activity.php">Clear</a>
        <?php endif; ?>
    </form>

    <?php if (!$log['rows']): ?>
        <div class="sa-empty">Nothing here yet.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table sa-table">
                <thead><tr><th>When</th><th>Who</th><th>What</th><th>Changes</th></tr></thead>
                <tbody>
                <?php foreach ($log['rows'] as $r): ?>
                    <tr>
                        <td><?= e(date('d M Y', (int)strtotime((string)$r['created_at']))) ?><span class="sa-sub"><?= e(date('h:i A', (int)strtotime((string)$r['created_at']))) ?></span></td>
                        <td><?= e((string)($r['staff_name'] ?: 'Someone')) ?><?php if ($r['ip_address'] !== ''): ?><span class="sa-sub"><?= e((string)$r['ip_address']) ?></span><?php endif; ?></td>
                        <td><?= e(StaffAudit::ACTIONS[$r['action']] ?? (string)$r['action']) ?><span class="sa-sub"><?= e((string)$r['target']) ?></span></td>
                        <td>
                            <?php if ($lines = StaffAudit::describe($r)): ?>
                                <ul class="sa-lines"><?php foreach ($lines as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
                            <?php endif; ?>
                        </td>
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
                <span class="pager-count">Page <?= $page ?> of <?= $pages ?> · <?= number_format($log['total']) ?> <?= $log['total'] === 1 ? 'change' : 'changes' ?></span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
