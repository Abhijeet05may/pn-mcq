<?php
/**
 * An institute teacher's start page (migrations 043, 044): their batches
 * (each opens its students), doubts waiting from their students, and the
 * newest finished papers. What shows follows Control access; a teacher
 * never sees a student's mobile or email (F8).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);

$me = Auth::user();
$tid = (int)$me['id'];
$batches = Batch::ofTeacher($tid);
$students = array_sum(array_map(static fn($b) => (int)$b['student_count'], $batches));
$fmtDate = static fn(?string $d): string => $d ? date('j M Y', (int)strtotime($d)) : '';
$canStudents = StaffAccess::allows('teach.students');
$canDoubts = StaffAccess::allows('teach.doubts') && Features::on('doubts');
$canDetail = StaffAccess::allows('teach.attempts');
$waiting = $canDoubts ? Teacher::doubtCounts($tid)['open'] : 0;
$recent = $canStudents ? Teacher::recentAttempts($tid, 5) : [];
// Students at risk (lib/AtRisk.php): the first few here, every one on teacher/at_risk.php.
$attention = $canStudents ? AtRisk::forTeacher($tid) : [];

$pageTitle = 'My batches';
$area      = AREA_TEACHER;
$navKey    = 'teacher-home';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .th-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: var(--space-4); margin-bottom: var(--space-5); }
    .th-card { display: block; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); padding: var(--space-4); color: inherit; text-decoration: none; }
    a.th-card:hover { border-color: var(--accent); }
    .th-card h2 { font-size: 17px; margin: 0 0 4px; }
    .th-sub { font-size: 13px; color: var(--text-muted); margin: 0; }
    .th-count { font-size: 26px; font-weight: 700; margin: var(--space-3) 0 0; font-variant-numeric: tabular-nums; }
    .th-badge { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 7px; border-radius: var(--radius-pill); background: var(--accent-soft); color: var(--accent); margin-left: 6px; vertical-align: 2px; }
    .th-cell-sub { display: block; font-size: 12px; color: var(--text-muted); }
</style>

<div class="stat-grid">
    <div class="stat-card"><div class="stat-val"><?= count($batches) ?></div><div class="stat-label"><?= count($batches) === 1 ? 'Batch' : 'Batches' ?></div></div>
    <div class="stat-card"><div class="stat-val"><?= $students ?></div><div class="stat-label">Students in them</div></div>
    <?php if ($canDoubts): ?>
        <a class="stat-card stat-link<?= $waiting ? ' is-full' : '' ?>" href="<?= e(url('teacher/doubts.php')) ?>"><div class="stat-val"><?= $waiting ?></div><div class="stat-label">Doubts waiting</div></a>
    <?php endif; ?>
</div>

<?php if (!$batches): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>No batch yet</strong>The admin puts you on your batches. Once they do, they show here.</div></div></div>
<?php else: ?>
    <div class="th-cards">
        <?php foreach ($batches as $b):
            $tag = $canStudents ? 'a' : 'div';
            $dates = implode(' – ', array_filter([$fmtDate($b['starts_on'] ?? null), $fmtDate($b['ends_on'] ?? null)])); ?>
            <<?= $tag ?> class="th-card"<?= $canStudents ? ' href="' . e(url('teacher/batch.php?id=' . (int)$b['id'])) . '"' : '' ?>>
                <h2><?= e((string)$b['name']) ?><?php if (!empty($b['category'])): ?><span class="th-badge"><?= e(Course::label((string)$b['category'])) ?></span><?php endif; ?></h2>
                <p class="th-sub"><?= e((string)$b['subjects']) ?><?= !empty($b['session_label']) ? ' · ' . e((string)$b['session_label']) : '' ?><?= $b['is_active'] ? '' : ' · switched off' ?></p>
                <?php if ($dates !== ''): ?><p class="th-sub"><?= e($dates) ?></p><?php endif; ?>
                <?php if (!empty($b['description'])): ?><p class="th-sub"><?= e((string)$b['description']) ?></p><?php endif; ?>
                <p class="th-count"><?= (int)$b['student_count'] ?> <span class="th-sub" style="font-size: 14px; font-weight: 400;"><?= (int)$b['student_count'] === 1 ? 'student' : 'students' ?></span></p>
            </<?= $tag ?>>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($attention): ?>
    <div class="panel">
        <div class="panel-head panel-head-split"><span>Needs a look <span class="cell-sub"><?= count($attention) ?> of your students: attendance, marks, no test lately or homework</span></span><a class="btn btn-sm" href="<?= e(url('teacher/at_risk.php')) ?>">See all</a></div>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                <?php foreach (array_slice($attention, 0, 8) as $at): ?>
                    <tr>
                        <td><a href="<?= e(url('teacher/student.php?id=' . $at['id'])) ?>"><?= e($at['name']) ?></a><span class="th-cell-sub">Roll <?= e($at['roll_no']) ?></span></td>
                        <td><?= e(implode('; ', $at['reasons'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php if ($recent): ?>
    <div class="panel">
        <div class="panel-head panel-head-split"><span>Latest papers from your students</span><a class="btn btn-sm" href="<?= e(url('teacher/papers.php')) ?>">See all</a></div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Student</th><th>Paper</th><th>Handed in</th><th class="num">Score</th></tr></thead>
                <tbody>
                <?php foreach ($recent as $a): ?>
                    <tr>
                        <td><a href="<?= e(url('teacher/student.php?id=' . (int)$a['student_id'])) ?>"><?= e((string)$a['sname']) ?></a><span class="th-cell-sub">Roll <?= e((string)$a['roll_no']) ?></span></td>
                        <td><?php if ($canDetail): ?><a href="<?= e(url('teacher/attempt.php?id=' . (int)$a['id'])) ?>"><?= e((string)$a['title']) ?></a><?php else: ?><?= e((string)$a['title']) ?><?php endif; ?></td>
                        <td><?= e(fmt_datetime((string)($a['submitted_at'] ?: $a['started_at']))) ?></td>
                        <td class="num"><?= e((string)(float)$a['score']) ?> / <?= e((string)(float)$a['max_score']) ?><?= $a['pct'] !== null ? '<span class="th-cell-sub">' . e((string)$a['pct']) . '%</span>' : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
