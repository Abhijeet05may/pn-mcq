<?php

/**
 * Dashboard: what happened, what needs doing, and where to go next.
 *
 * Read top to bottom it answers, in order: is anyone using it, how are
 * they doing, is anything waiting for me, and what is in the bank. The
 * detail behind every number is one click away on Reports, Attempts or
 * the question bank; nothing here is the only place a figure lives.
 */

declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_ADMIN);

// Nothing else closes a paper the student walked away from: it stays
// "in progress" with no score until they happen to come back. There
// is no scheduler on this host, so the people who read results are the
// ones who trigger the tidy-up.
Attempt::expireStale();

// Control access may shut any part this page sums up. A card whose part
// is shut is left out and a link goes only to a page that opens, so the
// dashboard never shows more than the pages behind it. How many tests
// were started stays: it says nothing about anyone.
$may         = static fn(string $page): bool => StaffAccess::allowsPage($page);
$seeAttempts = $may('admin/attempts.php');
$seeReports  = $may('admin/reports.php');
$seeBank     = $may('qbank/questions.php');
$seePatterns = $may('admin/pattern_edit.php');
$seeImports  = $may('qbank/bulk_upload.php');

$plural = static fn(int $n, string $one, ?string $many = null): string =>
    number_format($n) . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));

// ---- activity ----------------------------------------------------------

$activity = Db::one(
    "SELECT COALESCE(SUM(started_at >= CURDATE()), 0)                           AS today,
            COALESCE(SUM(started_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)), 0) AS week,
            COALESCE(SUM(started_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
                AND started_at < DATE_SUB(CURDATE(), INTERVAL 6 DAY)), 0)       AS prev_week,
            COALESCE(SUM(status = 'in_progress'
                AND (deadline_at IS NULL OR deadline_at > NOW())), 0)           AS sitting_now
       FROM quiz_attempts
      WHERE started_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
         OR status = 'in_progress'"
) ?? [];
$today      = (int)($activity['today'] ?? 0);
$week       = (int)($activity['week'] ?? 0);
$prevWeek   = (int)($activity['prev_week'] ?? 0);
$sittingNow = (int)($activity['sitting_now'] ?? 0);

// Finished papers in the last thirty days: the basis for every
// "how are they doing" figure below, so they all describe one set.
$month = Db::one(
    "SELECT COUNT(*) AS finished,
            COUNT(DISTINCT LOWER(TRIM(student_name)), COALESCE(phone, '')) AS students,
            AVG(CASE WHEN max_score > 0 THEN score / max_score * 100 END) AS avg_pct
       FROM quiz_attempts
      WHERE status <> 'in_progress'
        AND started_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)"
) ?? [];

// One bar per day for a fortnight, days with nothing included: a gap
// in the chart has to mean "no tests", not "no row".
$perDay = [];
for ($i = 13; $i >= 0; $i--) {
    $perDay[date('Y-m-d', strtotime("-$i days"))] = 0;
}
foreach (
    Db::all(
        "SELECT DATE(started_at) AS d, COUNT(*) AS n
           FROM quiz_attempts
          WHERE started_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
          GROUP BY DATE(started_at)"
    ) as $row
) {
    if (isset($perDay[$row['d']])) {
        $perDay[$row['d']] = (int)$row['n'];
    }
}

$mix = Db::one(
    "SELECT COALESCE(SUM(aa.result = 'correct'), 0)     AS correct,
            COALESCE(SUM(aa.result = 'partial'), 0)     AS partial,
            COALESCE(SUM(aa.result = 'wrong'), 0)       AS wrong,
            COALESCE(SUM(aa.result = 'unattempted'), 0) AS blank
       FROM quiz_attempts a
       JOIN attempt_answers aa ON aa.attempt_id = a.id
      WHERE a.status <> 'in_progress'
        AND a.started_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)"
) ?? [];
$mixTotal = array_sum(array_map('intval', $mix));

$weakChapters = Db::all(
    "SELECT c.name,
            SUM(aa.result <> 'unattempted') AS answered,
            SUM(aa.result = 'correct')      AS correct
       FROM quiz_attempts a
       JOIN attempt_answers aa ON aa.attempt_id = a.id
       JOIN questions q        ON q.id = aa.question_id
       JOIN chapters c         ON c.id = q.chapter_id
      WHERE a.status <> 'in_progress'
        AND a.started_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
      GROUP BY c.id, c.name
     HAVING answered >= 5
      ORDER BY (SUM(aa.result = 'correct') / SUM(aa.result <> 'unattempted')) ASC
      LIMIT 5"
);

// ---- the bank -----------------------------------------------------------

$bank = Db::one(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(is_active = 1), 0) AS live,
            COALESCE(SUM(is_active = 0), 0) AS hidden,
            COALESCE(SUM(question_type = 'single'), 0)    AS t_single,
            COALESCE(SUM(question_type = 'multiple'), 0)  AS t_multiple,
            COALESCE(SUM(question_type = 'numerical'), 0) AS t_numerical,
            COALESCE(SUM(question_type = 'passage'), 0)   AS t_passage,
            COALESCE(SUM(difficulty = 'easy'), 0)   AS d_easy,
            COALESCE(SUM(difficulty = 'medium'), 0) AS d_medium,
            COALESCE(SUM(difficulty = 'hard'), 0)   AS d_hard
       FROM questions WHERE " . Question::bankSql()
) ?? [];
$bankTotal    = (int)($bank['total'] ?? 0);
$chapterCount = (int)Db::value('SELECT COUNT(*) FROM chapters');

$bigChapters = Db::all(
    'SELECT c.id, c.name, c.is_visible, COUNT(q.id) AS n
       FROM chapters c
       LEFT JOIN questions q ON q.chapter_id = c.id AND ' . Question::bankSql('q') . '
      GROUP BY c.id, c.name, c.is_visible
      ORDER BY n DESC, c.name
      LIMIT 8'
);

$recentImports = Db::all(
    'SELECT b.filename, b.imported_count, b.created_at, c.name AS chapter_name
       FROM import_batches b
       LEFT JOIN chapters c ON c.id = b.chapter_id
      WHERE b.imported_count > 0
      ORDER BY b.created_at DESC
      LIMIT 5'
);

// ---- scheduled tests ------------------------------------------------------

$scheduled = Db::all(
    "SELECT id, name, opens_at, closes_at, max_attempts
       FROM exam_patterns
      WHERE is_active = 1
        AND ((opens_at IS NOT NULL AND opens_at > NOW())
          OR (closes_at IS NOT NULL AND closes_at > NOW()))
      ORDER BY COALESCE(opens_at, closes_at)
      LIMIT 5"
);

// ---- things waiting for somebody -------------------------------------------
//
// Each is [text, link, weight]. 'danger' is a security or data-loss
// matter, 'warn' is work to do, 'info' is worth knowing.

$todo = [];

// The schema file ships a password, and that file is in the
// repository, so the password is public knowledge. 'changeme' is the
// placeholder an earlier seed used.
$adminHash = (string)Db::value("SELECT password_hash FROM admin_users WHERE username = 'admin' AND is_active = 1");
if ($adminHash && (password_verify('123456', $adminHash) || password_verify('changeme', $adminHash))) {
    $todo[] = ['The admin account still has the default password. Change it now.', $may('admin/staff.php') ? url('admin/staff.php') : null, 'danger'];
}

if (get_setting('maintenance_mode') === '1') {
    $todo[] = ['Maintenance mode is on. Students cannot open the app.', Auth::isSuper() ? url('super/app.php#maintenance') : null, 'danger'];
}

$openReports = $may('qbank/question_reports.php') ? (int)Db::value("SELECT COUNT(DISTINCT question_id) FROM question_reports WHERE status = 'open'") : 0;
if ($openReports > 0) {
    $todo[] = [$plural($openReports, 'question') . ' reported by students as wrong.', url('qbank/question_reports.php'), 'warn'];
}

$problemCount = $seeBank ? Question::problemCount() : 0;
if ($problemCount > 0) {
    $todo[] = [$plural($problemCount, 'question') . ' with a missing figure, a duplicate, a broken answer or LaTeX that cannot be drawn.', url('qbank/questions.php?problem=1'), 'warn'];
}

// A mock paper that asks for more than the bank holds is dealt short.
// Counted here so it is found on a quiet day, not by a student.
$liveCategories = array_column(Db::all('SELECT DISTINCT category FROM chapters WHERE is_visible = 1'), 'category');
foreach ($seePatterns ? Db::all("SELECT id, name FROM exam_patterns WHERE is_active = 1 AND mode = 'mock'") : [] as $p) {
    $want = (int)Db::value('SELECT COALESCE(SUM(question_count), 0) FROM exam_sections WHERE pattern_id = ?', [(int)$p['id']]);
    $best = 0;
    foreach ($liveCategories as $cat) {
        $best = max($best, Attempt::countAvailable((int)$p['id'], null, (string)$cat));
    }
    if ($want > 0 && $best < $want) {
        $todo[] = [$p['name'] . ' can only be given ' . $best . ' of its ' . $want . ' questions.', url('admin/pattern_edit.php?id=' . (int)$p['id']), 'warn'];
    }
}

$hidden = (int)($bank['hidden'] ?? 0);
if ($hidden > 0 && $seeBank) {
    $todo[] = [$plural($hidden, 'question') . ' hidden from students.', url('qbank/questions.php?visible=0'), 'info'];
}

$seeChapters = $may('qbank/chapters.php');
$hiddenChapters = $seeChapters ? (int)Db::value('SELECT COUNT(*) FROM chapters WHERE is_visible = 0') : 0;
if ($hiddenChapters > 0) {
    $todo[] = [$plural($hiddenChapters, 'chapter') . ' hidden from students.', url('qbank/chapters.php'), 'info'];
}

$emptyChapters = $seeChapters ? (int)Db::value('SELECT COUNT(c.id) FROM chapters c LEFT JOIN questions q ON c.id = q.chapter_id AND ' . Question::bankSql('q') . ' WHERE q.id IS NULL') : 0;
if ($emptyChapters > 0) {
    $todo[] = [$plural($emptyChapters, 'chapter') . ' with no questions yet.', url('qbank/chapters.php'), 'info'];
}

$inBin = $may('qbank/trash.php') ? (int)Db::value('SELECT COUNT(*) FROM questions_trash') : 0;
if ($inBin > 0) {
    $todo[] = [$plural($inBin, 'question') . ' in the recycle bin.', url('qbank/trash.php'), 'info'];
}

// Backups are the super admin's, so only they are told.
if (Auth::isSuper()) {
    $lastBackup = get_setting('last_backup_at');
    if (!$lastBackup) {
        $todo[] = ['The database has never been backed up from here.', url('super/backup.php'), 'warn'];
    } elseif (strtotime($lastBackup) < strtotime('-14 days')) {
        $todo[] = ['The last database backup was on ' . date('d M Y', strtotime($lastBackup)) . '.', url('super/backup.php'), 'warn'];
    }
}

$order = ['danger' => 0, 'warn' => 1, 'info' => 2];
usort($todo, static fn(array $a, array $b): int => $order[$a[2]] <=> $order[$b[2]]);

// ---- recent papers -----------------------------------------------------------

$recentAttempts = !$seeAttempts ? [] : Db::all(
    "SELECT a.id, a.student_name, a.mode, a.score, a.max_score, a.status, a.started_at, a.chapter_ids, a.group_test_id,
            c.name AS chapter_name, p.name AS pattern_name
       FROM quiz_attempts a
       LEFT JOIN chapters c ON c.id = a.chapter_id
       LEFT JOIN exam_patterns p ON p.id = a.pattern_id
      WHERE 1=1" . Branch::andStudentIn('a.student_id') . "
      ORDER BY a.started_at DESC
      LIMIT 8"
);

// ---- shaping for the page -------------------------------------------------------

// Week on week, in words. No colour: more tests is not "good" and
// fewer is not "bad" — a holiday week is just a holiday week.
if ($prevWeek === 0) {
    $trend = $week > 0 ? 'none the week before' : 'same as the week before';
} else {
    $change = (int)round(($week - $prevWeek) / $prevWeek * 100);
    $trend  = $change === 0 ? 'same as the week before'
        : ($change > 0 ? '▲ ' : '▼ ') . abs($change) . '% on the week before';
}

$hour  = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

// Chart geometry. The plot is 560 wide by 150 tall inside the viewBox,
// with room on the left for the scale and underneath for the dates.
$peak  = max(1, max($perDay));
$top   = max(4, (int)(ceil($peak / 4) * 4));   // a scale that ends on a round number
$plotX = 34;
$plotY = 10;
$plotW = 560;
$plotH = 150;
$slot  = $plotW / count($perDay);
$barW  = min(26, $slot - 10);

$pageTitle = 'Dashboard';
$area   = AREA_ADMIN;
$navKey = 'dashboard';
$uiShadcn = true;
require __DIR__ . '/../includes/header.php';

$icon = static fn(string $p, int $s = 16): string =>
    '<svg width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
$arrow = $icon('<path d="M5 12h14M13 6l6 6-6 6"/>', 14);
$todoCount = ['danger' => 0, 'warn' => 0, 'info' => 0];
foreach ($todo as $t) {
    $todoCount[$t[2]]++;
}
?>
<style>
    .db-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-bottom: 20px; }
    .db-stat { text-decoration: none; color: inherit; transition: border-color .15s, box-shadow .15s; }
    /* The whole card is a link: the border and shadow say so, not an underline under every line of it. */
    a.db-stat:hover, a.db-stat:focus-visible { border-color: var(--text-faint); box-shadow: var(--shadow-md); text-decoration: none; color: inherit; }
    .db-stat .ui-card-header { padding: 18px 20px 0; align-items: center; }
    .db-stat .ui-card-content { padding: 8px 20px 18px; }
    .db-stat-label { margin: 0; font-size: 14px; font-weight: 500; color: var(--text-secondary); }
    .db-stat-ico { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 8px; background: var(--surface-sunken); color: var(--text-muted); }
    .db-stat-value { display: block; font-size: 28px; font-weight: 700; letter-spacing: -.03em; line-height: 1.15; color: var(--text-primary); font-variant-numeric: tabular-nums; }
    .db-stat-sub { display: block; margin-top: 4px; font-size: 13px; color: var(--text-muted); }

    .db-top { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 20px; margin-bottom: 20px; }
    .db-cols { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 20px; margin-bottom: 20px; align-items: start; }
    .db-col { display: grid; gap: 20px; }
    .db-head-link { flex: none; }
    .db-card-count { font-weight: 500; color: var(--text-muted); }

    .db-todo { list-style: none; margin: 0; padding: 0; }
    .db-todo li { display: flex; gap: 12px; align-items: flex-start; padding: 12px 0; border-top: 1px solid var(--border); font-size: 14px; line-height: 1.45; }
    .db-todo li:first-child { border-top: 0; padding-top: 0; }
    .db-todo a { color: var(--text-primary); text-decoration: none; }
    .db-todo a:hover { text-decoration: underline; }
    .db-dot { flex: none; display: grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; font-size: 12px; font-weight: 700; margin-top: 1px; }
    .db-dot.is-danger { background: var(--state-danger-soft); color: var(--state-danger); }
    .db-dot.is-warn { background: var(--state-warning-soft); color: var(--state-warning); }
    .db-dot.is-info { background: var(--surface-sunken); color: var(--text-muted); }
    .db-clear { display: flex; gap: 12px; align-items: center; color: var(--text-muted); font-size: 14px; }
    .db-clear .db-dot { background: var(--state-success-soft); color: var(--state-success); }

    .db-list { list-style: none; margin: 0; padding: 0; }
    .db-list li { display: flex; gap: 12px; align-items: center; justify-content: space-between; padding: 12px 0; border-top: 1px solid var(--border); }
    .db-list li:first-child { border-top: 0; padding-top: 0; }
    .db-list .cell-main { font-size: 14px; }
    .db-list .cell-sub { display: block; }
    .ui .dash-chart { max-width: 100%; }
    .ui .dash-sub { font-size: 13px; font-weight: 500; color: var(--text-secondary); text-transform: none; letter-spacing: 0; }
    .ui .dash-types a:hover { text-decoration: none; }
    .db-empty { margin: 0; font-size: 14px; color: var(--text-muted); }
    .db-table .ui-card-content { padding: 0; }
    .db-table .table th:first-child, .db-table .table td:first-child { padding-left: 24px; }
    .db-table .table th:last-child, .db-table .table td:last-child { padding-right: 24px; }

    @media (max-width: 1200px) { .db-cols { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 1000px) { .db-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } .db-top { grid-template-columns: minmax(0, 1fr); } }
    @media (max-width: 720px) { .db-cols { grid-template-columns: minmax(0, 1fr); } }
    @media (max-width: 480px) { .db-stats { grid-template-columns: minmax(0, 1fr); } }
</style>

<div class="ui-head">
  <div>
    <h1><?= e($greet) ?>, <?= e(Auth::user()['name'] ?? 'there') ?></h1>
    <p>
      <?= e(date('l, j F Y')) ?> ·
      <?php if ($sittingNow > 0): ?>
        <strong><?= e($plural($sittingNow, 'student')) ?></strong> sitting a test right now
      <?php elseif ($today > 0): ?>
        <?= e($plural($today, 'test')) ?> started today
      <?php else: ?>
        no tests started yet today
      <?php endif; ?>
    </p>
  </div>
  <div class="ui-head-actions">
    <?php if ($seeReports): ?><a href="<?= e(url('admin/reports.php')) ?>" class="ui-btn ui-btn-outline">Reports</a><?php endif; ?>
    <?php if ($seePatterns): ?><a href="<?= e(url('admin/pattern_edit.php?mode=mock')) ?>" class="ui-btn ui-btn-outline">New mock paper</a><?php endif; ?>
    <?php if ($seeImports): ?><a href="<?= e(url('qbank/bulk_upload.php')) ?>" class="ui-btn ui-btn-outline">Bulk upload</a><?php endif; ?>
    <?php if ($may('qbank/question_edit.php')): ?><a href="<?= e(url('qbank/question_edit.php')) ?>" class="ui-btn"><?= $icon('<path d="M12 5v14M5 12h14"/>') ?>New question</a><?php endif; ?>
  </div>
</div>

<div class="db-stats">
  <?= $seeAttempts ? '<a class="ui-card db-stat" href="' . e(url('admin/attempts.php')) . '">' : '<div class="ui-card db-stat">' ?>
    <div class="ui-card-header"><p class="db-stat-label">Tests this week</p><span class="db-stat-ico"><?= $icon('<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>') ?></span></div>
    <div class="ui-card-content"><span class="db-stat-value"><?= number_format($week) ?></span><span class="db-stat-sub"><?= e($trend) ?></span></div>
  <?= $seeAttempts ? '</a>' : '</div>' ?>
  <?php if ($seeReports): ?>
  <a class="ui-card db-stat" href="<?= e(url('admin/reports.php')) ?>">
    <div class="ui-card-header"><p class="db-stat-label">Average score</p><span class="db-stat-ico"><?= $icon('<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>') ?></span></div>
    <div class="ui-card-content"><span class="db-stat-value"><?= ($month['avg_pct'] ?? null) !== null ? number_format((float)$month['avg_pct'], 1) . '%' : '—' ?></span><span class="db-stat-sub">across <?= e($plural((int)($month['finished'] ?? 0), 'finished test')) ?>, 30 days</span></div>
  </a>
  <a class="ui-card db-stat" href="<?= e(url('admin/reports.php')) ?>">
    <div class="ui-card-header"><p class="db-stat-label">Students</p><span class="db-stat-ico"><?= $icon('<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18.5 20a6.5 6.5 0 0 0-3-5.5"/>') ?></span></div>
    <div class="ui-card-content"><span class="db-stat-value"><?= number_format((int)($month['students'] ?? 0)) ?></span><span class="db-stat-sub">took a test in the last 30 days</span></div>
  </a>
  <?php endif; ?>
  <?php if ($seeBank): ?>
  <a class="ui-card db-stat" href="<?= e(url('qbank/questions.php')) ?>">
    <div class="ui-card-header"><p class="db-stat-label">Questions live</p><span class="db-stat-ico"><?= $icon('<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20V3H6.5A2.5 2.5 0 0 0 4 5.5z"/><path d="M4 19.5V21h16"/>') ?></span></div>
    <div class="ui-card-content"><span class="db-stat-value"><?= number_format((int)($bank['live'] ?? 0)) ?></span><span class="db-stat-sub">in <?= e($plural($chapterCount, 'chapter')) ?></span></div>
  </a>
  <?php endif; ?>
</div>

<div class="db-top">
  <section class="ui-card">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Tests started</h2><p class="ui-card-desc">Each day of the last 14 days. Point at a bar for its number.</p></div>
      <?php if ($seeAttempts): ?><a href="<?= e(url('admin/attempts.php')) ?>" class="ui-btn ui-btn-outline ui-btn-sm db-head-link">All attempts</a><?php endif; ?>
    </div>
    <div class="ui-card-content">
      <?php if (array_sum($perDay) === 0): ?>
        <p class="db-empty">No tests in the last fortnight.</p>
      <?php else: ?>
        <svg class="dash-chart" viewBox="0 0 <?= $plotX + $plotW + 6 ?> <?= $plotY + $plotH + 26 ?>" role="img"
             aria-label="Tests started on each of the last 14 days. The busiest day had <?= (int)$peak ?>.">
          <?php // Scale: four quiet lines, numbered on the left.
          for ($g = 0; $g <= 4; $g++):
              $gy = $plotY + $plotH - ($plotH * $g / 4); ?>
            <line class="dash-grid-line" x1="<?= $plotX ?>" x2="<?= $plotX + $plotW ?>" y1="<?= round($gy, 1) ?>" y2="<?= round($gy, 1) ?>"></line>
            <text class="dash-axis" x="<?= $plotX - 8 ?>" y="<?= round($gy + 4, 1) ?>" text-anchor="end"><?= (int)($top * $g / 4) ?></text>
          <?php endfor; ?>

          <?php $i = 0;
          foreach ($perDay as $day => $n):
              $cx   = $plotX + $slot * $i + $slot / 2;
              $h    = $plotH * $n / $top;
              $x    = $cx - $barW / 2;
              $y    = $plotY + $plotH - $h;
              $r    = min(4, $h / 2);
              $base = $plotY + $plotH;
              $tip  = date('D j M', strtotime($day)) . ': ' . $n . ' test' . ($n === 1 ? '' : 's'); ?>
            <g class="dash-col" data-tip="<?= e($tip) ?>">
              <?php // The whole column is the hover target, not just the bar:
                    // a day with one test is a sliver a pointer cannot find. ?>
              <rect class="dash-hit" x="<?= round($cx - $slot / 2, 1) ?>" y="<?= $plotY ?>" width="<?= round($slot, 1) ?>" height="<?= $plotH ?>"></rect>
              <?php if ($n > 0): ?>
                <path class="dash-bar" d="M<?= round($x, 1) ?>,<?= $base ?> V<?= round($y + $r, 1) ?> Q<?= round($x, 1) ?>,<?= round($y, 1) ?> <?= round($x + $r, 1) ?>,<?= round($y, 1) ?> H<?= round($x + $barW - $r, 1) ?> Q<?= round($x + $barW, 1) ?>,<?= round($y, 1) ?> <?= round($x + $barW, 1) ?>,<?= round($y + $r, 1) ?> V<?= $base ?> Z"></path>
              <?php endif; ?>
              <title><?= e($tip) ?></title>
              <?php if ($i % 2 === 1 || $i === 13): ?>
                <text class="dash-axis" x="<?= round($cx, 1) ?>" y="<?= $base + 18 ?>" text-anchor="middle"><?= e($i === 13 ? 'Today' : date('j M', strtotime($day))) ?></text>
              <?php endif; ?>
            </g>
          <?php $i++;
          endforeach; ?>
        </svg>

        <details class="dash-table-view">
          <summary>Show these numbers as a table</summary>
          <table class="table">
            <thead><tr><th>Day</th><th class="num">Tests started</th></tr></thead>
            <tbody>
              <?php foreach (array_reverse($perDay, true) as $day => $n): ?>
                <tr><td><?= e(date('D j M Y', strtotime($day))) ?></td><td class="num"><?= (int)$n ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </details>
      <?php endif; ?>
    </div>
  </section>

  <section class="ui-card">
    <div class="ui-card-header">
      <div>
        <h2 class="ui-card-title">Needs attention <?php if ($todo): ?><span class="db-card-count">· <?= count($todo) ?></span><?php endif; ?></h2>
        <p class="ui-card-desc">Most urgent first.</p>
      </div>
      <?php if ($todoCount['danger']): ?><span class="ui-badge ui-badge-warning"><span class="dot"></span><?= $todoCount['danger'] ?> urgent</span><?php endif; ?>
    </div>
    <div class="ui-card-content">
      <?php if (!$todo): ?>
        <div class="db-clear"><span class="db-dot" aria-hidden="true">✓</span>Nothing is waiting. The bank, the tests and the reports are all in order.</div>
      <?php else: ?>
        <ul class="db-todo">
          <?php foreach ($todo as [$text, $link, $weight]): ?>
            <li>
              <span class="db-dot is-<?= e($weight) ?>" aria-hidden="true"><?= $weight === 'info' ? 'i' : '!' ?></span>
              <?php if ($link): ?>
                <a href="<?= e($link) ?>"><?= e($text) ?></a>
              <?php else: ?>
                <span><?= e($text) ?></span>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </section>
</div>

<?php /* Three stacks rather than one grid of rows: in a grid a short card
         beside a tall one leaves a hole under it the height of the
         difference. Each stack simply runs down its own column. */ ?>
<div class="db-cols">
  <div class="db-col">
    <?php if ($seeReports): ?>
    <section class="ui-card">
      <div class="ui-card-header">
        <div><h2 class="ui-card-title">How answers went</h2><p class="ui-card-desc">Every answer in tests finished in the last 30 days.</p></div>
        <a href="<?= e(url('admin/reports.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm db-head-link">Reports <?= $arrow ?></a>
      </div>
      <div class="ui-card-content">
        <?php if ($mixTotal === 0): ?>
          <p class="db-empty">No finished tests in the last 30 days.</p>
        <?php else:
          $parts = [
              ['Correct',      (int)$mix['correct'], 'ok',     '✓'],
              ['Partly right', (int)$mix['partial'], 'warn',   '½'],
              ['Wrong',        (int)$mix['wrong'],   'danger', '✕'],
              ['Left blank',   (int)$mix['blank'],   'blank',  '–'],
          ];
          $parts = array_values(array_filter($parts, static fn(array $p): bool => $p[1] > 0));
        ?>
          <div class="dash-stack" role="img"
               aria-label="<?= e(implode(', ', array_map(static fn(array $p): string => $p[0] . ' ' . round($p[1] / $mixTotal * 100) . '%', $parts))) ?>">
            <?php foreach ($parts as [$label, $n, $kind]): ?>
              <span class="dash-seg dash-seg-<?= e($kind) ?>" style="flex-grow: <?= (int)$n ?>;" data-tip="<?= e($label . ': ' . number_format($n) . ' answers') ?>"></span>
            <?php endforeach; ?>
          </div>
          <ul class="dash-legend">
            <?php foreach ($parts as [$label, $n, $kind, $mark]): ?>
              <li>
                <span class="dash-key dash-seg-<?= e($kind) ?>" aria-hidden="true"><?= e($mark) ?></span>
                <span><?= e($label) ?></span>
                <strong><?= round($n / $mixTotal * 100) ?>%</strong>
                <span class="cell-sub"><?= number_format($n) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($seeBank): ?>
    <section class="ui-card">
      <div class="ui-card-header">
        <div><h2 class="ui-card-title">Question bank</h2><p class="ui-card-desc"><?= number_format($bankTotal) ?> questions, by level and type.</p></div>
        <a href="<?= e(url('qbank/questions.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm db-head-link">Questions <?= $arrow ?></a>
      </div>
      <div class="ui-card-content">
        <?php if ($bankTotal === 0): ?>
          <p class="db-empty">The bank is empty. Start with a chapter, then a bulk upload.</p>
        <?php else:
          $levels = [['Easy', (int)$bank['d_easy'], 1], ['Medium', (int)$bank['d_medium'], 2], ['Hard', (int)$bank['d_hard'], 3]];
        ?>
          <div class="dash-sub">By level</div>
          <div class="dash-stack" role="img"
               aria-label="<?= e(implode(', ', array_map(static fn(array $l): string => $l[0] . ' ' . round($l[1] / $bankTotal * 100) . '%', $levels))) ?>">
            <?php foreach ($levels as [$label, $n, $step]):
                if ($n === 0) continue; ?>
              <span class="dash-seg dash-seq-<?= (int)$step ?>" style="flex-grow: <?= (int)$n ?>;" data-tip="<?= e($label . ': ' . number_format($n) . ' questions') ?>"></span>
            <?php endforeach; ?>
          </div>
          <ul class="dash-legend">
            <?php foreach ($levels as [$label, $n, $step]): ?>
              <li>
                <span class="dash-key dash-seq-<?= (int)$step ?>" aria-hidden="true"></span>
                <span><?= e($label) ?></span>
                <strong><?= round($n / $bankTotal * 100) ?>%</strong>
                <span class="cell-sub"><?= number_format($n) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>

          <div class="dash-sub">By type</div>
          <div class="dash-types">
            <?php foreach (QUESTION_TYPES as $key => $label): ?>
              <a href="<?= e(url('qbank/questions.php?type=' . $key)) ?>">
                <strong><?= number_format((int)($bank['t_' . $key] ?? 0)) ?></strong>
                <span><?= e($label) ?></span>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>
  </div>

  <div class="db-col">
    <?php if ($seeReports): ?>
    <section class="ui-card">
      <div class="ui-card-header">
        <div><h2 class="ui-card-title">Weakest chapters</h2><p class="ui-card-desc">Share of answered questions that were right, last 30 days.</p></div>
        <a href="<?= e(url('admin/reports.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm db-head-link">All <?= $arrow ?></a>
      </div>
      <div class="ui-card-content">
        <?php if (!$weakChapters): ?>
          <p class="db-empty">Not enough answers yet to say. A chapter is listed once five questions from it have been answered.</p>
        <?php else: ?>
          <ul class="dash-bars">
            <?php foreach ($weakChapters as $row):
                $right = (int)round((int)$row['correct'] / max(1, (int)$row['answered']) * 100); ?>
              <li data-tip="<?= e($row['name'] . ': ' . (int)$row['correct'] . ' right of ' . (int)$row['answered'] . ' answered') ?>">
                <span class="dash-bars-name"><?= e($row['name']) ?></span>
                <span class="dash-bars-track"><span class="dash-bars-fill" style="width: <?= $right ?>%;"></span></span>
                <strong class="dash-bars-num"><?= $right ?>%</strong>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($seeBank): ?>
    <section class="ui-card">
      <div class="ui-card-header">
        <div><h2 class="ui-card-title">Largest chapters</h2><p class="ui-card-desc">Questions in each, all levels.</p></div>
        <?php if ($seeChapters): ?><a href="<?= e(url('qbank/chapters.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm db-head-link">Chapters <?= $arrow ?></a><?php endif; ?>
      </div>
      <div class="ui-card-content">
        <?php if (!$bigChapters): ?>
          <p class="db-empty">No chapters yet.</p>
        <?php else:
          $most = max(1, (int)$bigChapters[0]['n']); ?>
          <ul class="dash-bars">
            <?php foreach ($bigChapters as $row): ?>
              <li data-tip="<?= e($row['name'] . ': ' . number_format((int)$row['n']) . ' questions' . ($row['is_visible'] ? '' : ', hidden from students')) ?>">
                <a class="dash-bars-name" href="<?= e(url('qbank/questions.php?chapter_id=' . (int)$row['id'])) ?>"><?= e($row['name']) ?><?= $row['is_visible'] ? '' : ' (hidden)' ?></a>
                <span class="dash-bars-track"><span class="dash-bars-fill" style="width: <?= round((int)$row['n'] / $most * 100, 1) ?>%;"></span></span>
                <strong class="dash-bars-num"><?= number_format((int)$row['n']) ?></strong>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>
  </div>

  <div class="db-col">
    <?php if ($seePatterns): ?>
    <section class="ui-card">
      <div class="ui-card-header">
        <div><h2 class="ui-card-title">Scheduled tests</h2><p class="ui-card-desc">Opening or closing soon.</p></div>
        <a href="<?= e(url('admin/patterns.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm db-head-link">Marking <?= $arrow ?></a>
      </div>
      <div class="ui-card-content">
        <?php if (!$scheduled): ?>
          <p class="db-empty">No test has an opening or closing time ahead. Set one from Marking, on any pattern.</p>
        <?php else: ?>
          <ul class="db-list">
            <?php foreach ($scheduled as $p):
                $open = empty($p['opens_at']) || strtotime((string)$p['opens_at']) <= time(); ?>
              <li>
                <div>
                  <a class="cell-main" href="<?= e(url('admin/pattern_edit.php?id=' . (int)$p['id'])) ?>"><?= e($p['name']) ?></a>
                  <span class="cell-sub">
                    <?php if (!$open): ?>Opens <?= e(fmt_datetime($p['opens_at'])) ?><?php endif; ?>
                    <?php if (!empty($p['closes_at'])): ?><?= $open ? 'Closes' : '· closes' ?> <?= e(fmt_datetime($p['closes_at'])) ?><?php endif; ?>
                    <?php if ((int)$p['max_attempts'] > 0): ?>· <?= (int)$p['max_attempts'] === 1 ? 'one attempt each' : (int)$p['max_attempts'] . ' attempts each' ?><?php endif; ?>
                  </span>
                </div>
                <span class="ui-badge <?= $open ? 'ui-badge-success' : 'ui-badge-outline' ?>"><?= $open ? 'Open now' : 'Upcoming' ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($seeImports): ?>
    <section class="ui-card">
      <div class="ui-card-header">
        <div><h2 class="ui-card-title">Latest imports</h2><p class="ui-card-desc">Questions added from Word.</p></div>
        <a href="<?= e(url('qbank/bulk_upload.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm db-head-link">Bulk upload <?= $arrow ?></a>
      </div>
      <div class="ui-card-content">
        <?php if (!$recentImports): ?>
          <p class="db-empty">Nothing has been imported from Word yet.</p>
        <?php else: ?>
          <ul class="db-list">
            <?php foreach ($recentImports as $b): ?>
              <li>
                <div>
                  <span class="cell-main"><?= e($b['chapter_name'] ?: 'Chapter deleted') ?></span>
                  <span class="cell-sub"><?= e($b['filename']) ?> · <?= e(fmt_datetime($b['created_at'])) ?></span>
                </div>
                <span class="ui-badge ui-badge-secondary"><?= number_format((int)$b['imported_count']) ?> added</span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>
  </div>
</div>

<?php if ($seeAttempts): ?>
<section class="ui-card db-table">
  <div class="ui-card-header">
    <div><h2 class="ui-card-title">Latest tests</h2><p class="ui-card-desc">The last eight papers started.</p></div>
    <a href="<?= e(url('admin/attempts.php')) ?>" class="ui-btn ui-btn-outline ui-btn-sm db-head-link">View all</a>
  </div>
  <div class="ui-card-content">
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>Started</th>
            <th>Student</th>
            <th>Test</th>
            <th class="num">Score</th>
            <th>Status</th>
            <th class="actions"></th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$recentAttempts): ?>
            <tr><td colspan="6" class="empty-state">No tests have been taken yet.</td></tr>
          <?php else: ?>
            <?php foreach ($recentAttempts as $a):
                $done = $a['status'] !== 'in_progress'; ?>
              <tr>
                <td><?= e(fmt_datetime($a['started_at'])) ?></td>
                <td><span class="cell-main"><?= e($a['student_name']) ?></span></td>
                <td>
                  <div><?= e(($a['mode'] === 'daily' ? 'Daily revision' : ($a['mode'] === 'group' ? Attempt::title($a) : ($a['mode'] === 'practice' ? ($a['chapter_name'] ? Attempt::chapterLabel($a['chapter_name'], $a['chapter_ids']) : '') : $a['pattern_name']))) ?: '—') ?></div>
                  <div class="cell-sub"><?= match ($a['mode']) { 'practice' => 'Chapter practice', 'daily' => 'Ten questions, answered one by one', 'group' => 'Group test', 'teacher' => 'Class test', default => 'Mock paper' } ?></div>
                </td>
                <td class="num">
                  <?php if ($done): ?>
                    <strong><?= (float)$a['score'] ?></strong><span class="cell-sub"> / <?= (float)$a['max_score'] ?></span>
                    <?php if ((float)$a['max_score'] > 0): ?>
                      <div class="cell-sub"><?= round((float)$a['score'] / (float)$a['max_score'] * 100) ?>%</div>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="cell-sub">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($a['status'] === 'submitted'): ?>
                    <span class="ui-badge ui-badge-success">Submitted</span>
                  <?php elseif ($a['status'] === 'expired'): ?>
                    <span class="ui-badge ui-badge-warning">Time ran out</span>
                  <?php else: ?>
                    <span class="ui-badge ui-badge-outline"><span class="dot"></span>In progress</span>
                  <?php endif; ?>
                </td>
                <td class="actions">
                  <a class="ui-btn ui-btn-outline ui-btn-sm" href="<?= e(url('admin/attempt_view.php?id=' . (int)$a['id'])) ?>">View</a>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php endif; ?>

<div class="dash-tip" id="dash-tip" hidden></div>

<script>
// One small tooltip for every mark on the page that carries data-tip.
// Text only, set with textContent, positioned beside the pointer and
// kept inside the window.
(function () {
    var tip = document.getElementById('dash-tip');
    if (!tip) return;

    function place(ev) {
        var pad = 12;
        var x = ev.clientX + pad;
        var y = ev.clientY + pad;
        var w = tip.offsetWidth, h = tip.offsetHeight;
        if (x + w > window.innerWidth - 8)  x = ev.clientX - w - pad;
        if (y + h > window.innerHeight - 8) y = ev.clientY - h - pad;
        tip.style.left = Math.max(8, x) + 'px';
        tip.style.top  = Math.max(8, y) + 'px';
    }

    document.querySelectorAll('[data-tip]').forEach(function (el) {
        el.addEventListener('mouseenter', function (ev) {
            tip.textContent = el.getAttribute('data-tip');
            tip.hidden = false;
            place(ev);
        });
        el.addEventListener('mousemove', place);
        el.addEventListener('mouseleave', function () { tip.hidden = true; });
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
