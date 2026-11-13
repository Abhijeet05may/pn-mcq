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
       FROM questions"
) ?? [];
$bankTotal    = (int)($bank['total'] ?? 0);
$chapterCount = (int)Db::value('SELECT COUNT(*) FROM chapters');

$bigChapters = Db::all(
    'SELECT c.id, c.name, c.is_visible, COUNT(q.id) AS n
       FROM chapters c
       LEFT JOIN questions q ON q.chapter_id = c.id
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
    $todo[] = ['The admin account still has the default password. Change it now.', url('admin/staff.php'), 'danger'];
}

if (get_setting('maintenance_mode') === '1') {
    $todo[] = ['Maintenance mode is on. Students cannot open the app.', Auth::isSuper() ? url('super/app.php#maintenance') : null, 'danger'];
}

$openReports = (int)Db::value("SELECT COUNT(DISTINCT question_id) FROM question_reports WHERE status = 'open'");
if ($openReports > 0) {
    $todo[] = [$plural($openReports, 'question') . ' reported by students as wrong.', url('qbank/question_reports.php'), 'warn'];
}

$problemCount = count(Question::problemIds());
if ($problemCount > 0) {
    $todo[] = [$plural($problemCount, 'question') . ' with a missing figure, a duplicate, a broken answer or LaTeX that cannot be drawn.', url('qbank/questions.php?problem=1'), 'warn'];
}

// A mock paper that asks for more than the bank holds is dealt short.
// Counted here so it is found on a quiet day, not by a student.
$liveCategories = array_column(Db::all('SELECT DISTINCT category FROM chapters WHERE is_visible = 1'), 'category');
foreach (Db::all("SELECT id, name FROM exam_patterns WHERE is_active = 1 AND mode = 'mock'") as $p) {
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
if ($hidden > 0) {
    $todo[] = [$plural($hidden, 'question') . ' hidden from students.', url('qbank/questions.php?visible=0'), 'info'];
}

$hiddenChapters = (int)Db::value('SELECT COUNT(*) FROM chapters WHERE is_visible = 0');
if ($hiddenChapters > 0) {
    $todo[] = [$plural($hiddenChapters, 'chapter') . ' hidden from students.', url('qbank/chapters.php'), 'info'];
}

$emptyChapters = (int)Db::value('SELECT COUNT(c.id) FROM chapters c LEFT JOIN questions q ON c.id = q.chapter_id WHERE q.id IS NULL');
if ($emptyChapters > 0) {
    $todo[] = [$plural($emptyChapters, 'chapter') . ' with no questions yet.', url('qbank/chapters.php'), 'info'];
}

$inBin = (int)Db::value('SELECT COUNT(*) FROM questions_trash');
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

$recentAttempts = Db::all(
    "SELECT a.id, a.student_name, a.mode, a.score, a.max_score, a.status, a.started_at, a.chapter_ids, a.group_test_id,
            c.name AS chapter_name, p.name AS pattern_name
       FROM quiz_attempts a
       LEFT JOIN chapters c ON c.id = a.chapter_id
       LEFT JOIN exam_patterns p ON p.id = a.pattern_id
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
require __DIR__ . '/../includes/header.php';
?>

<section class="dash-hero">
  <div>
    <h2 class="dash-hero-title"><?= e($greet) ?>, <?= e(Auth::user()['name'] ?? 'there') ?></h2>
    <p class="dash-hero-sub">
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
  <div class="dash-hero-actions">
    <a href="<?= e(url('qbank/question_edit.php')) ?>" class="btn btn-primary">New question</a>
    <a href="<?= e(url('qbank/bulk_upload.php')) ?>" class="btn">Bulk upload</a>
    <a href="<?= e(url('admin/pattern_edit.php?mode=mock')) ?>" class="btn">New mock paper</a>
    <a href="<?= e(url('admin/reports.php')) ?>" class="btn">Reports</a>
  </div>
</section>

<div class="dash-tiles">
  <a class="dash-tile" href="<?= e(url('admin/attempts.php')) ?>">
    <span class="dash-tile-label">Tests this week</span>
    <span class="dash-tile-value"><?= number_format($week) ?></span>
    <span class="dash-tile-sub"><?= e($trend) ?></span>
  </a>
  <a class="dash-tile" href="<?= e(url('admin/reports.php')) ?>">
    <span class="dash-tile-label">Average score</span>
    <span class="dash-tile-value"><?= ($month['avg_pct'] ?? null) !== null ? number_format((float)$month['avg_pct'], 1) . '%' : '—' ?></span>
    <span class="dash-tile-sub">across <?= e($plural((int)($month['finished'] ?? 0), 'finished test')) ?>, 30 days</span>
  </a>
  <a class="dash-tile" href="<?= e(url('admin/reports.php')) ?>">
    <span class="dash-tile-label">Students</span>
    <span class="dash-tile-value"><?= number_format((int)($month['students'] ?? 0)) ?></span>
    <span class="dash-tile-sub">took a test in the last 30 days</span>
  </a>
  <a class="dash-tile" href="<?= e(url('qbank/questions.php')) ?>">
    <span class="dash-tile-label">Questions live</span>
    <span class="dash-tile-value"><?= number_format((int)($bank['live'] ?? 0)) ?></span>
    <span class="dash-tile-sub">in <?= e($plural($chapterCount, 'chapter')) ?></span>
  </a>
</div>

<div class="dash-grid">

  <section class="panel dash-wide">
    <div class="panel-head panel-head-split">
      <span>Tests started, last 14 days</span>
      <a href="<?= e(url('admin/attempts.php')) ?>" class="btn btn-sm">All attempts</a>
    </div>
    <div class="panel-body">
      <?php if (array_sum($perDay) === 0): ?>
        <p class="hint">No tests in the last fortnight.</p>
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

  <?php /* Two stacks rather than one grid of rows: in a grid a short card
           beside a tall one leaves a hole under it the height of the
           difference. Each stack simply runs down its own column. */ ?>
  <div class="dash-stackcol">

    <section class="panel">
      <div class="panel-head">Needs attention</div>
      <?php if (!$todo): ?>
        <div class="panel-body">
          <p class="hint">Nothing is waiting. The bank, the tests and the reports are all in order.</p>
        </div>
      <?php else: ?>
        <ul class="dash-todo">
          <?php foreach ($todo as [$text, $link, $weight]): ?>
            <li class="dash-todo-item dash-todo-<?= e($weight) ?>">
              <span class="dash-todo-mark" aria-hidden="true"><?= $weight === 'info' ? 'i' : '!' ?></span>
              <?php if ($link): ?>
                <a href="<?= e($link) ?>"><?= e($text) ?></a>
              <?php else: ?>
                <span><?= e($text) ?></span>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel-head panel-head-split">
        <span>Weakest chapters, last 30 days</span>
        <a href="<?= e(url('admin/reports.php')) ?>" class="btn btn-sm">All chapters</a>
      </div>
      <div class="panel-body">
        <?php if (!$weakChapters): ?>
          <p class="hint">Not enough answers yet to say. A chapter is listed once five questions from it have been answered.</p>
        <?php else: ?>
          <p class="hint">Share of answered questions that were right.</p>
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

    <section class="panel">
      <div class="panel-head panel-head-split">
        <span>Question bank</span>
        <a href="<?= e(url('qbank/questions.php')) ?>" class="btn btn-sm">Questions</a>
      </div>
      <div class="panel-body">
        <?php if ($bankTotal === 0): ?>
          <p class="hint">The bank is empty. Start with a chapter, then a bulk upload.</p>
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

  </div>

  <div class="dash-stackcol">

    <section class="panel">
      <div class="panel-head panel-head-split">
        <span>How answers went, last 30 days</span>
        <a href="<?= e(url('admin/reports.php')) ?>" class="btn btn-sm">Reports</a>
      </div>
      <div class="panel-body">
        <?php if ($mixTotal === 0): ?>
          <p class="hint">No finished tests in the last 30 days.</p>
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
            <?php foreach ($parts as [$label, $n, $kind, $icon]): ?>
              <li>
                <span class="dash-key dash-seg-<?= e($kind) ?>" aria-hidden="true"><?= e($icon) ?></span>
                <span><?= e($label) ?></span>
                <strong><?= round($n / $mixTotal * 100) ?>%</strong>
                <span class="cell-sub"><?= number_format($n) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </section>

    <section class="panel">
      <div class="panel-head panel-head-split">
        <span>Scheduled tests</span>
        <a href="<?= e(url('admin/patterns.php')) ?>" class="btn btn-sm">Marking</a>
      </div>
      <?php if (!$scheduled): ?>
        <div class="panel-body">
          <p class="hint">No test has an opening or closing time ahead. Set one from Marking, on any pattern.</p>
        </div>
      <?php else: ?>
        <ul class="dash-list">
          <?php foreach ($scheduled as $p):
              $open = empty($p['opens_at']) || strtotime((string)$p['opens_at']) <= time(); ?>
            <li>
              <div>
                <a class="cell-main" href="<?= e(url('admin/pattern_edit.php?id=' . (int)$p['id'])) ?>"><?= e($p['name']) ?></a>
                <span class="cell-sub">
                  <?php if (!$open): ?>
                    Opens <?= e(fmt_datetime($p['opens_at'])) ?>
                  <?php endif; ?>
                  <?php if (!empty($p['closes_at'])): ?>
                    <?= $open ? 'Closes' : '· closes' ?> <?= e(fmt_datetime($p['closes_at'])) ?>
                  <?php endif; ?>
                  <?php if ((int)$p['max_attempts'] > 0): ?>
                    · <?= (int)$p['max_attempts'] === 1 ? 'one attempt each' : (int)$p['max_attempts'] . ' attempts each' ?>
                  <?php endif; ?>
                </span>
              </div>
              <span class="pill <?= $open ? 'pill-ok' : 'pill-live' ?>"><?= $open ? 'Open now' : 'Upcoming' ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel-head panel-head-split">
        <span>Largest chapters</span>
        <a href="<?= e(url('qbank/chapters.php')) ?>" class="btn btn-sm">Chapters</a>
      </div>
      <div class="panel-body">
        <?php if (!$bigChapters): ?>
          <p class="hint">No chapters yet.</p>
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

    <section class="panel">
      <div class="panel-head panel-head-split">
        <span>Latest imports</span>
        <a href="<?= e(url('qbank/bulk_upload.php')) ?>" class="btn btn-sm">Bulk upload</a>
      </div>
      <?php if (!$recentImports): ?>
        <div class="panel-body">
          <p class="hint">Nothing has been imported from Word yet.</p>
        </div>
      <?php else: ?>
        <ul class="dash-list">
          <?php foreach ($recentImports as $b): ?>
            <li>
              <div>
                <span class="cell-main"><?= e($b['chapter_name'] ?: 'Chapter deleted') ?></span>
                <span class="cell-sub"><?= e($b['filename']) ?> · <?= e(fmt_datetime($b['created_at'])) ?></span>
              </div>
              <span class="pill"><?= number_format((int)$b['imported_count']) ?> added</span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

  </div>

  <section class="panel dash-wide">
    <div class="panel-head panel-head-split">
      <span>Latest tests</span>
      <a href="<?= e(url('admin/attempts.php')) ?>" class="btn btn-sm">View all</a>
    </div>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>Started</th>
            <th>Student</th>
            <th>Test</th>
            <th class="num">Score</th>
            <th>Status</th>
            <th class="actions">Actions</th>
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
                  <div class="cell-sub"><?= match ($a['mode']) { 'practice' => 'Chapter practice', 'daily' => 'Ten questions, answered one by one', 'group' => 'Group test', default => 'Mock paper' } ?></div>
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
                    <span class="pill pill-ok">Submitted</span>
                  <?php elseif ($a['status'] === 'expired'): ?>
                    <span class="pill pill-warn">Time ran out</span>
                  <?php else: ?>
                    <span class="pill pill-live">In progress</span>
                  <?php endif; ?>
                </td>
                <td class="actions">
                  <a class="btn btn-sm" href="<?= e(url('admin/attempt_view.php?id=' . (int)$a['id'])) ?>">View</a>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

</div>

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
