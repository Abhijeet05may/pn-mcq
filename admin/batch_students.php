<?php

/**
 * Who is in one batch (lib/Batch.php, migration 042): the list, taking
 * students out (they "left" today; the record stays for attendance and
 * fees later), and putting institute students in, by ticking them or by
 * pasting roll numbers. A student may be in several batches.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$batch = Batch::find($id);
if (!$batch) {
    flash('That batch no longer exists.', 'error');
    redirect('admin/batches.php');
}
$self = 'admin/batch_students.php?id=' . $id;
$by = (int)(Auth::user()['id'] ?? 0) ?: null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'add') {
            $n = Batch::add($id, (array)($_POST['ids'] ?? []), $by);
            flash($n === 0 ? 'Nobody new was added.' : $n . ' ' . ($n === 1 ? 'student' : 'students') . ' added to ' . $batch['name'] . '.', $n ? 'success' : 'info');
        } elseif ($action === 'add_rolls') {
            $found = Batch::idsForRolls((string)($_POST['rolls'] ?? ''));
            $n = $found['ids'] ? Batch::add($id, $found['ids'], $by) : 0;
            flash($n . ' ' . ($n === 1 ? 'student' : 'students') . ' added.' . ($found['unknown']
                ? ' Not found: ' . implode(', ', array_slice($found['unknown'], 0, 20)) . (count($found['unknown']) > 20 ? ' and ' . (count($found['unknown']) - 20) . ' more' : '') . '.'
                : ''), $found['unknown'] ? 'warn' : 'success');
        } elseif ($action === 'remove') {
            $n = Batch::remove($id, (array)($_POST['ids'] ?? []));
            flash($n . ' ' . ($n === 1 ? 'student' : 'students') . ' taken out of ' . $batch['name'] . '. Their accounts and results are kept.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($self . (isset($_POST['q']) && $_POST['q'] !== '' ? '&q=' . rawurlencode((string)$_POST['q']) : ''));
}

$members = Batch::members($id);
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
$candidates = Batch::candidates($id, $q, 100);

$pageTitle = $batch['name'];
$area      = AREA_ADMIN;
$navKey    = 'batches';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .bs-grid { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: var(--space-4); align-items: start; }
    @media (max-width: 1000px) { .bs-grid { grid-template-columns: 1fr; } }
    .bs-sub { display: block; font-size: 12px; color: var(--text-muted); }
    .bs-bar { display: flex; gap: var(--space-2); align-items: center; flex-wrap: wrap; padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--border); }
    .bs-list { max-height: 420px; overflow: auto; }
    .bs-find { display: flex; gap: var(--space-2); padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--border); }
    .bs-find input { flex: 1; min-width: 0; }
    .bs-rolls textarea { width: 100%; min-height: 90px; font-family: var(--font-mono); font-size: 13px; }
</style>

<p>
    <a class="btn btn-sm" href="<?= e(url('admin/batches.php')) ?>">← All batches</a>
    <a class="btn btn-sm" href="<?= e(url('admin/batches.php?edit=' . $id)) ?>#batch-form">Edit batch</a>
</p>
<p class="cell-sub" style="margin-top: 0;">
    <?= !empty($batch['category']) ? e((string)$batch['category']) . ' · ' : '' ?><?= !empty($batch['session_label']) ? e((string)$batch['session_label']) . ' · ' : '' ?><?= count($members) ?> <?= count($members) === 1 ? 'student' : 'students' ?><?= $batch['is_active'] ? '' : ' · switched off' ?>
</p>

<div class="bs-grid">
    <div class="panel">
        <div class="panel-head">In this batch</div>
        <?php if (!$members): ?>
            <div class="panel-body"><div class="empty-state"><strong>Nobody yet</strong>Add students on the right.</div></div>
        <?php else: ?>
            <form method="post" action="batch_students.php" id="bs-remove" onsubmit="return confirm('Take the ticked students out of this batch? Their accounts and results are kept.');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remove">
                <input type="hidden" name="id" value="<?= $id ?>">
                <div class="bs-bar">
                    <label class="check-inline"><input type="checkbox" id="bs-all-in"><span>All</span></label>
                    <button type="submit" class="btn btn-sm btn-danger">Take out of the batch</button>
                </div>
                <div class="table-wrap bs-list">
                    <table class="table">
                        <thead><tr><th style="width: 36px;"></th><th>Student</th><th>Joined</th></tr></thead>
                        <tbody>
                        <?php foreach ($members as $m): ?>
                            <tr>
                                <td><input type="checkbox" name="ids[]" value="<?= (int)$m['id'] ?>" class="bs-in" aria-label="<?= e('Select ' . $m['name']) ?>"></td>
                                <td>
                                    <a href="<?= e(url('admin/student_edit.php?id=' . (int)$m['id'])) ?>"><?= e((string)$m['name']) ?></a>
                                    <span class="bs-sub">Roll <?= e((string)$m['roll_no']) ?><?= (int)$m['is_main'] === 1 ? '' : ' · main batch elsewhere' ?><?= $m['is_active'] ? '' : ' · account switched off' ?></span>
                                </td>
                                <td><?= e(date('j M Y', (int)strtotime((string)$m['joined_at']))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </form>
        <?php endif; ?>
    </div>

    <div>
        <div class="panel">
            <div class="panel-head">Add institute students</div>
            <form method="get" action="batch_students.php" class="bs-find">
                <input type="hidden" name="id" value="<?= $id ?>">
                <label class="visually-hidden" for="bs-q">Name or roll number</label>
                <input type="search" id="bs-q" name="q" class="form-control" value="<?= e($q) ?>" placeholder="Name or roll number">
                <button type="submit" class="btn">Find</button>
            </form>
            <?php if (!$candidates): ?>
                <div class="panel-body"><span class="cell-sub"><?= $q !== '' ? 'Nobody matches, or they are in this batch already.' : 'Every institute student is in this batch already.' ?></span></div>
            <?php else: ?>
                <form method="post" action="batch_students.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="q" value="<?= e($q) ?>">
                    <div class="bs-bar">
                        <label class="check-inline"><input type="checkbox" id="bs-all-out"><span>All shown</span></label>
                        <button type="submit" class="btn btn-sm btn-primary">Add to the batch</button>
                    </div>
                    <div class="table-wrap bs-list">
                        <table class="table">
                            <tbody>
                            <?php foreach ($candidates as $c): ?>
                                <tr>
                                    <td style="width: 36px;"><input type="checkbox" name="ids[]" value="<?= (int)$c['id'] ?>" class="bs-out" aria-label="<?= e('Select ' . $c['name']) ?>"></td>
                                    <td><?= e((string)$c['name']) ?><span class="bs-sub">Roll <?= e((string)$c['roll_no']) ?><?= $c['is_active'] ? '' : ' · switched off' ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </form>
                <?php if (count($candidates) >= 100): ?><div class="panel-body"><span class="cell-sub">The first 100 are shown. Search to narrow the list.</span></div><?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="panel bs-rolls">
            <div class="panel-head">Add by roll number</div>
            <div class="panel-body">
                <form method="post" action="batch_students.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_rolls">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <label class="form-label" for="bs-rolls">One per line, or separated by commas</label>
                    <textarea id="bs-rolls" name="rolls" class="form-control" placeholder="PN2027001&#10;PN2027002"></textarea>
                    <p style="margin: var(--space-2) 0 0;"><button type="submit" class="btn">Add these</button></p>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    function tickAll(boxId, cls) {
        var all = document.getElementById(boxId);
        if (!all) return;
        all.addEventListener('change', function () {
            document.querySelectorAll('.' + cls).forEach(function (cb) { cb.checked = all.checked; });
        });
    }
    tickAll('bs-all-in', 'bs-in');
    tickAll('bs-all-out', 'bs-out');
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
