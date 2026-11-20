<?php
/**
 * An institute teacher's start page (migration 043): their batches, the
 * subjects they teach in each, and how many students each has. The batch
 * pages, attempts and doubts come in the next release (Phase 1.2).
 *
 * Only counts here: a teacher never sees a student's mobile or email.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);

$me = Auth::user();
$batches = Batch::ofTeacher((int)$me['id']);
$students = array_sum(array_map(static fn($b) => (int)$b['student_count'], $batches));
$fmtDate = static fn(?string $d): string => $d ? date('j M Y', (int)strtotime($d)) : '';

$pageTitle = 'My batches';
$area      = AREA_TEACHER;
$navKey    = 'teacher-home';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .th-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: var(--space-4); }
    .th-card { border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); padding: var(--space-4); }
    .th-card h2 { font-size: 17px; margin: 0 0 4px; }
    .th-sub { font-size: 13px; color: var(--text-muted); margin: 0; }
    .th-count { font-size: 26px; font-weight: 700; margin: var(--space-3) 0 0; font-variant-numeric: tabular-nums; }
    .th-badge { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 7px; border-radius: var(--radius-pill); background: var(--accent-soft); color: var(--accent); margin-left: 6px; vertical-align: 2px; }
</style>

<div class="stat-grid">
    <div class="stat-card"><div class="stat-val"><?= count($batches) ?></div><div class="stat-label"><?= count($batches) === 1 ? 'Batch' : 'Batches' ?></div></div>
    <div class="stat-card"><div class="stat-val"><?= $students ?></div><div class="stat-label">Students in them</div></div>
</div>

<?php if (!$batches): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>No batch yet</strong>The admin puts you on your batches. Once they do, they show here.</div></div></div>
<?php else: ?>
    <div class="th-cards">
        <?php foreach ($batches as $b): ?>
            <div class="th-card">
                <h2><?= e((string)$b['name']) ?><?php if (!empty($b['category'])): ?><span class="th-badge"><?= e(Course::label((string)$b['category'])) ?></span><?php endif; ?></h2>
                <p class="th-sub"><?= e((string)$b['subjects']) ?><?= !empty($b['session_label']) ? ' · ' . e((string)$b['session_label']) : '' ?><?= $b['is_active'] ? '' : ' · switched off' ?></p>
                <?php $dates = implode(' – ', array_filter([$fmtDate($b['starts_on'] ?? null), $fmtDate($b['ends_on'] ?? null)])); ?>
                <?php if ($dates !== ''): ?><p class="th-sub"><?= e($dates) ?></p><?php endif; ?>
                <?php if (!empty($b['description'])): ?><p class="th-sub"><?= e((string)$b['description']) ?></p><?php endif; ?>
                <p class="th-count"><?= (int)$b['student_count'] ?> <span class="th-sub" style="font-size: 14px; font-weight: 400;"><?= (int)$b['student_count'] === 1 ? 'student' : 'students' ?></span></p>
            </div>
        <?php endforeach; ?>
    </div>
    <p class="hint" style="margin-top: var(--space-4);">Each batch's students, their tests and doubts open here in the next update.</p>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
