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

$warnings = [];

// 1. Admin password still 'changeme'
$adminHash = (string)Db::value("SELECT password_hash FROM admin_users WHERE username = 'admin'");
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

// 5. Duplicate fingerprints
$duplicates = (int)Db::value("
    SELECT COUNT(*) FROM (
        SELECT fingerprint 
        FROM questions 
        WHERE fingerprint IS NOT NULL AND fingerprint != '' 
        GROUP BY chapter_id, fingerprint 
        HAVING COUNT(*) > 1
    ) d
");
if ($duplicates > 0) {
    $warnings[] = [
        'msg' => sprintf('%d possible duplicate question%s.', $duplicates, $duplicates === 1 ? '' : 's'),
        'link' => url('qbank/questions.php?problem=1')
    ];
}

// 6. Missing image files
$missingFiles = 0;
$allQ = Db::all("SELECT id, image, solution_image, option1_image, option2_image, option3_image, option4_image, option5_image, option6_image FROM questions");
foreach ($allQ as $q) {
    $files = [
        $q['image'], $q['solution_image'],
        $q['option1_image'], $q['option2_image'], $q['option3_image'],
        $q['option4_image'], $q['option5_image'], $q['option6_image']
    ];
    foreach ($files as $f) {
        if ($f && !file_exists(APP_ROOT . '/' . $f)) {
            $missingFiles++;
            break; // Count per question, not per missing file
        }
    }
}
if ($missingFiles > 0) {
    $warnings[] = [
        'msg' => sprintf('%d question%s missing image files.', $missingFiles, $missingFiles === 1 ? ' is' : 's are'),
        'link' => url('qbank/questions.php?problem=1')
    ];
}

// 7. Stale in_progress attempts
$staleAttempts = (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE status = 'in_progress' AND deadline_at IS NOT NULL AND deadline_at < NOW()");
if ($staleAttempts > 0) {
    $warnings[] = [
        'msg' => sprintf('%d stale in-progress attempt%s past deadline.', $staleAttempts, $staleAttempts === 1 ? '' : 's'),
        'link' => url('admin/attempts.php?status=expired')
    ];
}

$pageTitle = 'Dashboard';
$area   = AREA_ADMIN;
$navKey = 'dashboard';
require __DIR__ . '/../includes/header.php';
?>

<div class="stat-grid">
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

<div class="panel">
  <div class="panel-head" style="color: var(--state-danger);">Action Required</div>
  <div class="panel-body">
    <?php if (empty($warnings)): ?>
      <div class="empty-state">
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

<?php require __DIR__ . '/../includes/footer.php'; ?>
