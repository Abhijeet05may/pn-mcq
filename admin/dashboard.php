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

$adminHash = (string)Db::value("SELECT password_hash FROM admin_users WHERE username = 'admin'");
$hasDefaultPassword = password_verify('changeme', $adminHash);

$warnings = [];

// Questions hidden because figure will not display
$hiddenQuestions = (int)Db::value("SELECT COUNT(*) FROM questions WHERE is_active = 0 AND options_in_figure = 1 AND (image IS NULL OR image = '')");
if ($hiddenQuestions > 0) {
    $warnings[] = sprintf('%d question%s hidden because their figure will not display.', $hiddenQuestions, $hiddenQuestions === 1 ? ' is' : 's are');
}

// Chapters with no questions
$emptyChapters = (int)Db::value("SELECT COUNT(c.id) FROM chapters c LEFT JOIN questions q ON c.id = q.chapter_id WHERE q.id IS NULL");
if ($emptyChapters > 0) {
    $warnings[] = sprintf('%d chapter%s no questions.', $emptyChapters, $emptyChapters === 1 ? ' has' : 's have');
}

// Possible duplicates
$duplicates = (int)Db::value("SELECT COUNT(*) FROM (SELECT fingerprint FROM questions WHERE fingerprint IS NOT NULL AND fingerprint != '' GROUP BY chapter_id, fingerprint HAVING COUNT(*) > 1) d");
if ($duplicates > 0) {
    $warnings[] = sprintf('There %s %d possible duplicate question%s.', $duplicates === 1 ? 'is' : 'are', $duplicates, $duplicates === 1 ? '' : 's');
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

<?php if ($hasDefaultPassword): ?>
<div class="notice notice-error">
    <strong>Security Warning:</strong> The default administrator password is still in use. 
    Please change it immediately.
</div>
<?php endif; ?>

<div class="panel">
  <div class="panel-head">Warnings</div>
  <div class="panel-body">
    <?php if (empty($warnings)): ?>
      <div class="empty-state">
        <div class="empty-state-icon">✓</div>
        No warnings at this time.
      </div>
    <?php else: ?>
      <ul style="margin: 0; padding-left: var(--space-4);">
        <?php foreach ($warnings as $w): ?>
          <li style="color: var(--state-warning); margin-bottom: var(--space-2);"><?= e($w) ?></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
