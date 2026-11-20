<?php
/**
 * Every finished paper of the teacher's students, newest first, a page at
 * a time (lib/Teacher.php). The start page shows the latest five.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);

$tid = (int)Auth::user()['id'];
$per = 25;
$page = max(1, (int)($_GET['page'] ?? 1));
$total = (int)Db::value("SELECT COUNT(*) FROM quiz_attempts a JOIN students s ON s.id = a.student_id AND s.deleted_at IS NULL
                          WHERE a.status <> 'in_progress' AND " . Teacher::studentSql('s'), [$tid]);
$pages = max(1, (int)ceil($total / $per));
$page = min($page, $pages);
$rows = Teacher::recentAttempts($tid, $per, ($page - 1) * $per);
$canDetail = StaffAccess::allows('teach.attempts');

$pageTitle = 'Your students\' papers';
$area      = AREA_TEACHER;
$navKey    = 'teacher-home';
require __DIR__ . '/../includes/header.php';
?>
<p><a class="btn btn-sm" href="<?= e(url('teacher/index.php')) ?>">← My batches</a> <span class="cell-sub"><?= number_format($total) ?> <?= $total === 1 ? 'paper' : 'papers' ?></span></p>

<div class="panel">
    <?php if (!$rows): ?>
        <div class="panel-body"><div class="empty-state"><strong>No papers yet</strong>Your students' finished tests show here.</div></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Student</th><th>Paper</th><th>Handed in</th><th class="num">Score</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $a): ?>
                    <tr>
                        <td><a href="<?= e(url('teacher/student.php?id=' . (int)$a['student_id'])) ?>"><?= e((string)$a['sname']) ?></a><span class="cell-sub" style="display: block;">Roll <?= e((string)$a['roll_no']) ?></span></td>
                        <td><?php if ($canDetail): ?><a href="<?= e(url('teacher/attempt.php?id=' . (int)$a['id'])) ?>"><?= e((string)$a['title']) ?></a><?php else: ?><?= e((string)$a['title']) ?><?php endif; ?></td>
                        <td><?= e(fmt_datetime((string)($a['submitted_at'] ?: $a['started_at']))) ?></td>
                        <td class="num"><?= e((string)(float)$a['score']) ?> / <?= e((string)(float)$a['max_score']) ?><?= $a['pct'] !== null ? '<span class="cell-sub" style="display: block;">' . e((string)$a['pct']) . '%</span>' : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
            <div class="pager">
                <?php if ($page > 1): ?><a class="btn btn-sm" href="papers.php?page=<?= $page - 1 ?>">&lsaquo; Previous</a><?php endif;
                $prev = null;
                foreach (page_window($page, $pages) as $p):
                    if ($prev !== null && $p > $prev + 1): ?><span class="pager-gap">…</span><?php endif; ?>
                    <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="papers.php?page=<?= $p ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
                <?php $prev = $p; endforeach;
                if ($page < $pages): ?><a class="btn btn-sm" href="papers.php?page=<?= $page + 1 ?>">Next &rsaquo;</a><?php endif; ?>
                <span class="pager-count">Page <?= $page ?> of <?= $pages ?></span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
