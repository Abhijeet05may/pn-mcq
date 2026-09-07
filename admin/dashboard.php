<?php
declare(strict_types=1);
require __DIR__ . '/../config/config.php';
Auth::require(AREA_ADMIN);

Attempt::expireStale();

$stats = [
    'questions' => (int)Db::value('SELECT COUNT(*) FROM questions WHERE is_active = 1'),
    'chapters'  => (int)Db::value('SELECT COUNT(*) FROM chapters'),
    'attempts'  => (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE status <> 'in_progress'"),
    'today'     => (int)Db::value("SELECT COUNT(*) FROM quiz_attempts
                                    WHERE DATE(started_at) = CURDATE()"),
    'orphans'   => (int)Db::value('SELECT COUNT(*) FROM questions
                                    WHERE chapter_id IS NULL OR chapter_id = 0'),
    'live'      => (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE status = 'in_progress'"),
];

$recent = Db::all(
    "SELECT a.*, c.name AS chapter_name
       FROM quiz_attempts a
       LEFT JOIN chapters c ON c.id = a.chapter_id
      WHERE a.status <> 'in_progress'
      ORDER BY a.submitted_at DESC
      LIMIT 10"
);

$pageTitle = 'Dashboard';
$area   = AREA_ADMIN;
$navKey = 'dashboard';
require __DIR__ . '/../includes/header.php';
?>
<h1>Dashboard</h1>
<p class="sub">Physics Navigator at a glance.</p>

<div class="stats" style="margin-bottom:20px">
  <div class="stat"><div class="k">Live questions</div><div class="v"><?= number_format($stats['questions']) ?></div></div>
  <div class="stat"><div class="k">Chapters</div><div class="v"><?= $stats['chapters'] ?></div></div>
  <div class="stat"><div class="k">Tests completed</div><div class="v"><?= number_format($stats['attempts']) ?></div></div>
  <div class="stat"><div class="k">Started today</div><div class="v"><?= $stats['today'] ?></div></div>
  <div class="stat"><div class="k">In progress now</div><div class="v"><?= $stats['live'] ?></div></div>
  <div class="stat"><div class="k">Unassigned</div>
    <div class="v <?= $stats['orphans'] ? 'warn' : '' ?>"><?= number_format($stats['orphans']) ?></div></div>
</div>

<?php if ($stats['orphans'] > 0): ?>
  <div class="notice notice-warn">
    <?= number_format($stats['orphans']) ?> question<?= $stats['orphans'] === 1 ? '' : 's' ?>
    have no chapter, so no student can be shown them.
    <a href="<?= e(url('qbank/orphans.php')) ?>">Assign them</a>.
  </div>
<?php endif; ?>

<div class="panel panel-tight">
  <div class="table-scroll">
    <table class="data">
      <thead><tr>
        <th>Student</th><th>Test</th><th style="text-align:right">Score</th>
        <th>Submitted</th><th style="text-align:right"></th>
      </tr></thead>
      <tbody>
      <?php if (!$recent): ?>
        <tr><td colspan="5"><div class="empty">
          <strong>No tests taken yet</strong>
          Results will appear here once students submit their tests.
        </div></td></tr>
      <?php else: foreach ($recent as $r): ?>
        <tr>
          <td><?= e($r['student_name']) ?></td>
          <td><?= e($r['chapter_name'] ?? ucfirst($r['mode'])) ?>
              <span class="pill"><?= e($r['category']) ?></span></td>
          <td class="num" style="text-align:right">
            <?= rtrim(rtrim(number_format((float)$r['score'], 2), '0'), '.') ?>
            / <?= rtrim(rtrim(number_format((float)$r['max_score'], 2), '0'), '.') ?>
          </td>
          <td><?= e(fmt_datetime($r['submitted_at'])) ?></td>
          <td class="actions">
            <div class="actions-wrap">
              <a class="btn btn-sm" href="<?= e(url('admin/attempt_view.php?id=' . (int)$r['id'])) ?>">Open</a>
            </div>
          </td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="row" style="margin-top:18px">
  <a class="btn" href="<?= e(url('admin/attempts.php')) ?>">All results</a>
  <a class="btn" href="<?= e(url('qbank/questions.php')) ?>">Question bank</a>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
