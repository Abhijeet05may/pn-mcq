<?php
/**
 * Teachers' leave for the admin (lib/Leave.php, decision F28): approve or
 * refuse each request, then open it to put a substitute on each of the
 * teacher's classes in those days (Timetable::setCover()), or cancel a
 * class with a word for the students. An admin kept to some branches sees
 * the staff of those branches, and staff of none.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('leave');

$me = Auth::user();
$errors = [];
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$leave = $id ? Leave::forAdmin($id) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'decide') {
            $approve = ($_POST['decision'] ?? '') === 'approve';
            Leave::decide($me, $id, $approve, (string)($_POST['note'] ?? ''));
            flash($approve ? 'Approved. Put a substitute on each class below.' : 'Refused. The teacher sees why.');
            redirect($approve ? 'admin/leave.php?id=' . $id : 'admin/leave.php');
        }
        if (!$leave || $leave['status'] !== 'approved') {
            throw new InvalidArgumentException('Approve the leave first.');
        }
        if ($action === 'cover') {
            $n = 0;
            $names = array_column(Leave::substitutes((int)$leave['staff_id']), 'display_name', 'id');
            foreach ((array)($_POST['cover'] ?? []) as $key => $sub) {
                $c = Timetable::byKey((string)$key);
                // Only this leave's classes, still to be taught.
                if (!$c || $c['date'] < $leave['starts_on'] || $c['date'] > $leave['ends_on'] || $c['teacher_id'] !== (int)$leave['staff_id'] || $c['status'] !== 'scheduled') {
                    continue;
                }
                $sub = (int)$sub;
                if ((int)($c['cover_id'] ?? 0) === $sub) {
                    continue;
                }
                if ($sub > 0 && !isset($names[$sub])) {
                    throw new InvalidArgumentException('Choose a teacher you can see.');
                }
                Timetable::setCover((string)$key, $sub ?: null);
                StaffAudit::log('leave.cover', (string)$c['batch_name'] . ', ' . $c['date'] . ' ' . $c['starts_at'],
                    ['note' => $sub ? 'Substitute: ' . $names[$sub] : 'Substitute taken off'], $me);
                $n++;
            }
            flash($n ? "Saved ($n changed). Each substitute sees the class under My classes." : 'Nothing changed.');
            redirect('admin/leave.php?id=' . $id);
        }
        if ($action === 'cancel') {
            $key = (string)($_POST['key'] ?? '');
            $c = Timetable::byKey($key);
            if (!$c || $c['teacher_id'] !== (int)$leave['staff_id'] || $c['date'] < $leave['starts_on'] || $c['date'] > $leave['ends_on']) {
                throw new InvalidArgumentException('That class is not in this leave.');
            }
            Timetable::adminCancel((int)$me['id'], $key, (string)($_POST['note'] ?? ''));
            flash('Class cancelled. The students see it, with your word, in their timetable.');
            redirect('admin/leave.php?id=' . $id);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        $leave = $id ? Leave::forAdmin($id) : null;
    }
}

$pageTitle = $leave ? 'Leave: ' . $leave['staff_name'] : 'Leave';
$area      = AREA_ADMIN;
$navKey    = 'leave';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($leave): $classes = $leave['status'] === 'approved' ? Leave::classes($leave) : [];
    $subs = Leave::substitutes((int)$leave['staff_id']); ?>
    <p><a href="<?= e(url('admin/leave.php')) ?>">← Leave</a></p>
    <div class="panel">
        <div class="panel-head"><?= e((string)$leave['staff_name']) ?> · <?= e(Leave::when($leave)) ?></div>
        <div class="panel-body">
            <p style="margin-top: 0;"><?= e(Leave::KINDS[$leave['kind']] ?? '') ?> leave, <?= e(Leave::length($leave)) ?>. <?= e((string)$leave['reason']) ?></p>
            <p class="cell-sub" style="margin-bottom: 0;"><?= e(Leave::STATUS[$leave['status']] ?? '') ?><?= $leave['decided_by'] ? ' by ' . e((string)$leave['decided_by']) : '' ?><?= $leave['decision_note'] ? ': ' . e((string)$leave['decision_note']) : '' ?></p>
            <?php if ($leave['status'] === 'pending'): ?>
                <form method="post" action="leave.php" style="display: flex; gap: 6px; flex-wrap: wrap; margin-top: 12px;">
                    <?= csrf_field() ?><input type="hidden" name="action" value="decide"><input type="hidden" name="id" value="<?= (int)$leave['id'] ?>">
                    <input type="text" name="note" class="form-control" maxlength="255" placeholder="Word for the teacher" style="max-width: 280px;" aria-label="Word for the teacher">
                    <button type="submit" name="decision" value="approve" class="btn btn-primary">Approve</button>
                    <button type="submit" name="decision" value="reject" class="btn btn-danger">Refuse</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($leave['status'] === 'approved'): ?>
        <div class="panel">
            <div class="panel-head">Their classes in these days</div>
            <?php if (!$classes): ?>
                <div class="panel-body"><span class="cell-sub">No class in the timetable names them in these days.</span></div>
            <?php else: ?>
                <form method="post" action="leave.php">
                    <?= csrf_field() ?><input type="hidden" name="action" value="cover"><input type="hidden" name="id" value="<?= (int)$leave['id'] ?>">
                    <div class="table-wrap">
                        <table class="table">
                            <thead><tr><th>Class</th><th>Batch</th><th>Substitute</th><th class="actions"></th></tr></thead>
                            <tbody>
                            <?php foreach ($classes as $c): ?>
                                <tr>
                                    <td class="cell-main"><?= e(date('D j M', (int)strtotime($c['date']))) ?>, <?= e(Timetable::time($c['starts_at'])) ?>
                                        <span class="cell-sub" style="display: block;"><?= e((string)($c['subject_name'] ?? '')) ?></span></td>
                                    <td><?= e((string)$c['batch_name']) ?></td>
                                    <td>
                                        <?php if ($c['status'] === 'scheduled'): ?>
                                            <select name="cover[<?= e($c['key']) ?>]" class="form-control" style="max-width: 240px;" aria-label="Substitute for <?= e($c['date'] . ' ' . $c['starts_at']) ?>">
                                                <option value="0">No substitute</option>
                                                <?php foreach ($subs as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($c['cover_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= e((string)$t['display_name']) ?></option><?php endforeach; ?>
                                            </select>
                                        <?php else: ?>
                                            <span class="pill<?= $c['status'] === 'done' ? ' pill-ok' : ' pill-danger' ?>"><?= e(Timetable::STATUS[$c['status']]) ?></span>
                                            <?= $c['cover_name'] ? '<span class="cell-sub"> by ' . e((string)$c['cover_name']) . '</span>' : '' ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="actions">
                                        <?php if ($c['status'] === 'scheduled'): ?>
                                            <details class="tt-mark"><summary class="btn btn-sm">Cancel class</summary>
                                                <div style="margin-top: 6px; display: flex; gap: 6px;">
                                                    <input type="text" name="note" form="cancel-<?= e(md5($c['key'])) ?>" class="form-control" maxlength="500" placeholder="Word for the students" aria-label="Why it is cancelled">
                                                    <button type="submit" form="cancel-<?= e(md5($c['key'])) ?>" class="btn btn-sm btn-danger">Cancel</button>
                                                </div>
                                            </details>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="panel-body"><button type="submit" class="btn btn-primary">Save substitutes</button>
                        <span class="cell-sub">A substitute sees the class under My classes, marks it and takes its attendance.</span></div>
                </form>
                <?php foreach ($classes as $c): if ($c['status'] !== 'scheduled') { continue; } ?>
                    <form method="post" action="leave.php" id="cancel-<?= e(md5($c['key'])) ?>" hidden>
                        <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$leave['id'] ?>">
                        <input type="hidden" name="key" value="<?= e($c['key']) ?>">
                    </form>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

<?php else: $rows = Leave::list(); ?>
    <div class="panel">
        <div class="panel-head">Leave asked for</div>
        <?php if (!$rows): ?>
            <div class="panel-body"><span class="cell-sub">None yet. Teachers ask for leave from their own panel.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Teacher</th><th>Days</th><th>Kind</th><th>Reason</th><th>Answer</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $l): ?>
                        <tr>
                            <td class="cell-main"><a href="<?= e(url('admin/leave.php?id=' . (int)$l['id'])) ?>"><?= e((string)$l['staff_name']) ?></a></td>
                            <td><?= e(Leave::when($l)) ?><span class="cell-sub" style="display: block;"><?= e(Leave::length($l)) ?></span></td>
                            <td><?= e(Leave::KINDS[$l['kind']] ?? '') ?></td>
                            <td><?= e(mb_strimwidth((string)$l['reason'], 0, 120, '…')) ?></td>
                            <td><span class="pill<?= match ($l['status']) { 'approved' => ' pill-ok', 'rejected' => ' pill-danger', 'pending' => ' pill-warn', default => '' } ?>"><?= e(Leave::STATUS[$l['status']] ?? '') ?></span>
                                <?php if ($l['status'] === 'pending'): ?> <a class="cell-sub" href="<?= e(url('admin/leave.php?id=' . (int)$l['id'])) ?>">Decide</a>
                                <?php elseif ($l['status'] === 'approved' && $l['ends_on'] >= date('Y-m-d')): ?> <a class="cell-sub" href="<?= e(url('admin/leave.php?id=' . (int)$l['id'])) ?>">Substitutes</a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<style>
    .tt-mark { display: inline-block; text-align: left; }
    .tt-mark summary { list-style: none; cursor: pointer; }
    .tt-mark summary::-webkit-details-marker { display: none; }
</style>
<?php require __DIR__ . '/../includes/footer.php'; ?>
