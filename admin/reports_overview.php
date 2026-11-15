<?php

/**
 * Reports: how the tests are going, across every student.
 *
 * Three questions a teacher asks after a week of papers: which
 * chapters are weak, which questions nearly everyone gets wrong (and
 * so may be wrong themselves), and who is doing how well. Everything
 * here counts finished papers only — one still being sat has no marks.
 *
 * Opened from admin/reports.php when no single attempt is asked for.
 * Admin only: the last table and the download carry names and phone
 * numbers.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

/** A question answered by fewer students than this says nothing about itself yet. */
const REPORT_MIN_SEEN = 3;

$valid = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;

$from = (string)($_GET['from'] ?? '');
$to   = (string)($_GET['to'] ?? '');
$from = $valid($from) ? $from : date('Y-m-d', strtotime('-30 days'));
$to   = $valid($to) ? $to : date('Y-m-d');
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$mode      = in_array($_GET['mode'] ?? '', ['practice', 'mock'], true) ? $_GET['mode'] : '';
$chapterId = (int)($_GET['chapter_id'] ?? 0);
// The course a paper was sat for (quiz_attempts.category), a known name only.
$course    = Course::exists((string)($_GET['course'] ?? '')) ? (string)$_GET['course'] : '';
$uiMode    = in_array($_GET['ui'] ?? '', ExamUi::MODES, true) ? $_GET['ui'] : '';

// One WHERE for every query below, so the numbers on the page always
// describe the same set of papers.
$where  = ["a.status <> 'in_progress'", 'a.started_at >= ?', 'a.started_at < DATE_ADD(?, INTERVAL 1 DAY)'];
$params = [$from, $to];
if ($mode !== '') {
    $where[]  = 'a.mode = ?';
    $params[] = $mode;
}
if ($course !== '') {
    $where[]  = 'a.category = ?';
    $params[] = $course;
}
if ($chapterId > 0) {
    // A paper from several chapters counts under each of them.
    $where[]  = '(a.chapter_id = ? OR FIND_IN_SET(?, a.chapter_ids))';
    $params[] = $chapterId;
    $params[] = $chapterId;
}
if ($uiMode !== '') {
    $where[]  = 'a.ui_mode = ?';
    $params[] = $uiMode;
}
$whereSql = implode(' AND ', $where);

// ---- download --------------------------------------------------------

if (($_GET['export'] ?? '') === 'attempts') {
    $rows = Db::all(
        "SELECT a.id, a.student_name, a.phone, a.email, a.mode, a.category,
                COALESCE(c.name, p.name) AS test, a.difficulty_level,
                a.started_at, a.submitted_at, a.status, a.ui_mode,
                a.score, a.max_score, a.correct_count, a.partial_count, a.wrong_count,
                a.attempted_count, a.total_questions
           FROM quiz_attempts a
           LEFT JOIN chapters c ON c.id = a.chapter_id
           LEFT JOIN exam_patterns p ON p.id = a.pattern_id
          WHERE $whereSql
          ORDER BY a.started_at DESC",
        $params
    );

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="attempts-' . $from . '-to-' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the names as UTF-8
    fputcsv($out, ['Attempt', 'Student', 'Phone', 'Email', 'Mode', 'Course', 'Test', 'Level', 'Started', 'Submitted', 'Status',
                   'Score', 'Out of', 'Percent', 'Correct', 'Partial', 'Wrong', 'Attempted', 'Questions', 'Test screen']);
    foreach ($rows as $r) {
        $pct = (float)$r['max_score'] > 0 ? round((float)$r['score'] / (float)$r['max_score'] * 100, 1) : '';
        $line = [$r['id'], $r['student_name'], $r['phone'], $r['email'], $r['mode'], $r['category'], $r['test'], $r['difficulty_level'],
                 $r['started_at'], $r['submitted_at'], $r['status'], $r['score'], $r['max_score'], $pct,
                 $r['correct_count'], $r['partial_count'], $r['wrong_count'], $r['attempted_count'], $r['total_questions'],
                 ExamUi::label((string)$r['ui_mode'])];
        // A name a student typed is opened in a spreadsheet by a teacher.
        // One beginning with = + - or @ would be run as a formula there.
        foreach ($line as $i => $cell) {
            if (is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '-', '@'], true) && !is_numeric($cell)) {
                $line[$i] = "'" . $cell;
            }
        }
        fputcsv($out, $line);
    }
    fclose($out);
    exit;
}

// ---- the numbers -------------------------------------------------------

$summary = Db::one(
    "SELECT COUNT(*) AS attempts,
            COUNT(DISTINCT LOWER(TRIM(a.student_name)), COALESCE(a.phone, '')) AS students,
            AVG(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS avg_pct,
            MAX(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS best_pct,
            COALESCE(SUM(a.total_questions), 0) AS questions_served
       FROM quiz_attempts a
      WHERE $whereSql",
    $params
) ?? [];

$byChapter = Db::all(
    "SELECT c.id, c.name,
            COUNT(*) AS served,
            SUM(aa.result <> 'unattempted') AS answered,
            SUM(aa.result = 'correct')      AS correct,
            SUM(aa.result = 'partial')      AS partial,
            SUM(aa.result = 'wrong')        AS wrong
       FROM quiz_attempts a
       JOIN attempt_answers aa ON aa.attempt_id = a.id
       JOIN questions q        ON q.id = aa.question_id
       JOIN chapters c         ON c.id = q.chapter_id
      WHERE $whereSql
      GROUP BY c.id, c.name
      ORDER BY (SUM(aa.result = 'correct') / NULLIF(SUM(aa.result <> 'unattempted'), 0)) ASC, c.name",
    $params
);

$hardest = Db::all(
    "SELECT q.id, q.question, q.question_type, q.correct_options, c.name AS chapter_name,
            COUNT(*) AS seen,
            SUM(aa.result = 'correct')     AS correct,
            SUM(aa.result = 'wrong')       AS wrong,
            SUM(aa.result = 'unattempted') AS skipped
       FROM quiz_attempts a
       JOIN attempt_answers aa ON aa.attempt_id = a.id
       JOIN questions q        ON q.id = aa.question_id
       LEFT JOIN chapters c    ON c.id = q.chapter_id
      WHERE $whereSql
      GROUP BY q.id
     HAVING seen >= " . REPORT_MIN_SEEN . "
      ORDER BY (SUM(aa.result = 'correct') / COUNT(*)) ASC, seen DESC
      LIMIT 20",
    $params
);

// Which options were chosen: for the hardest questions, and across every
// question for a key that most students disagree with.
$choices  = OptionStats::forQuestions(array_column($hardest, 'id'), $whereSql, $params);
$suspects = OptionStats::suspectKeys($whereSql, $params);

$students = Db::all(
    "SELECT a.student_name, a.phone,
            COUNT(*) AS attempts,
            AVG(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS avg_pct,
            MAX(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS best_pct,
            MAX(a.started_at) AS last_at
       FROM quiz_attempts a
      WHERE $whereSql
      GROUP BY LOWER(TRIM(a.student_name)), COALESCE(a.phone, '')
      ORDER BY last_at DESC
      LIMIT 100",
    $params
);

// By course: the papers in this set, each course's bank and plan holders.
$byCourse = [];
if (count(Course::all()) > 1) {
    $rows = [];
    foreach (Db::all(
        "SELECT COALESCE(a.category, '') AS course, COUNT(*) AS papers,
                COUNT(DISTINCT LOWER(TRIM(a.student_name)), COALESCE(a.phone, '')) AS students,
                AVG(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS avg_pct
           FROM quiz_attempts a
          WHERE $whereSql
          GROUP BY COALESCE(a.category, '')",
        $params
    ) as $r) {
        $rows[(string)$r['course']] = $r;
    }
    foreach (Course::all() as $co) {
        $name = (string)$co['name'];
        if ($course !== '' && $name !== $course) {
            continue;
        }
        $r = $rows[$name] ?? null;
        unset($rows[$name]);
        $stats = CoursePage::stats($name);
        $byCourse[] = ['name' => $name, 'label' => Course::pickerLabel($co), 'papers' => (int)($r['papers'] ?? 0), 'students' => (int)($r['students'] ?? 0),
            'avg_pct' => $r['avg_pct'] ?? null, 'chapters' => $stats['chapters'], 'questions' => $stats['questions'], 'holders' => Plans::holders($name)];
    }
    // Papers filed under no course, or under a name no longer in the list.
    foreach ($rows as $name => $r) {
        $byCourse[] = ['name' => '', 'label' => $name === '' ? 'No course' : $name, 'papers' => (int)$r['papers'], 'students' => (int)$r['students'],
            'avg_pct' => $r['avg_pct'], 'chapters' => 0, 'questions' => 0, 'holders' => 0];
    }
}

$chaptersList = Db::all('SELECT id, name FROM chapters ORDER BY sort_order, name');

// ---- over time and spread, for the charts --------------------------------
// Days for a month or two, weeks for up to a year, months beyond: never
// more columns than the chart can draw apart.
$spanDays = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
$unit = $spanDays <= 62 ? 'day' : ($spanDays <= 400 ? 'week' : 'month');
$bucketOf = static function (string $day) use ($unit): string {
    $ts = strtotime($day);
    return match ($unit) {
        'day'   => date('Y-m-d', $ts),
        'week'  => date('Y-m-d', strtotime('monday this week', $ts)),
        default => date('Y-m-01', $ts),
    };
};
$timeline = [];
for ($t = strtotime($bucketOf($from)), $end = strtotime($to); $t <= $end; $t = strtotime($unit === 'day' ? '+1 day' : ($unit === 'week' ? '+1 week' : '+1 month'), $t)) {
    $timeline[date('Y-m-d', $t)] = ['papers' => 0, 'sum' => 0.0, 'marked' => 0];
}
foreach (Db::all(
    "SELECT DATE(a.started_at) AS d, COUNT(*) AS n,
            SUM(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 ELSE 0 END) AS s,
            SUM(a.max_score > 0) AS m
       FROM quiz_attempts a
      WHERE $whereSql
      GROUP BY DATE(a.started_at)",
    $params
) as $r) {
    $k = $bucketOf((string)$r['d']);
    if (isset($timeline[$k])) {
        $timeline[$k]['papers'] += (int)$r['n'];
        $timeline[$k]['sum'] += (float)$r['s'];
        $timeline[$k]['marked'] += (int)$r['m'];
    }
}
$series = [];
foreach ($timeline as $k => $v) {
    $ts = strtotime($k);
    $series[] = [
        'short'  => $unit === 'month' ? date('M Y', $ts) : date('j M', $ts),
        'long'   => match ($unit) { 'day' => date('D j M Y', $ts), 'week' => 'Week of ' . date('j M Y', $ts), default => date('F Y', $ts) },
        'papers' => $v['papers'],
        'avg'    => $v['marked'] > 0 ? $v['sum'] / $v['marked'] : null,
    ];
}

// How the scores of these papers spread, in tenths (and below zero).
$spread = array_fill_keys(range(-1, 9), 0);
foreach (Db::all(
    "SELECT CASE WHEN a.score < 0 THEN -1 ELSE LEAST(9, FLOOR(a.score / a.max_score * 10)) END AS b, COUNT(*) AS n
       FROM quiz_attempts a
      WHERE $whereSql AND a.max_score > 0
      GROUP BY b",
    $params
) as $r) {
    $spread[(int)$r['b']] = (int)$r['n'];
}
if ($spread[-1] === 0) {
    unset($spread[-1]);
}

$pct = static fn($n, $of): string => (float)$of > 0 ? number_format((float)$n / (float)$of * 100, 0) . '%' : '—';
$one = static fn($v): string => $v === null ? '—' : number_format((float)$v, 1) . '%';

/** A round top for an axis: 1, 2 or 5 times a power of ten. */
$niceMax = static function (float $v): float {
    if ($v <= 0) {
        return 1;
    }
    $p = 10 ** floor(log10($v));
    foreach ([1, 2, 5, 10] as $m) {
        if ($v <= $m * $p) {
            return $m * $p;
        }
    }
    return 10 * $p;
};
$ticks = static fn(float $max): array => [0, $max / 2, $max];

$qs = array_filter(['from' => $from, 'to' => $to, 'mode' => $mode, 'course' => $course, 'chapter_id' => $chapterId ?: null, 'ui' => $uiMode]);
$filters = array_filter(['mode' => $mode, 'course' => $course, 'chapter_id' => $chapterId ?: null, 'ui' => $uiMode]);
$today = date('Y-m-d');
$presets = [
    'Last 7 days'  => date('Y-m-d', strtotime('-6 days')),
    'Last 30 days' => date('Y-m-d', strtotime('-30 days')),
    'Last 90 days' => date('Y-m-d', strtotime('-89 days')),
    'This year'    => date('Y-01-01'),
];
$papersTotal = (int)($summary['attempts'] ?? 0);

$pageTitle = 'Reports';
$area      = AREA_ADMIN;
$navKey    = 'reports';
require __DIR__ . '/../includes/header.php';
?>
<style>
    /* Filters: one row above everything they scope. */
    .rp-filters { display: grid; gap: var(--space-3); padding: var(--space-4); }
    .rp-presets { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
    .rp-preset { padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); color: var(--text-secondary); text-decoration: none; font-size: 13px; background: var(--surface-raised); }
    .rp-preset:hover { border-color: var(--accent); color: var(--text-primary); }
    .rp-preset.is-on { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); font-weight: 600; }
    .rp-form { display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: flex-end; }
    .rp-form .form-group { margin: 0; }
    .rp-form .form-control { min-width: 130px; }
    .rp-form .grow { flex: 1; }
    .rp-lede { margin: var(--space-2) 0 var(--space-4); font-size: 15px; color: var(--text-secondary); }
    .rp-lede b { color: var(--text-primary); }

    .rp-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: var(--space-4); margin-bottom: var(--space-4); }
    .rp-tile { padding: var(--space-4) var(--space-5); background: var(--surface-raised); border: 1px solid var(--border); border-radius: var(--radius-lg); box-shadow: var(--shadow-sm); }
    .rp-tile .lbl { font-size: 13px; color: var(--text-muted); }
    .rp-tile .val { font-size: 30px; font-weight: 600; color: var(--text-primary); line-height: 1.2; margin-top: 4px; }
    .rp-tile .sub { font-size: 12px; color: var(--text-muted); margin-top: 2px; }

    .rp-row { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: var(--space-4); margin-bottom: var(--space-4); }
    @media (max-width: 1100px) { .rp-row { grid-template-columns: minmax(0, 1fr); } }
    .rp-row > .panel, .rp-card { margin: 0; }
    .rp-card { margin-bottom: var(--space-4); }
    .rp-chart-head { display: flex; justify-content: space-between; align-items: baseline; gap: var(--space-3); flex-wrap: wrap; padding: var(--space-4) var(--space-4) 0; }
    .rp-chart-head h3 { margin: 0; font-size: 15px; font-weight: 600; }
    .rp-chart-head p { margin: 2px 0 0; font-size: 13px; color: var(--text-muted); }
    .rp-chart-body { padding: var(--space-4); }
    .rp-table-toggle { padding: 0 var(--space-4) var(--space-4); }
    .rp-table-toggle summary { cursor: pointer; font-size: 13px; color: var(--text-secondary); }
    .rp-table-toggle .table-wrap { margin-top: var(--space-2); max-height: 280px; overflow: auto; border: 1px solid var(--border); border-radius: var(--radius); }

    /* Column charts: HTML, so they fit any width and the text stays its size. */
    .rc-plot { position: relative; height: 200px; margin: 18px 0 0 34px; }
    .rc-grid span { position: absolute; left: 0; right: 0; border-top: 1px solid var(--border); }
    .rc-grid em { position: absolute; right: calc(100% + 6px); top: -8px; font-style: normal; font-size: 11px; color: var(--text-muted); font-variant-numeric: tabular-nums; white-space: nowrap; }
    .rc-cols { position: absolute; inset: 0; display: flex; align-items: flex-end; gap: 2px; }
    .rc-col { position: relative; flex: 1 1 0; height: 100%; display: flex; align-items: flex-end; justify-content: center; outline: none; cursor: default; }
    .rc-col i { display: block; width: 70%; max-width: 24px; min-width: 2px; border-radius: 4px 4px 0 0; background: var(--accent); transform-origin: bottom; }
    .rc-col i.is-zero { height: 0 !important; }
    .rc-col:hover i, .rc-col:focus-visible i { filter: brightness(1.15); }
    .rc-col:focus-visible { box-shadow: inset 0 0 0 2px var(--accent-soft); border-radius: 4px; }
    .rc-cap { position: absolute; left: 50%; transform: translateX(-50%); font-size: 11px; font-weight: 600; color: var(--text-primary); white-space: nowrap; font-variant-numeric: tabular-nums; pointer-events: none; }
    .rc-x { position: relative; height: 22px; margin-left: 34px; }
    .rc-x span { position: absolute; top: 6px; transform: translateX(-50%); font-size: 11px; color: var(--text-muted); white-space: nowrap; }
    .rc-x.is-cats { display: flex; gap: 2px; }
    .rc-x.is-cats span { position: static; transform: none; flex: 1 1 0; text-align: center; overflow: hidden; text-overflow: ellipsis; }

    /* The line chart: the plot stretches; text and dots are HTML. */
    .rl-wrap { position: relative; height: 200px; margin: 18px 0 0 34px; }
    .rl-wrap svg { position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible; }
    .rl-line { fill: none; stroke: var(--accent); stroke-width: 2; stroke-linejoin: round; stroke-linecap: round; }
    .rl-area { fill: var(--accent); opacity: .1; stroke: none; }
    .rl-dot { position: absolute; width: 10px; height: 10px; margin: -5px 0 0 -5px; border-radius: 50%; background: var(--accent); box-shadow: 0 0 0 2px var(--surface-raised); pointer-events: none; }
    .rl-end.is-left { transform: translate(calc(-100% - 10px), -50%); }
    .rl-end { position: absolute; transform: translate(10px, -50%); font-size: 11px; font-weight: 600; color: var(--text-primary); white-space: nowrap; pointer-events: none; }
    .rl-hits { position: absolute; inset: 0; display: flex; }
    .rl-hits span { flex: 1 1 0; height: 100%; outline: none; }
    .rl-hair { position: absolute; top: 0; bottom: 0; width: 1px; background: var(--text-faint); opacity: .6; pointer-events: none; }
    .rl-hair[hidden], .rl-dot[hidden] { display: none; }

    /* Chapters: ranked bars. */
    .rb-list { display: grid; gap: 10px; }
    .rb-row { display: grid; grid-template-columns: minmax(120px, 220px) minmax(0, 1fr) 54px; gap: var(--space-3); align-items: center; outline: none; border-radius: var(--radius); padding: 2px 4px; }
    .rb-row:hover, .rb-row:focus-visible { background: var(--surface-sunken); }
    .rb-name { font-size: 14px; color: var(--text-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .rb-name small { display: block; font-size: 12px; color: var(--text-muted); }
    .rb-track { position: relative; height: 14px; }
    .rb-track::before { content: ''; position: absolute; left: 0; right: 0; top: 50%; border-top: 1px solid var(--border); }
    .rb-track i { position: absolute; left: 0; top: 0; bottom: 0; border-radius: 0 4px 4px 0; background: var(--accent); transform-origin: left; }
    .rb-val { font-size: 14px; font-weight: 600; color: var(--text-primary); text-align: right; font-variant-numeric: tabular-nums; }
    @media (max-width: 560px) { .rb-row { grid-template-columns: minmax(0, 1fr) 48px; } .rb-track { grid-column: 1 / -1; grid-row: 2; } }

    .rp-meter { display: inline-block; width: 70px; height: 6px; border-radius: 3px; background: var(--surface-sunken); vertical-align: middle; margin-right: 8px; overflow: hidden; }
    .rp-meter i { display: block; height: 100%; background: var(--accent); border-radius: 3px; }
    .rp-find { display: flex; justify-content: space-between; align-items: center; gap: var(--space-3); flex-wrap: wrap; }
    .rp-find .form-control { width: auto; min-width: 200px; }

    /* The tooltip: value first, label after. */
    .rc-tip { position: fixed; z-index: 50; pointer-events: none; padding: 8px 10px; border-radius: var(--radius); background: var(--surface-raised); border: 1px solid var(--border); box-shadow: var(--shadow-md, var(--shadow-sm)); font-size: 12px; color: var(--text-secondary); max-width: 260px; }
    .rc-tip b { display: block; font-size: 14px; color: var(--text-primary); }
    .rc-tip[hidden] { display: none; }

    /* Animation, only for those who have not asked for less motion, and only once the script is there. */
    @media (prefers-reduced-motion: no-preference) {
        .rc-js .rc-anim .rc-col i { transform: scaleY(0); transition: transform .7s cubic-bezier(.2, .7, .2, 1); transition-delay: calc(var(--i, 0) * 12ms); }
        .rc-js .rc-anim.is-in .rc-col i { transform: scaleY(1); }
        .rc-js .rc-anim .rc-cap, .rc-js .rc-anim .rl-end, .rc-js .rc-anim .rl-dot.is-end { opacity: 0; transition: opacity .4s ease .6s; }
        .rc-js .rc-anim.is-in .rc-cap, .rc-js .rc-anim.is-in .rl-end, .rc-js .rc-anim.is-in .rl-dot.is-end { opacity: 1; }
        .rc-js .rc-anim .rl-wrap svg { clip-path: inset(0 100% 0 0); transition: clip-path 1.2s ease; }
        .rc-js .rc-anim.is-in .rl-wrap svg { clip-path: inset(-10px -10px -10px -10px); }
        .rc-js .rc-anim .rb-track i { transform: scaleX(0); transition: transform .8s cubic-bezier(.2, .7, .2, 1); transition-delay: calc(var(--i, 0) * 50ms); }
        .rc-js .rc-anim.is-in .rb-track i { transform: scaleX(1); }
        .rc-js .rc-anim .rp-meter i { transform: scaleX(0); transform-origin: left; transition: transform .8s ease; }
        .rc-js .rc-anim.is-in .rp-meter i { transform: scaleX(1); }
    }
    @media print { .rc-tip, .rp-filters { display: none; } .rp-table-toggle details { display: block; } }
</style>
<script>
// Charts start folded only when script runs; if the chart script never
// arrives they open anyway.
document.documentElement.classList.add('rc-js');
setTimeout(function () { document.querySelectorAll('.rc-anim').forEach(function (c) { c.classList.add('is-in'); }); }, 4000);
</script>

<div class="panel no-print">
    <div class="rp-filters">
        <div class="rp-presets" aria-label="Dates">
            <?php foreach ($presets as $label => $start): ?>
                <a class="rp-preset<?= $from === $start && $to === $today ? ' is-on' : '' ?>" href="reports.php?<?= e(http_build_query(['from' => $start, 'to' => $today] + $filters)) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
        <form method="get" action="reports.php" class="rp-form">
            <div class="form-group">
                <label class="form-label" for="r-from">From</label>
                <input type="date" id="r-from" name="from" class="form-control" value="<?= e($from) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="r-to">To</label>
                <input type="date" id="r-to" name="to" class="form-control" value="<?= e($to) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="r-mode">Kind of test</label>
                <select id="r-mode" name="mode" class="form-control">
                    <option value="">All</option>
                    <option value="practice" <?= $mode === 'practice' ? 'selected' : '' ?>>Chapter practice</option>
                    <option value="mock" <?= $mode === 'mock' ? 'selected' : '' ?>>Mock papers</option>
                </select>
            </div>
            <?php if (count(Course::all()) > 1): ?>
            <div class="form-group">
                <label class="form-label" for="r-course">Course</label>
                <select id="r-course" name="course" class="form-control">
                    <option value="">All</option>
                    <?php foreach (Course::all() as $co): ?>
                        <option value="<?= e($co['name']) ?>" <?= $course === $co['name'] ? 'selected' : '' ?>><?= e(Course::pickerLabel($co)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="r-ch">Practice chapter</label>
                <select id="r-ch" name="chapter_id" class="form-control">
                    <option value="0">Any</option>
                    <?php foreach ($chaptersList as $ch): ?>
                        <option value="<?= (int)$ch['id'] ?>" <?= $chapterId === (int)$ch['id'] ? 'selected' : '' ?>><?= e($ch['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="r-ui">Test screen</label>
                <select id="r-ui" name="ui" class="form-control">
                    <option value="">Both</option>
                    <option value="modern" <?= $uiMode === 'modern' ? 'selected' : '' ?>>Modern</option>
                    <option value="exam_center" <?= $uiMode === 'exam_center' ? 'selected' : '' ?>>Exam Center</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Show</button>
            <span class="grow"></span>
            <a href="reports.php?<?= e(http_build_query($qs + ['export' => 'attempts'])) ?>" class="btn">Download as CSV</a>
        </form>
    </div>
</div>

<?php if ($papersTotal === 0): ?>
    <div class="panel">
        <div class="panel-body" style="text-align: center; padding: var(--space-7) var(--space-4);">
            <h3 style="margin: 0 0 var(--space-2);">Nothing to show yet</h3>
            <p class="hint" style="margin: 0 auto;">No finished tests between <?= e(date('d M Y', strtotime($from))) ?> and <?= e(date('d M Y', strtotime($to))) ?> match this. Try a longer period or fewer filters.</p>
        </div>
    </div>
<?php else: ?>

    <p class="rp-lede"><b><?= number_format($papersTotal) ?></b> finished <?= $papersTotal === 1 ? 'test' : 'tests' ?> by <b><?= number_format((int)$summary['students']) ?></b> <?= (int)$summary['students'] === 1 ? 'student' : 'students' ?>, <?= e(date('j M Y', strtotime($from))) ?> to <?= e(date('j M Y', strtotime($to))) ?>.</p>

    <div class="rp-tiles">
        <div class="rp-tile"><div class="lbl">Tests finished</div><div class="val" data-count="<?= $papersTotal ?>"><?= number_format($papersTotal) ?></div><div class="sub"><?= number_format((int)$summary['questions_served']) ?> questions given</div></div>
        <div class="rp-tile"><div class="lbl">Students</div><div class="val" data-count="<?= (int)$summary['students'] ?>"><?= number_format((int)$summary['students']) ?></div><div class="sub"><?= (int)$summary['students'] > 0 ? number_format($papersTotal / (int)$summary['students'], 1) . ' tests each on average' : '' ?></div></div>
        <div class="rp-tile"><div class="lbl">Average score</div><div class="val"<?= $summary['avg_pct'] !== null ? ' data-count="' . e(number_format((float)$summary['avg_pct'], 1, '.', '')) . '" data-dec="1" data-suffix="%"' : '' ?>><?= e($one($summary['avg_pct'])) ?></div><div class="sub">Of the full marks of each paper</div></div>
        <div class="rp-tile"><div class="lbl">Best score</div><div class="val"<?= $summary['best_pct'] !== null ? ' data-count="' . e(number_format((float)$summary['best_pct'], 1, '.', '')) . '" data-dec="1" data-suffix="%"' : '' ?>><?= e($one($summary['best_pct'])) ?></div><div class="sub">The highest single paper</div></div>
    </div>

    <?php
    $unitWord = ['day' => 'day', 'week' => 'week', 'month' => 'month'][$unit];
    $maxPapers = max(array_column($series, 'papers') ?: [0]);
    $topP = $niceMax((float)$maxPapers);
    $peak = array_search($maxPapers, array_column($series, 'papers'), true);
    $labelEvery = max(1, (int)ceil(count($series) / 7));
    ?>
    <div class="rp-row">
        <div class="panel rc-anim">
            <div class="rp-chart-head">
                <div><h3>Tests finished each <?= e($unitWord) ?></h3><p>Busiest: <?= e($series[$peak]['long'] ?? '') ?>, <?= number_format($maxPapers) ?> <?= $maxPapers === 1 ? 'test' : 'tests' ?></p></div>
            </div>
            <div class="rp-chart-body">
                <div class="rc-plot">
                    <div class="rc-grid" aria-hidden="true"><?php foreach ($ticks($topP) as $tk): ?><span style="bottom: <?= $tk / $topP * 100 ?>%;"><em><?= e(number_format($tk, $tk == (int)$tk ? 0 : 1)) ?></em></span><?php endforeach; ?></div>
                    <div class="rc-cols" role="list" aria-label="Tests finished each <?= e($unitWord) ?>">
                        <?php foreach ($series as $i => $p): $h = $p['papers'] / $topP * 100; ?>
                            <div class="rc-col" role="listitem" tabindex="0" style="--i: <?= $i ?>;" data-v="<?= e(number_format($p['papers']) . ($p['papers'] === 1 ? ' test' : ' tests')) ?>" data-l="<?= e($p['long'] . ($p['avg'] !== null ? ' · average ' . number_format($p['avg'], 1) . '%' : '')) ?>" aria-label="<?= e($p['long'] . ': ' . $p['papers'] . ' tests') ?>">
                                <i class="<?= $p['papers'] === 0 ? 'is-zero' : '' ?>" style="height: <?= $h ?>%;"></i>
                                <?php if ($i === $peak && $maxPapers > 0): ?><span class="rc-cap" style="bottom: calc(<?= $h ?>% + 4px);"><?= number_format($maxPapers) ?></span><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="rc-x" aria-hidden="true"><?php foreach ($series as $i => $p): if ($i % $labelEvery !== 0) continue; ?><span style="left: <?= ($i + .5) / count($series) * 100 ?>%;"><?= e($p['short']) ?></span><?php endforeach; ?></div>
            </div>
            <details class="rp-table-toggle"><summary>Show as a table</summary>
                <div class="table-wrap"><table class="table"><thead><tr><th><?= e(ucfirst($unitWord)) ?></th><th class="num">Tests</th><th class="num">Average score</th></tr></thead><tbody>
                    <?php foreach ($series as $p): ?><tr><td><?= e($p['long']) ?></td><td class="num"><?= number_format($p['papers']) ?></td><td class="num"><?= e($one($p['avg'])) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            </details>
        </div>

        <?php
        $maxS = max($spread ?: [0]);
        $topS = $niceMax((float)$maxS);
        $peakS = array_search($maxS, $spread, true);
        $bucketLabel = static fn(int $b): string => $b < 0 ? 'Below 0' : ($b * 10) . '–' . ($b * 10 + 10) . '%';
        ?>
        <div class="panel rc-anim">
            <div class="rp-chart-head">
                <div><h3>How the scores spread</h3><p>Tests by score, in tenths of the full marks</p></div>
            </div>
            <div class="rp-chart-body">
                <div class="rc-plot">
                    <div class="rc-grid" aria-hidden="true"><?php foreach ($ticks($topS) as $tk): ?><span style="bottom: <?= $tk / $topS * 100 ?>%;"><em><?= e(number_format($tk, $tk == (int)$tk ? 0 : 1)) ?></em></span><?php endforeach; ?></div>
                    <div class="rc-cols" role="list" aria-label="Tests by score">
                        <?php $i = 0; foreach ($spread as $b => $n): $h = $n / $topS * 100; ?>
                            <div class="rc-col" role="listitem" tabindex="0" style="--i: <?= $i++ * 3 ?>;" data-v="<?= e(number_format($n) . ($n === 1 ? ' test' : ' tests')) ?>" data-l="<?= e('Scored ' . $bucketLabel((int)$b) . ($papersTotal ? ' · ' . number_format($n / $papersTotal * 100, 0) . '% of tests' : '')) ?>" aria-label="<?= e($bucketLabel((int)$b) . ': ' . $n . ' tests') ?>">
                                <i class="<?= $n === 0 ? 'is-zero' : '' ?>" style="height: <?= $h ?>%;"></i>
                                <?php if ($b === $peakS && $maxS > 0): ?><span class="rc-cap" style="bottom: calc(<?= $h ?>% + 4px);"><?= number_format($maxS) ?></span><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="rc-x is-cats" aria-hidden="true"><?php foreach (array_keys($spread) as $b): ?><span><?= $b < 0 ? '<0' : ($b * 10) ?></span><?php endforeach; ?></div>
                <p class="hint" style="margin: 4px 0 0; text-align: center;">Score, % of full marks</p>
            </div>
            <details class="rp-table-toggle"><summary>Show as a table</summary>
                <div class="table-wrap"><table class="table"><thead><tr><th>Score</th><th class="num">Tests</th></tr></thead><tbody>
                    <?php foreach ($spread as $b => $n): ?><tr><td><?= e($bucketLabel((int)$b)) ?></td><td class="num"><?= number_format($n) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            </details>
        </div>
    </div>

    <?php
    // Average score over time: a line with breaks where nothing was sat.
    $vals = array_values(array_filter(array_column($series, 'avg'), static fn($v) => $v !== null));
    $yMin = min(0.0, $vals ? floor(min($vals) / 10) * 10 : 0.0);
    $yMax = 100.0;
    $nPts = count($series);
    $xAt = static fn(int $i): float => $nPts > 1 ? ($i + .5) / $nPts * 1000 : 500;
    $yAt = static fn(float $v): float => 200 - ($v - $yMin) / ($yMax - $yMin) * 200;
    $segments = [];
    $seg = [];
    foreach ($series as $i => $p) {
        if ($p['avg'] === null) {
            if ($seg) { $segments[] = $seg; $seg = []; }
            continue;
        }
        $seg[] = [$xAt($i), $yAt((float)$p['avg'])];
    }
    if ($seg) { $segments[] = $seg; }
    $lastIdx = null;
    foreach ($series as $i => $p) { if ($p['avg'] !== null) { $lastIdx = $i; } }
    $base = $yAt(max(0.0, $yMin));
    ?>
    <?php if (count($vals) >= 2): ?>
    <div class="panel rp-card rc-anim">
        <div class="rp-chart-head">
            <div><h3>Average score each <?= e($unitWord) ?></h3><p>Of the full marks, across the tests finished that <?= e($unitWord) ?>. Gaps are <?= e($unitWord) ?>s with no tests.</p></div>
        </div>
        <div class="rp-chart-body">
            <div class="rl-wrap" data-line>
                <div class="rc-grid" aria-hidden="true"><?php foreach (array_unique(array_merge($yMin <= -20 ? [$yMin] : [], [0.0, 50.0, 100.0])) as $tk): ?><span style="bottom: <?= ($tk - $yMin) / ($yMax - $yMin) * 100 ?>%;"><em><?= e(number_format($tk, 0)) ?>%</em></span><?php endforeach; ?></div>
                <svg viewBox="0 0 1000 200" preserveAspectRatio="none" aria-hidden="true">
                    <?php foreach ($segments as $sg):
                        $d = 'M' . implode(' L', array_map(static fn($pt) => round($pt[0], 1) . ' ' . round($pt[1], 1), $sg));
                        $area = $d . ' L' . round(end($sg)[0], 1) . ' ' . round($base, 1) . ' L' . round($sg[0][0], 1) . ' ' . round($base, 1) . ' Z';
                    ?>
                        <path class="rl-area" d="<?= e($area) ?>"/>
                        <path class="rl-line" d="<?= e(count($sg) === 1 ? 'M' . round($sg[0][0] - 3, 1) . ' ' . round($sg[0][1], 1) . ' L' . round($sg[0][0] + 3, 1) . ' ' . round($sg[0][1], 1) : $d) ?>" vector-effect="non-scaling-stroke"/>
                    <?php endforeach; ?>
                </svg>
                <?php if ($lastIdx !== null): $lv = (float)$series[$lastIdx]['avg']; $lx = $xAt($lastIdx) / 10; $ly = ($lv - $yMin) / ($yMax - $yMin) * 100; ?>
                    <span class="rl-dot is-end" style="left: <?= $lx ?>%; top: <?= 100 - $ly ?>%;"></span>
                    <span class="rl-end<?= $lx > 85 ? ' is-left' : '' ?>" style="left: <?= $lx ?>%; top: <?= 100 - $ly ?>%;"><?= number_format($lv, 1) ?>%</span>
                <?php endif; ?>
                <span class="rl-hair" hidden></span>
                <span class="rl-dot rl-hover" hidden></span>
                <div class="rl-hits">
                    <?php foreach ($series as $i => $p): ?>
                        <span tabindex="0" data-x="<?= $xAt($i) / 10 ?>" data-y="<?= $p['avg'] !== null ? 100 - ($p['avg'] - $yMin) / ($yMax - $yMin) * 100 : '' ?>"
                              data-v="<?= e($p['avg'] !== null ? number_format($p['avg'], 1) . '% average' : 'No tests') ?>" data-l="<?= e($p['long'] . ($p['papers'] ? ' · ' . $p['papers'] . ($p['papers'] === 1 ? ' test' : ' tests') : '')) ?>"
                              aria-label="<?= e($p['long'] . ': ' . ($p['avg'] !== null ? number_format($p['avg'], 1) . '% average' : 'no tests')) ?>"></span>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="rc-x" aria-hidden="true"><?php foreach ($series as $i => $p): if ($i % $labelEvery !== 0) continue; ?><span style="left: <?= ($i + .5) / count($series) * 100 ?>%;"><?= e($p['short']) ?></span><?php endforeach; ?></div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($byChapter): ?>
    <div class="panel rp-card rc-anim">
        <div class="rp-chart-head">
            <div><h3>Chapters, weakest first</h3><p>Of the questions students chose to answer in each chapter, how many they got right.</p></div>
        </div>
        <div class="rp-chart-body">
            <div class="rb-list">
                <?php foreach (array_slice($byChapter, 0, 12) as $i => $row):
                    $ans = (int)$row['answered'];
                    $right = $ans > 0 ? (int)$row['correct'] / $ans * 100 : 0;
                ?>
                    <div class="rb-row" tabindex="0" style="--i: <?= $i ?>;"
                         data-v="<?= e($ans > 0 ? number_format($right, 0) . '% right' : 'None answered') ?>"
                         data-l="<?= e($row['name'] . ' · ' . number_format($ans) . ' answered · ' . $pct($row['wrong'], $ans) . ' wrong · ' . $pct((int)$row['served'] - $ans, $row['served']) . ' left blank') ?>">
                        <span class="rb-name"><?= e($row['name']) ?><small><?= number_format($ans) ?> answered of <?= number_format((int)$row['served']) ?></small></span>
                        <span class="rb-track"><?php if ($ans > 0): ?><i style="width: <?= max(0.5, $right) ?>%;"></i><?php endif; ?></span>
                        <span class="rb-val"><?= e($pct($row['correct'], $ans)) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if (count($byChapter) > 12): ?><p class="hint" style="margin: var(--space-3) 0 0;">The 12 weakest of <?= count($byChapter) ?> chapters. The table has every one.</p><?php endif; ?>
        </div>
        <details class="rp-table-toggle"><summary>Show every chapter as a table</summary>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Chapter</th><th class="num">Questions given</th><th class="num">Answered</th><th class="num">Right, of answered</th><th class="num">Wrong</th><th class="num">Left blank</th></tr></thead>
                    <tbody>
                        <?php foreach ($byChapter as $row): ?>
                            <tr>
                                <td><?= e($row['name']) ?></td>
                                <td class="num"><?= number_format((int)$row['served']) ?></td>
                                <td class="num"><?= number_format((int)$row['answered']) ?></td>
                                <td class="num"><strong><?= e($pct($row['correct'], $row['answered'])) ?></strong></td>
                                <td class="num"><?= e($pct($row['wrong'], $row['answered'])) ?></td>
                                <td class="num"><?= e($pct((int)$row['served'] - (int)$row['answered'], $row['served'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
    </div>
    <?php endif; ?>

    <?php if ($byCourse): ?>
        <div class="panel rp-card">
            <div class="panel-head">By course</div>
            <div class="panel-body">
                <p class="hint" style="margin: 0;">Finished papers in these dates, by the course they were sat for. Chapters and questions are what each course's students can practise now (its own chapters and any bank it offers); plan holders are users whose plan running today is for that course.</p>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Course</th><th class="num">Papers</th><th class="num">Students</th><th class="num">Average score</th><th class="num">Chapters</th><th class="num">Questions</th><th class="num">Plan holders</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ($byCourse as $bc): ?>
                            <tr>
                                <td><?= e($bc['label']) ?></td>
                                <td class="num"><?= number_format($bc['papers']) ?></td>
                                <td class="num"><?= number_format($bc['students']) ?></td>
                                <td class="num"><?= e($one($bc['avg_pct'])) ?></td>
                                <td class="num"><?= number_format($bc['chapters']) ?></td>
                                <td class="num"><?= number_format($bc['questions']) ?></td>
                                <td class="num"><?= number_format($bc['holders']) ?></td>
                                <td class="actions"><?php if ($bc['name'] !== ''): ?><a class="btn btn-sm" href="reports.php?<?= e(http_build_query(['course' => $bc['name']] + $qs)) ?>">Only this</a><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($suspects): ?>
        <div class="panel rp-card">
            <div class="panel-head">Answer key worth checking <span class="pill pill-warn" style="margin-left: 8px;"><?= count($suspects) ?></span></div>
            <div class="panel-body">
                <p class="hint" style="margin: 0;">
                    Questions answered by at least <?= OptionStats::MIN_ANSWERED ?> students where more of them chose one other
                    option than chose the key. Often the key is wrong; sometimes the question has a trap. Open it and decide.
                </p>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width: 70px;">ID</th>
                            <th>Question</th>
                            <th style="width: 180px;">Chapter</th>
                            <th class="num">Answered</th>
                            <th class="num">Chose the key</th>
                            <th class="num">Most chose</th>
                            <th class="actions no-print"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($suspects as $row): ?>
                            <tr>
                                <td class="num">#<?= (int)$row['id'] ?></td>
                                <td>
                                    <div style="max-height: 2.8em; overflow: hidden; line-height: 1.4;">
                                        <?= e(mb_substr(RichText::plain((string)$row['question']), 0, 200)) ?>
                                    </div>
                                </td>
                                <td><?= e($row['chapter_name'] ?: '—') ?></td>
                                <td class="num"><?= (int)$row['answered'] ?></td>
                                <td class="num">(<?= e(OptionStats::letters((string)$row['correct_options'])) ?>) <?= e($pct($row['key_count'], $row['answered'])) ?></td>
                                <td class="num"><strong>(<?= e(OptionStats::letters($row['top'])) ?>) <?= e($pct($row['top_count'], $row['answered'])) ?></strong></td>
                                <td class="actions no-print">
                                    <a class="btn btn-sm" href="<?= e(url('qbank/question_edit.php?id=' . (int)$row['id'])) ?>" target="_blank" rel="noopener">Open</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <div class="panel rp-card rc-anim">
        <div class="panel-head">Questions most students get wrong</div>
        <div class="panel-body">
            <p class="hint" style="margin: 0;">
                Only questions given to at least <?= REPORT_MIN_SEEN ?> students. A question nearly everybody gets
                wrong is either hard or has the wrong answer on record — worth opening to check which.
            </p>
        </div>
        <?php if (!$hardest): ?>
            <div class="panel-body">
                <p class="hint">No question has been given to <?= REPORT_MIN_SEEN ?> or more students in this period yet.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width: 70px;">ID</th>
                            <th>Question</th>
                            <th style="width: 180px;">Chapter</th>
                            <th class="num">Given to</th>
                            <th class="num">Right</th>
                            <th class="num">Wrong</th>
                            <th class="num">Blank</th>
                            <th>Answers chosen</th>
                            <th class="actions no-print"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($hardest as $row):
                            $ch = $choices[(int)$row['id']] ?? null;
                            $key = OptionStats::normalise((string)$row['correct_options']);
                            $rightPct = (int)$row['seen'] > 0 ? (int)$row['correct'] / (int)$row['seen'] * 100 : 0;
                        ?>
                            <tr>
                                <td class="num">#<?= (int)$row['id'] ?></td>
                                <td>
                                    <div style="max-height: 2.8em; overflow: hidden; line-height: 1.4;">
                                        <?= e(mb_substr(RichText::plain((string)$row['question']), 0, 200)) ?>
                                    </div>
                                </td>
                                <td><?= e($row['chapter_name'] ?: '—') ?></td>
                                <td class="num"><?= (int)$row['seen'] ?></td>
                                <td class="num" style="white-space: nowrap;"><span class="rp-meter" aria-hidden="true"><i style="width: <?= $rightPct ?>%;"></i></span><strong><?= e($pct($row['correct'], $row['seen'])) ?></strong></td>
                                <td class="num"><?= e($pct($row['wrong'], $row['seen'])) ?></td>
                                <td class="num"><?= e($pct($row['skipped'], $row['seen'])) ?></td>
                                <td class="option-spread">
                                    <?php if ($row['question_type'] === 'numerical' || $ch === null): ?>
                                        <span class="hint">—</span>
                                    <?php else: ?>
                                        <?php foreach (array_slice($ch['counts'], 0, 4, true) as $ans => $n): ?>
                                            <span class="<?= (string)$ans === $key ? 'pill pill-ok' : 'pill' ?>"
                                                  title="<?= (string)$ans === $key ? 'The key' : '' ?>">(<?= e(OptionStats::letters((string)$ans)) ?>) <?= e($pct($n, $ch['answered'])) ?><?= (string)$ans === $key ? ' ✓' : '' ?></span>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </td>
                                <td class="actions no-print">
                                    <a class="btn btn-sm" href="<?= e(url('qbank/question_edit.php?id=' . (int)$row['id'])) ?>" target="_blank" rel="noopener">Open</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="panel rp-card rc-anim">
        <div class="panel-head rp-find">
            <span>Students</span>
            <input type="search" class="form-control no-print" id="rp-student-q" placeholder="Find a student" aria-label="Find a student">
        </div>
        <div class="panel-body">
            <p class="hint" style="margin: 0;">
                Grouped by name and phone number as typed. The same student spelling their name two ways appears twice.<?= count($students) === 100 ? ' Showing the 100 most recent; the download has every test.' : '' ?>
            </p>
        </div>
        <div class="table-wrap">
            <table class="table" id="rp-students">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Phone</th>
                        <th class="num">Tests</th>
                        <th class="num">Average</th>
                        <th class="num">Best</th>
                        <th>Last test</th>
                        <th class="actions no-print"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($students as $row): ?>
                        <tr data-text="<?= e(mb_strtolower((string)$row['student_name'] . ' ' . (string)$row['phone'])) ?>">
                            <td><?= e($row['student_name']) ?></td>
                            <td><?= e($row['phone'] ?: '—') ?></td>
                            <td class="num"><?= (int)$row['attempts'] ?></td>
                            <td class="num" style="white-space: nowrap;"><?php if ($row['avg_pct'] !== null): ?><span class="rp-meter" aria-hidden="true"><i style="width: <?= max(0, min(100, (float)$row['avg_pct'])) ?>%;"></i></span><?php endif; ?><?= e($one($row['avg_pct'])) ?></td>
                            <td class="num"><?= e($one($row['best_pct'])) ?></td>
                            <td><?= e(fmt_datetime($row['last_at'])) ?></td>
                            <td class="actions no-print">
                                <a class="btn btn-sm" href="<?= e(url('admin/attempts.php?q=' . urlencode((string)$row['student_name']))) ?>">Their tests</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php endif; ?>

<div class="rc-tip" id="rc-tip" role="status" hidden></div>
<script src="<?= e(asset_url('assets/js/report-charts.js')) ?>"></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
