<?php
/**
 * Homework across the institute (lib/Homework.php, Phase 2.2): what each
 * batch was set, by whom, how many handed it in and how many wait to be
 * checked; one piece opens to its students and their work. Setting and
 * checking are the teachers' (teacher/homework.php); this page reads. An
 * admin kept to some branches sees their batches only.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('homework');

$hw = isset($_GET['id']) ? Homework::forAdmin((int)$_GET['id']) : null;
$batchId = (int)($_GET['batch'] ?? 0);
$list = $hw ? [] : Homework::listForAdmin($batchId);
$roster = $hw ? Homework::roster($hw) : [];
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.id IN (SELECT batch_id FROM homework)' . Branch::andIn('b') . ' ORDER BY b.name');

$pageTitle = $hw ? (string)$hw['title'] : 'Homework';
$area      = AREA_ADMIN;
$navKey    = 'homework';
require __DIR__ . '/../includes/header.php';
?>
<?php if ($hw): ?>
    <p><a href="<?= e(url('admin/homework.php')) ?>">← Homework</a></p>
    <div class="panel">
        <div class="panel-head"><?= e((string)$hw['title']) ?></div>
        <div class="panel-body">
            <p class="cell-sub" style="margin-top: 0;">
                <?= e(implode(' · ', array_filter([(string)$hw['batch_name'], (string)($hw['subject_name'] ?? ''), 'Due ' . fmt_datetime((string)$hw['due_at']),
                    $hw['max_marks'] !== null ? 'Out of ' . Homework::num((float)$hw['max_marks']) : '', (int)$hw['is_active'] === 1 ? '' : 'Closed',
                    'Set by ' . (string)($hw['teacher_name'] ?? 'staff')]))) ?>
            </p>
            <?php if ($hw['instructions']): ?><p style="white-space: pre-wrap;"><?= e((string)$hw['instructions']) ?></p><?php endif; ?>
            <?php if ($hw['file_name']): ?><p style="margin-bottom: 0;"><a href="<?= e(url('admin/homework_file.php?h=' . (int)$hw['id'])) ?>" target="_blank" rel="noopener">Sheet: <?= e((string)$hw['file_name']) ?></a></p><?php endif; ?>
        </div>
    </div>
    <div class="panel">
        <div class="panel-head">Students</div>
        <?php if (!$roster): ?>
            <div class="panel-body"><span class="cell-sub">No student is in this batch.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Student</th><th>Handed in</th><th>Work</th><th>Marks</th><th>Teacher's word</th></tr></thead>
                    <tbody>
                    <?php foreach ($roster as $r): ?>
                        <tr>
                            <td class="cell-main"><?= e((string)$r['name']) ?><span class="cell-sub" style="display: block;"><?= e((string)$r['roll_no']) ?></span></td>
                            <?php if ($r['id'] === null): ?>
                                <td colspan="4"><span class="cell-sub">Not handed in</span></td>
                            <?php else: ?>
                                <td><?= e(fmt_datetime((string)$r['submitted_at'])) ?><?php if ((int)$r['is_late']): ?> <span class="pill pill-warn">late</span><?php endif; ?>
                                    <span class="cell-sub" style="display: block;"><?= e(Homework::STATUS[$r['status']] ?? '') ?><?= $r['checked_by'] ? ' · ' . e((string)$r['checked_by']) : '' ?></span></td>
                                <td style="max-width: 320px;">
                                    <?php if ($r['body']): ?><div style="white-space: pre-wrap;"><?= e(mb_strimwidth((string)$r['body'], 0, 600, '…')) ?></div><?php endif; ?>
                                    <?php foreach ($r['files'] as $i => $f): ?>
                                        <a href="<?= e(url('admin/homework_file.php?s=' . (int)$r['id'] . '&i=' . $i)) ?>" target="_blank" rel="noopener" style="display: block;"><?= e($f['name']) ?></a>
                                    <?php endforeach; ?>
                                </td>
                                <td><?= $r['marks'] !== null ? e(Homework::num((float)$r['marks'])) : '<span class="cell-sub">—</span>' ?></td>
                                <td style="white-space: pre-wrap; max-width: 260px;"><?= e((string)$r['feedback']) ?></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <?php if ($batches): ?>
        <form method="get" action="homework.php" class="toolbar" style="margin-bottom: 12px; display: flex; gap: 8px; align-items: center;">
            <label class="cell-sub" for="f-batch">Batch</label>
            <select id="f-batch" name="batch" class="form-control" style="max-width: 280px;" onchange="this.form.submit()">
                <option value="0">Every batch</option>
                <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $batchId === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="btn btn-sm">Show</button></noscript>
        </form>
    <?php endif; ?>
    <?php if (Teaching::allowed()): // An admin who teaches sets homework as a teacher (2.10.5). ?>
        <div class="notice notice-info">You teach a batch. To set homework for it, open the <a href="<?= e(url('teacher/homework.php')) ?>">Teacher panel's Homework</a>.</div>
    <?php endif; ?>
    <div class="panel">
        <div class="panel-head">Homework set by teachers</div>
        <?php if (!$list): ?>
            <div class="panel-body"><span class="cell-sub">None yet. Teachers set homework for their batches from their own panel.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Homework</th><th>Batch</th><th>Set by</th><th>Due</th><th>Handed in</th><th>To check</th></tr></thead>
                    <tbody>
                    <?php foreach ($list as $h): ?>
                        <tr>
                            <td class="cell-main"><a href="<?= e(url('admin/homework.php?id=' . (int)$h['id'])) ?>"><?= e((string)$h['title']) ?></a>
                                <?php if ($h['subject_name']): ?><span class="cell-sub" style="display: block;"><?= e((string)$h['subject_name']) ?></span><?php endif; ?></td>
                            <td><?= e((string)$h['batch_name']) ?></td>
                            <td><?= e((string)($h['teacher_name'] ?? '—')) ?></td>
                            <td><?= e(fmt_datetime((string)$h['due_at'])) ?><?php if ((int)$h['is_active'] !== 1): ?> <span class="pill">closed</span><?php endif; ?></td>
                            <td><?= (int)$h['handed_in'] ?> / <?= (int)$h['students'] ?></td>
                            <td><?= (int)$h['to_check'] > 0 ? '<span class="pill pill-warn">' . (int)$h['to_check'] . '</span>' : '<span class="cell-sub">0</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
