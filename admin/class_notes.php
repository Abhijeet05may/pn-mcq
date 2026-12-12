<?php
/**
 * Class notes across the institute (lib/ClassNotes.php, migration 099): what
 * teachers left on their classes, newest first, by batch. Teachers write them
 * (teacher/classes.php) and students see them at once, with no review; here an
 * admin reads them and removes one with a reason (Staff activity keeps it). An
 * admin kept to some branches sees their batches only. A tab of Timetable.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('timetable');
Features::guard('class_notes');

$error = null;
$removeId = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $removeId = (int)($_POST['id'] ?? 0);
    try {
        ClassNotes::remove(Auth::user(), $removeId, (string)($_POST['reason'] ?? ''));
        flash('Notes removed. The students no longer see them.');
        redirect('admin/class_notes.php' . (($q = http_build_query(array_filter(['batch' => (int)($_POST['batch'] ?? 0), 'page' => (int)($_POST['page'] ?? 0)]))) !== '' ? '?' . $q : ''));
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

$batchId = (int)($_GET['batch'] ?? $_POST['batch'] ?? 0);
$page = max(1, (int)($_GET['page'] ?? $_POST['page'] ?? 1));
$list = ClassNotes::adminList($batchId, $page);
$pages = max(1, (int)ceil($list['total'] / ClassNotes::PER_PAGE));
$batches = ClassNotes::ready() ? Db::all('SELECT b.id, b.name FROM batches b WHERE b.id IN (SELECT batch_id FROM class_notes)' . Branch::andIn('b') . ' ORDER BY b.name') : [];
$link = static fn(array $q): string => url('admin/class_notes.php' . (($s = http_build_query(array_filter($q + ['batch' => $batchId]))) !== '' ? '?' . $s : ''));

$pageTitle = 'Class notes';
$area      = AREA_ADMIN;
$navKey    = 'class-notes';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if ($error && !$removeId): ?><div class="notice notice-error"><?= e($error) ?></div><?php endif; ?>

<?php if ($batches): ?>
    <form method="get" action="class_notes.php" class="toolbar" style="margin-bottom: 12px; display: flex; gap: 8px; align-items: center;">
        <label class="cell-sub" for="f-batch">Batch</label>
        <select id="f-batch" name="batch" class="form-control" style="max-width: 280px;" onchange="this.form.submit()">
            <option value="0">Every batch</option>
            <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $batchId === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn btn-sm">Show</button></noscript>
    </form>
<?php endif; ?>

<div class="panel">
    <div class="panel-head"><?= (int)$list['total'] ?> class<?= $list['total'] === 1 ? '' : 'es' ?> with notes</div>
    <?php if (!$list['rows']): ?>
        <div class="panel-body"><span class="cell-sub">No notes yet. After a class, its teacher adds them from My classes in the teacher panel; the batch's students see them on their Classes page.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Class</th><th>Teacher</th><th>Notes</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($list['rows'] as $n): ?>
                    <tr>
                        <td class="cell-main"><?= e((string)$n['batch_name']) ?>
                            <span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([date('D j M Y', (int)strtotime((string)$n['class_date'])),
                                Timetable::time(substr((string)$n['starts_at'], 0, 5)), (string)($n['subject_name'] ?? '')]))) ?></span></td>
                        <td><?= e((string)($n['teacher_name'] ?? '')) ?><span class="cell-sub" style="display: block;"><?= e(fmt_datetime((string)$n['updated_at'])) ?></span></td>
                        <td style="max-width: 420px;">
                            <?php if ($n['body']): ?><div style="white-space: pre-wrap;"><?= e(mb_strimwidth((string)$n['body'], 0, 600, '…')) ?></div><?php endif; ?>
                            <?php foreach ($n['files'] as $i => $f): ?>
                                <a href="<?= e(url('admin/class_note_file.php?n=' . (int)$n['id'] . '&i=' . (int)$i)) ?>" target="_blank" rel="noopener" style="display: block;"><?= e((string)$f['name']) ?></a>
                            <?php endforeach; ?>
                        </td>
                        <td class="actions"><?= pp_button('rm-' . (int)$n['id'], 'Remove', 'btn btn-sm btn-danger') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($pages > 1): ?>
    <div style="display: flex; gap: 8px; align-items: center;">
        <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= e($link(['page' => $page - 1])) ?>">← Newer</a><?php endif; ?>
        <span class="cell-sub">Page <?= $page ?> of <?= $pages ?></span>
        <?php if ($page < $pages): ?><a class="btn btn-sm" href="<?= e($link(['page' => $page + 1])) ?>">Older →</a><?php endif; ?>
    </div>
<?php endif; ?>

<?php foreach ($list['rows'] as $n):
    $wid = 'rm-' . (int)$n['id'];
    $here = $removeId === (int)$n['id'] && $error !== null; ?>
<?= pp_open($wid, 'Remove these notes', (string)$n['batch_name'] . ' · ' . date('D j M', (int)strtotime((string)$n['class_date'])) . (($n['subject_name'] ?? '') !== '' ? ' · ' . $n['subject_name'] : ''), $here) ?>
    <form method="post" action="class_notes.php">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><input type="hidden" name="batch" value="<?= $batchId ?>"><input type="hidden" name="page" value="<?= $page ?>">
        <div class="pp-body">
            <?php if ($here): ?><div class="notice notice-error" style="margin: 0;"><?= e($error) ?></div><?php endif; ?>
            <p class="cell-sub" style="margin: 0;">The note and its files are deleted and the students no longer see them. The reason is kept in Staff activity.</p>
            <div class="form-group">
                <label class="form-label" for="<?= e($wid) ?>-why">Why</label>
                <input type="text" id="<?= e($wid) ?>-why" name="reason" class="form-control" maxlength="300" required placeholder="Wrong batch: these are another class's notes">
            </div>
        </div>
        <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-danger">Remove</button></div>
    </form>
<?= pp_close() ?>
<?php endforeach; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
