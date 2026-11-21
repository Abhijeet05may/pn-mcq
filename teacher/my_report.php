<?php
/**
 * The teacher's own month (lib/TeacherReport.php, Phase 10.3): classes,
 * time, and the work done. Their own data only, so open to every teacher
 * (StaffAccess::OPEN_PAGES); each part reads as nothing while its feature
 * is off or its table is missing.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/teacher_report_view.php';

Auth::require(AREA_TEACHER);

$tid = (int)Auth::user()['id'];
$r = TeacherReport::month($tid, (string)($_GET['month'] ?? ''));
$prev = date('Y-m', strtotime($r['from'] . ' -1 month'));
$next = date('Y-m', strtotime($r['from'] . ' +1 month'));

$pageTitle = 'My report';
$area      = AREA_TEACHER;
$navKey    = 'teacher-myreport';
require __DIR__ . '/../includes/header.php';
?>
<div class="panel">
    <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
        <span><?= e(date('F Y', (int)strtotime($r['from']))) ?></span>
        <span style="display: flex; gap: 6px;">
            <a class="btn btn-sm" href="<?= e(url('teacher/my_report.php?month=' . $prev)) ?>">← Earlier</a>
            <?php if ($r['month'] < date('Y-m')): ?><a class="btn btn-sm" href="<?= e(url('teacher/my_report.php?month=' . $next)) ?>">Later →</a><?php endif; ?>
        </span>
    </div>
</div>
<?php teacher_report_view($r); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
