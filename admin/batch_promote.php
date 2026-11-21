<?php
/**
 * A new year: move a batch's students on to the next batch (Phase 11.3,
 * migration 070, lib/Batch.php). Choose the batch they are in, the batch
 * they go to (or make it here), tick the students (every one by default) and
 * whether to switch the old batch off. Their history in the old batch stays;
 * fees are not moved. An admin kept to some branches moves within them.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$me = Auth::user();
$errors = [];
$batches = Db::all('SELECT b.id, b.name, b.is_active, b.category, b.session_label FROM batches b WHERE 1=1' . Branch::andIn('b') . ' ORDER BY b.is_active DESC, b.name');
$active = array_values(array_filter($batches, static fn($b) => (int)$b['is_active'] === 1));
$fromId = (int)($_GET['from'] ?? $_POST['from'] ?? ($active[0]['id'] ?? 0));
$from = null;
foreach ($active as $b) {
    if ((int)$b['id'] === $fromId) {
        $from = $b;
    }
}
$new = ['name' => '', 'session_label' => '', 'starts_on' => '', 'ends_on' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $from) {
    csrf_check();
    try {
        $toId = (int)($_POST['to'] ?? 0);
        if ($toId === -1) {
            // A new batch made here, on the same course and branch as the old one.
            $new = array_merge($new, array_intersect_key($_POST, $new));
            $fromRow = Batch::find((int)$from['id']);
            $in = $new + ['category' => (string)($from['category'] ?? ''), 'is_active' => 1];
            if (Branch::ready() && Branch::on() && isset($fromRow['branch_id'])) {
                $in['branch_id'] = (int)$fromRow['branch_id'];
            }
            $toId = Batch::save($in);
        }
        $n = Batch::promote($me, (int)$from['id'], $toId, array_map('intval', (array)($_POST['s'] ?? [])), !empty($_POST['close_old']));
        flash($n . ' student' . ($n === 1 ? '' : 's') . ' moved on. Put the new batch\'s teachers, timetable and fee structure in place next.');
        redirect('admin/batch_students.php?id=' . $toId);
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$members = $from ? Batch::members((int)$from['id']) : [];
$history = Batch::promotions();

$pageTitle = 'Move students on';
$area      = AREA_ADMIN;
$navKey    = 'batch-promote';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if (!$active): ?>
    <div class="panel"><div class="panel-body"><span class="cell-sub">No batch to move students from. Make one under Batches.</span></div></div>
<?php else: ?>
    <form method="get" action="batch_promote.php" class="panel"><div class="panel-body field-row" style="align-items: flex-end;">
        <div class="form-group"><label class="form-label" for="bp-from">Move students of</label>
            <select id="bp-from" name="from" class="form-control" onchange="this.form.submit()">
                <?php foreach ($active as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $fromId === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
            </select></div>
        <noscript><div class="form-group"><button type="submit" class="btn">Show</button></div></noscript>
    </div></form>

    <?php if ($from): ?>
        <form method="post" action="batch_promote.php?from=<?= (int)$from['id'] ?>" class="panel">
            <div class="panel-head">From <?= e((string)$from['name']) ?> to…</div>
            <div class="panel-body">
                <?= csrf_field() ?><input type="hidden" name="from" value="<?= (int)$from['id'] ?>">
                <div class="field-row">
                    <div class="form-group grow-2"><label class="form-label" for="bp-to">The batch they go to</label>
                        <select id="bp-to" name="to" class="form-control">
                            <option value="-1">A new batch (fill in below)</option>
                            <?php foreach ($active as $b): if ((int)$b['id'] === (int)$from['id']) continue; ?><option value="<?= (int)$b['id'] ?>" <?= (int)($_POST['to'] ?? 0) === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                        </select></div>
                </div>
                <fieldset style="border: 1px solid var(--border); border-radius: var(--radius); padding: 8px 12px; margin: 0 0 12px;">
                    <legend class="cell-sub">A new batch</legend>
                    <div class="field-row">
                        <div class="form-group grow-2"><label class="form-label" for="bp-name">Name</label>
                            <input type="text" id="bp-name" name="name" class="form-control" maxlength="80" value="<?= e((string)$new['name']) ?>" placeholder="<?= e((string)$from['name']) ?> 2027-28"></div>
                        <div class="form-group"><label class="form-label" for="bp-sess">Session</label>
                            <input type="text" id="bp-sess" name="session_label" class="form-control" maxlength="40" value="<?= e((string)$new['session_label']) ?>" placeholder="2027-28"></div>
                        <div class="form-group"><label class="form-label" for="bp-start">Starts</label><input type="date" id="bp-start" name="starts_on" class="form-control" value="<?= e((string)$new['starts_on']) ?>"></div>
                        <div class="form-group"><label class="form-label" for="bp-end">Ends</label><input type="date" id="bp-end" name="ends_on" class="form-control" value="<?= e((string)$new['ends_on']) ?>"></div>
                    </div>
                    <span class="cell-sub">On the same course<?= Branch::on() ? ' and branch' : '' ?> as <?= e((string)$from['name']) ?>.</span>
                </fieldset>
                <?php if (!$members): ?>
                    <span class="cell-sub">No students in this batch now.</span>
                <?php else: ?>
                    <p class="cell-sub" style="margin-top: 0;">Tick the students to move, or leave all unticked to move everyone (<?= count($members) ?>). Those not moved stay in <?= e((string)$from['name']) ?>.</p>
                    <div style="display: flex; gap: 4px 14px; flex-wrap: wrap; max-height: 260px; overflow: auto; border: 1px solid var(--border); border-radius: var(--radius); padding: 8px;">
                        <?php foreach ($members as $m): ?>
                            <label class="check-inline"><input type="checkbox" name="s[]" value="<?= (int)$m['id'] ?>"> <span><?= e((string)$m['name']) ?> <span class="cell-sub"><?= e((string)$m['roll_no']) ?></span></span></label>
                        <?php endforeach; ?>
                    </div>
                    <label class="check-inline" style="margin-top: 10px;"><input type="checkbox" name="close_old" value="1"> <span>Switch <?= e((string)$from['name']) ?> off afterwards (only when everyone has moved)</span></label>
                    <p class="cell-sub">Attendance, marks, fees and report cards of the old batch stay as they are. Fees are not moved: apply the new batch's fee structure under Fees.</p>
                    <button type="submit" class="btn btn-primary" onclick="return confirm('Move these students on now?');">Move students on</button>
                <?php endif; ?>
            </div>
        </form>
    <?php endif; ?>
<?php endif; ?>

<?php if ($history): ?>
    <div class="panel">
        <div class="panel-head">Moves made</div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>When</th><th>From</th><th>To</th><th>Students</th><th>By</th></tr></thead>
                <tbody>
                <?php foreach ($history as $h): ?>
                    <tr>
                        <td><?= e(fmt_datetime((string)$h['created_at'])) ?></td>
                        <td><?= e((string)$h['from_name']) ?><?= (int)$h['closed_old'] ? ' <span class="pill">switched off</span>' : '' ?></td>
                        <td><?= e((string)$h['to_name']) ?></td>
                        <td><?= (int)$h['students'] ?></td>
                        <td class="cell-sub"><?= e((string)($h['done_name'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
