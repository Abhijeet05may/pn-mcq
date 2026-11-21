<?php
/**
 * A report on one of the teacher's batches (lib/Teacher.php::report()):
 * who sat tests, the average, weakest chapters, the questions most often
 * got wrong. "Download CSV" gives each student's line: roll number, name,
 * tests, average, last test. No mobile or email, there or here (F8).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);

$tid = (int)Auth::user()['id'];
$id = (int)($_GET['id'] ?? 0);
$batch = Batch::find($id);
if (!$batch || !Teacher::hasBatch($tid, $id)) {
    flash('That batch is not one of yours.', 'error');
    redirect('teacher/index.php');
}

// The sheet is its own part (Phase 10.3, F45): open by default, the admin may shut it.
if (isset($_GET['csv']) && StaffAccess::allows('teach.export')) {
    $rows = Teacher::students($tid, $id);
    $name = preg_replace('/[^A-Za-z0-9-]+/', '-', (string)$batch['name']) ?: 'batch';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . trim($name, '-') . '-report-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Roll number', 'Name', 'Tests (last ' . Teacher::DAYS . ' days)', 'Average %', 'Last test']);
    foreach ($rows as $r) {
        // A cell starting with = + - @ would run as a formula in a spreadsheet.
        $safe = static fn(string $v): string => preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v;
        fputcsv($out, [$safe((string)$r['roll_no']), $safe((string)$r['name']), (int)$r['tests'],
            $r['avg_pct'] !== null ? round((float)$r['avg_pct'], 1) : '', $r['last_at'] ? date('Y-m-d', (int)strtotime((string)$r['last_at'])) : '']);
    }
    fclose($out);
    exit;
}

// The teacher's own subjects in this batch (all, when they teach every subject).
$subjects = Teacher::subjects($tid, $id);
$rep = Teacher::report($id, $subjects);

$pageTitle = 'Report: ' . $batch['name'];
$area      = AREA_TEACHER;
$navKey    = 'teacher-home';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .tr-meter { height: 6px; border-radius: 3px; background: var(--border); overflow: hidden; margin-top: 4px; }
    .tr-meter i { display: block; height: 100%; background: var(--accent); }
    .tr-q { max-width: 560px; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
</style>

<p>
    <a class="btn btn-sm" href="<?= e(url('teacher/batch.php?id=' . $id)) ?>">← <?= e((string)$batch['name']) ?></a>
    <?php if (StaffAccess::allows('teach.export')): ?><a class="btn btn-sm" href="<?= e(url('teacher/report.php?id=' . $id . '&csv=1')) ?>">Download CSV</a><?php endif; ?>
</p>

<div class="stat-grid">
    <div class="stat-card"><div class="stat-val"><?= $rep['tested'] ?> <span class="cell-sub">of <?= $rep['students'] ?></span></div><div class="stat-label">Students who sat a test</div></div>
    <div class="stat-card"><div class="stat-val"><?= $rep['tests'] ?></div><div class="stat-label">Papers finished</div></div>
    <div class="stat-card"><div class="stat-val"><?= $rep['avg'] !== null ? e((string)$rep['avg']) . '%' : '—' ?></div><div class="stat-label">Average score</div></div>
</div>
<p class="hint">The last <?= Teacher::DAYS ?> days. Chapters and questions: <?= $subjects ? e(implode(', ', array_map(static fn($x) => (string)(Subject::find($x)['name'] ?? ''), $subjects))) . ' only (what you teach here)' : 'every subject' ?>; averages are of whole papers.</p>

<div class="panel">
    <div class="panel-head">Weakest chapters</div>
    <div class="panel-body">
        <?php if (!$rep['chapters']): ?>
            <span class="cell-sub">Not enough answers yet (a chapter needs three).</span>
        <?php else: foreach ($rep['chapters'] as $c): ?>
            <div style="margin-bottom: var(--space-3); max-width: 640px;">
                <div style="display: flex; justify-content: space-between; gap: 8px;"><span><?= e((string)$c['name']) ?></span><b><?= e((string)$c['pct']) ?>%</b></div>
                <div class="tr-meter" aria-hidden="true"><i style="width: <?= max(0, min(100, (float)$c['pct'])) ?>%;"></i></div>
                <span class="cell-sub"><?= (int)$c['correct'] ?> right of <?= (int)$c['attempted'] ?> tried</span>
            </div>
        <?php endforeach; endif; ?>
    </div>
</div>

<?php if ($rep['topics'] ?? []): ?>
    <div class="panel">
        <div class="panel-head">Weakest topics <span class="cell-sub">questions with a topic</span></div>
        <div class="panel-body">
            <?php foreach ($rep['topics'] as $c): ?>
                <div style="margin-bottom: var(--space-3); max-width: 640px;">
                    <div style="display: flex; justify-content: space-between; gap: 8px;"><span><?= e((string)$c['name']) ?> <span class="cell-sub">· <?= e((string)$c['chapter']) ?></span></span><b><?= e((string)$c['pct']) ?>%</b></div>
                    <div class="tr-meter" aria-hidden="true"><i style="width: <?= max(0, min(100, (float)$c['pct'])) ?>%;"></i></div>
                    <span class="cell-sub"><?= (int)$c['correct'] ?> right of <?= (int)$c['attempted'] ?> tried</span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<div class="panel">
    <div class="panel-head">Questions most often got wrong</div>
    <?php if (!$rep['missed']): ?>
        <div class="panel-body"><span class="cell-sub">None yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Question</th><th>Chapter</th><th class="num">Wrong</th><th class="num">Seen</th></tr></thead>
                <tbody>
                <?php foreach ($rep['missed'] as $m): ?>
                    <tr>
                        <td><div class="tr-q">#<?= (int)$m['id'] ?> · <?= e(RichText::plain((string)$m['question'])) ?></div></td>
                        <td><?= e((string)($m['chapter'] ?? '—')) ?></td>
                        <td class="num tally-wrong"><?= (int)$m['wrong'] ?></td>
                        <td class="num"><?= (int)$m['seen'] ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
