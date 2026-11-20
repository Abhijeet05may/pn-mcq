<?php
/**
 * Syllabus progress for the teacher's batches (lib/Timetable.php, Phase
 * 2.3): each chapter of the batch's course in the teacher's own subjects,
 * not started, in progress or done. Marking a class taught from a chapter
 * starts it on its own. The batch's students see the progress.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('timetable');

$me = Auth::user();
$tid = (int)$me['id'];
$batches = array_values(array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['is_active'] === 1));
$batchId = (int)($_GET['batch'] ?? $_POST['batch'] ?? ($batches[0]['id'] ?? 0));
if ($batchId && !Teacher::hasBatch($tid, $batchId)) {
    $batchId = (int)($batches[0]['id'] ?? 0);
}
$rows = $batchId ? Timetable::syllabus($batchId, Teacher::subjects($tid, $batchId)) : [];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $batchId) {
    csrf_check();
    $mine = array_column($rows, 'status', 'id');
    $n = 0;
    try {
        foreach ((array)($_POST['status'] ?? []) as $cid => $status) {
            $cid = (int)$cid;
            // Only chapters this page showed: the teacher's subjects in this batch.
            if (!array_key_exists($cid, $mine) || (string)($mine[$cid] ?? '') === (string)$status) {
                continue;
            }
            Timetable::setProgress($tid, $batchId, $cid, (string)$status);
            $n++;
        }
        flash($n ? "Saved ($n changed)." : 'Nothing changed.');
        redirect('teacher/syllabus.php?batch=' . $batchId);
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$batch = $batchId ? Batch::find($batchId) : null;
$bySubject = [];
foreach ($rows as $r) {
    $bySubject[(string)($r['subject_name'] ?? 'Chapters')][] = $r;
}

$pageTitle = 'Syllabus progress';
$area      = AREA_TEACHER;
$navKey    = 'teacher-syllabus';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if (!$batches): ?>
    <div class="panel"><div class="panel-body"><span class="cell-sub">You have no batch yet.</span></div></div>
<?php else: ?>
    <?php if (count($batches) > 1): ?>
        <form method="get" action="syllabus.php" style="margin-bottom: 12px; display: flex; gap: 8px; align-items: center;">
            <label class="cell-sub" for="s-batch">Batch</label>
            <select id="s-batch" name="batch" class="form-control" style="max-width: 280px;" onchange="this.form.submit()">
                <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $batchId === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="btn btn-sm">Show</button></noscript>
        </form>
    <?php endif; ?>

    <?php if ($batch && empty($batch['category'])): ?>
        <div class="panel"><div class="panel-body"><span class="cell-sub">This batch has no course yet, so it has no syllabus to follow. The admin gives it one under Batches.</span></div></div>
    <?php elseif (!$rows): ?>
        <div class="panel"><div class="panel-body"><span class="cell-sub">The batch's course has no chapters in your subjects.</span></div></div>
    <?php else: ?>
        <form method="post" action="syllabus.php">
            <?= csrf_field() ?>
            <input type="hidden" name="batch" value="<?= $batchId ?>">
            <?php foreach ($bySubject as $subject => $list):
                $done = count(array_filter($list, static fn($r) => $r['status'] === 'done')); ?>
                <div class="panel">
                    <div class="panel-head"><?= e($subject) ?> <span class="cell-sub">· <?= $done ?> of <?= count($list) ?> done</span></div>
                    <div class="table-wrap">
                        <table class="table">
                            <thead><tr><th>Chapter</th><th>Progress</th><th>Since</th></tr></thead>
                            <tbody>
                            <?php foreach ($list as $r): ?>
                                <tr>
                                    <td class="cell-main"><?= e((string)$r['name']) ?></td>
                                    <td>
                                        <select name="status[<?= (int)$r['id'] ?>]" class="form-control" style="max-width: 180px;" aria-label="Progress of <?= e((string)$r['name']) ?>">
                                            <option value="" <?= $r['status'] === null ? 'selected' : '' ?>>Not started</option>
                                            <option value="in_progress" <?= $r['status'] === 'in_progress' ? 'selected' : '' ?>>In progress</option>
                                            <option value="done" <?= $r['status'] === 'done' ? 'selected' : '' ?>>Done</option>
                                        </select>
                                    </td>
                                    <td class="cell-sub"><?= $r['status'] === 'done' && $r['done_on'] ? 'Done ' . e(date('j M', (int)strtotime((string)$r['done_on']))) : ($r['started_on'] ? 'Started ' . e(date('j M', (int)strtotime((string)$r['started_on']))) : '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
            <button type="submit" class="btn btn-primary">Save progress</button>
        </form>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
