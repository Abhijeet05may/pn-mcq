<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_ADMIN);

// Nothing else closes a paper the student walked away from: it stays
// "in progress" with no score until they happen to come back. There
// is no scheduler on this host, so the people who read results are the
// ones who trigger the tidy-up.
Attempt::expireStale();

$stats = [
    'questions'     => (int)Db::value('SELECT COUNT(*) FROM questions WHERE is_active = 1'),
    'chapters'      => (int)Db::value('SELECT COUNT(*) FROM chapters'),
    'attemptsToday' => (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE DATE(started_at) = CURDATE()"),
    'attemptsWeek'  => (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE started_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)"),
];

$byCategory = [];
foreach (Db::all("
    SELECT c.category, COUNT(*) AS n 
    FROM questions q
    JOIN chapters c ON c.id = q.chapter_id
    WHERE q.is_active = 1
    GROUP BY c.category
") as $row) {
    $byCategory[$row['category']] = (int)$row['n'];
}

$warnings = [];

// 1. Admin password still the one the schema file ships with. That
// file is in the repository, so the password is public knowledge.
// 'changeme' is the placeholder an earlier seed used.
$adminHash = (string)Db::value("SELECT password_hash FROM admin_users WHERE username = 'admin' AND is_active = 1");
if ($adminHash && (password_verify('123456', $adminHash) || password_verify('changeme', $adminHash))) {
    $warnings[] = [
        'msg' => 'Security warning: the admin account still has the default password. Change it now.',
        'link' => url('admin/staff.php')
    ];
}

// 2. Hidden questions
$hiddenQuestions = (int)Db::value("SELECT COUNT(*) FROM questions WHERE is_active = 0");
if ($hiddenQuestions > 0) {
    $warnings[] = [
        'msg' => sprintf('%d hidden question%s in the bank.', $hiddenQuestions, $hiddenQuestions === 1 ? '' : 's'),
        'link' => url('qbank/questions.php?visible=0')
    ];
}

// 3. Empty chapters
$emptyChapters = (int)Db::value("SELECT COUNT(c.id) FROM chapters c LEFT JOIN questions q ON c.id = q.chapter_id WHERE q.id IS NULL");
if ($emptyChapters > 0) {
    $warnings[] = [
        'msg' => sprintf('%d empty chapter%s.', $emptyChapters, $emptyChapters === 1 ? '' : 's'),
        'link' => url('qbank/chapters.php')
    ];
}

// 4. Hidden chapters
$hiddenChapters = (int)Db::value("SELECT COUNT(*) FROM chapters WHERE is_visible = 0");
if ($hiddenChapters > 0) {
    $warnings[] = [
        'msg' => sprintf('%d hidden chapter%s.', $hiddenChapters, $hiddenChapters === 1 ? '' : 's'),
        'link' => url('qbank/chapters.php')
    ];
}

// 5. Questions with problems (duplicates, missing files, broken answers)
$problemCount = count(Question::problemIds());
if ($problemCount > 0) {
    $warnings[] = [
        'msg' => sprintf('%d question%s require%s attention (missing files, duplicates, etc.).', $problemCount, $problemCount === 1 ? '' : 's', $problemCount === 1 ? 's' : ''),
        'link' => url('qbank/questions.php?problem=1')
    ];
}

// 6. Stale in_progress attempts
$staleAttempts = (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE status = 'in_progress' AND deadline_at IS NOT NULL AND deadline_at < NOW()");
if ($staleAttempts > 0) {
    $warnings[] = [
        'msg' => sprintf('%d stale in-progress attempt%s past deadline.', $staleAttempts, $staleAttempts === 1 ? '' : 's'),
        'link' => url('admin/attempts.php?status=expired')
    ];
}

// Data for Breakdown
$breakdown = Db::all("
    SELECT c.category,
           SUM(CASE WHEN q.question_type = 'single' THEN 1 ELSE 0 END) as single_count,
           SUM(CASE WHEN q.question_type = 'multiple' THEN 1 ELSE 0 END) as multiple_count,
           SUM(CASE WHEN q.question_type = 'numerical' THEN 1 ELSE 0 END) as numerical_count,
           SUM(CASE WHEN q.question_type = 'passage' THEN 1 ELSE 0 END) as passage_count,
           COUNT(q.id) as total
    FROM questions q
    JOIN chapters c ON c.id = q.chapter_id
    WHERE q.is_active = 1
    GROUP BY c.category
    ORDER BY c.category
");

// Data for Recent Attempts
$recentAttempts = Db::all("
    SELECT a.id, a.student_name, a.mode, a.score, a.status, a.started_at,
           c.name AS chapter_name, p.name AS pattern_name
    FROM quiz_attempts a
    LEFT JOIN chapters c ON c.id = a.chapter_id
    LEFT JOIN exam_patterns p ON p.id = a.pattern_id
    ORDER BY a.started_at DESC
    LIMIT 10
");

$pageTitle = 'Dashboard';
$area   = AREA_ADMIN;
$navKey = 'dashboard';
require __DIR__ . '/../includes/header.php';
?>

<div class="stat-grid" style="margin-bottom: var(--space-4);">
  <div class="stat-card">
    <div class="stat-val"><?= number_format($stats['questions']) ?></div>
    <div class="stat-label">Live Questions</div>
  </div>
  <div class="stat-card">
    <div class="stat-val"><?= number_format($stats['chapters']) ?></div>
    <div class="stat-label">Chapters</div>
  </div>
  <div class="stat-card">
    <div class="stat-val"><?= number_format($stats['attemptsToday']) ?></div>
    <div class="stat-label">Attempts Today</div>
  </div>
  <div class="stat-card">
    <div class="stat-val"><?= number_format($stats['attemptsWeek']) ?></div>
    <div class="stat-label">Attempts This Week</div>
  </div>
</div>

<div class="stat-grid" style="margin-bottom: var(--space-6);">
  <?php foreach (CATEGORIES as $cat): ?>
    <div class="stat-card">
      <div style="font-size: 13px; font-weight: 600; color: var(--text-muted); margin-bottom: 4px;"><?= e($cat) ?></div>
      <div class="stat-val"><?= number_format($byCategory[$cat] ?? 0) ?></div>
      <div class="stat-label" style="text-transform: uppercase; font-size: 11px;">QUESTIONS</div>
    </div>
  <?php endforeach; ?>
</div>

<div class="panel" style="margin-bottom: var(--space-6);">
  <div class="panel-head" style="color: var(--state-danger);">Action Required</div>
  <div class="panel-body">
    <?php if (empty($warnings)): ?>
      <div class="empty-state" style="padding: var(--space-4);">
        <div class="empty-state-icon" style="color: var(--state-success);">✓</div>
        Everything looks good.
      </div>
    <?php else: ?>
      <div style="display: flex; flex-direction: column; gap: var(--space-3);">
        <?php foreach ($warnings as $w): ?>
          <a href="<?= e($w['link']) ?>" style="display: block; padding: var(--space-3); border: 1px solid var(--state-warning); border-left: 4px solid var(--state-warning); border-radius: var(--radius); background: var(--state-warning-soft); color: var(--text-primary); text-decoration: none; font-weight: 500;">
            <?= e($w['msg']) ?>
            <span style="float: right; color: var(--text-muted);">&rarr;</span>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="panel" style="margin-bottom: var(--space-6);">
    <div class="panel-head">Quick Actions</div>
    <div class="panel-body">
        <div style="display: flex; gap: var(--space-3); flex-wrap: wrap;">
            <a href="<?= e(url('qbank/chapters.php#chapter-form')) ?>" class="btn btn-primary">+ New chapter</a>
            <a href="<?= e(url('qbank/question_edit.php')) ?>" class="btn btn-primary">+ New question</a>
            <a href="<?= e(url('qbank/bulk_upload.php')) ?>" class="btn">Bulk upload</a>
            <a href="<?= e(url('admin/pattern_edit.php?mode=mock')) ?>" class="btn btn-primary">+ New mock paper</a>
        </div>
    </div>
</div>

<div class="panel" style="margin-bottom: var(--space-6);">
    <div class="panel-head">Question Bank Breakdown</div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Category</th>
                    <th>Single</th>
                    <th>Multiple</th>
                    <th>Numerical</th>
                    <th>Passage</th>
                    <th>Total</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($breakdown)): ?>
                    <tr><td colspan="6" style="text-align: center;">No active questions found.</td></tr>
                <?php else: ?>
                    <?php foreach ($breakdown as $row): ?>
                        <tr>
                            <td><span class="cell-main"><?= e($row['category']) ?></span></td>
                            <td><?= (int)$row['single_count'] ?></td>
                            <td><?= (int)$row['multiple_count'] ?></td>
                            <td><?= (int)$row['numerical_count'] ?></td>
                            <td><?= (int)$row['passage_count'] ?></td>
                            <td style="font-weight: 600;"><?= (int)$row['total'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        Recent Attempts
        <a href="<?= e(url('admin/attempts.php')) ?>" class="btn btn-sm" style="float: right;">View all</a>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Started</th>
                    <th>Student</th>
                    <th>Test</th>
                    <th>Score</th>
                    <th>Status</th>
                    <th class="actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($recentAttempts)): ?>
                    <tr><td colspan="6" style="text-align: center;">No attempts yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($recentAttempts as $a): ?>
                        <tr>
                            <td><?= e(fmt_datetime($a['started_at'])) ?></td>
                            <td><span class="cell-main"><?= e($a['student_name']) ?></span></td>
                            <td>
                                <div><?= e($a['mode'] === 'practice' ? $a['chapter_name'] : $a['pattern_name']) ?></div>
                                <div class="cell-sub" style="text-transform: capitalize;"><?= e($a['mode']) ?> Mode</div>
                            </td>
                            <td>
                                <?php if ($a['status'] === 'submitted' || $a['status'] === 'expired'): ?>
                                    <span style="font-weight: 600;"><?= (float)$a['score'] ?></span>
                                <?php else: ?>
                                    <span class="cell-sub">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($a['status'] === 'submitted'): ?>
                                    <span class="pill pill-ok">Submitted</span>
                                <?php elseif ($a['status'] === 'expired'): ?>
                                    <span class="pill pill-warn">Expired</span>
                                <?php else: ?>
                                    <span class="pill pill-live">In progress</span>
                                <?php endif; ?>
                            </td>
                            <td class="actions">
                                <a class="btn btn-sm" href="<?= e(url('admin/attempt_view.php?id=' . $a['id'])) ?>">View</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
