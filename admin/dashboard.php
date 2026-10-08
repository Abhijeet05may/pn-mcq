<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_ADMIN);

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

// 1. Admin password still 'changeme'
$adminHash = (string)Db::value("SELECT password_hash FROM admin_users WHERE username = 'admin' AND is_active = 1");
if ($adminHash && password_verify('changeme', $adminHash)) {
    $warnings[] = [
        'msg' => "Security Warning: The default administrator password is still 'changeme'.",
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
$badIds = [];

// Missing files
$allQ = Db::all("SELECT id, image, solution_image, option1_image, option2_image, option3_image, option4_image, option5_image, option6_image FROM questions");
foreach ($allQ as $q) {
    $files = [
        $q['image'], $q['solution_image'],
        $q['option1_image'], $q['option2_image'], $q['option3_image'],
        $q['option4_image'], $q['option5_image'], $q['option6_image']
    ];
    foreach ($files as $f) {
        if ($f && !file_exists(APP_ROOT . '/' . $f)) {
            $badIds[] = $q['id'];
            break;
        }
    }
}

// Duplicates
$dups = Db::all("
    SELECT id FROM questions 
    WHERE (chapter_id, fingerprint) IN (
        SELECT chapter_id, fingerprint 
        FROM questions 
        WHERE fingerprint IS NOT NULL AND fingerprint != ''
        GROUP BY chapter_id, fingerprint 
        HAVING COUNT(*) > 1
    )
");
foreach ($dups as $d) {
    $badIds[] = $d['id'];
}

// Missing correct answer or option text
$sqlErrors = Db::all("
    SELECT id FROM questions
    WHERE question_type != 'passage' AND (
        correct_options IS NULL OR correct_options = ''
        OR (options_in_figure = 0 AND (
            (FIND_IN_SET('1', correct_options) > 0 AND (option1 IS NULL OR option1 = '') AND (option1_image IS NULL OR option1_image = ''))
         OR (FIND_IN_SET('2', correct_options) > 0 AND (option2 IS NULL OR option2 = '') AND (option2_image IS NULL OR option2_image = ''))
         OR (FIND_IN_SET('3', correct_options) > 0 AND (option3 IS NULL OR option3 = '') AND (option3_image IS NULL OR option3_image = ''))
         OR (FIND_IN_SET('4', correct_options) > 0 AND (option4 IS NULL OR option4 = '') AND (option4_image IS NULL OR option4_image = ''))
         OR (FIND_IN_SET('5', correct_options) > 0 AND (option5 IS NULL OR option5 = '') AND (option5_image IS NULL OR option5_image = ''))
         OR (FIND_IN_SET('6', correct_options) > 0 AND (option6 IS NULL OR option6 = '') AND (option6_image IS NULL OR option6_image = ''))
        ))
    )
");
foreach ($sqlErrors as $s) {
    $badIds[] = $s['id'];
}

$problemCount = count(array_unique($badIds));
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
