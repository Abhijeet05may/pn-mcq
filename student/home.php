<?php
/**
 * A signed-in student's dashboard: the test they left running, what is
 * open or coming up, how they are doing, and every paper they have sat.
 *
 * Laid out for a phone first, as most students open it on one: cards
 * in a single column and a tab bar at the bottom. On a wide screen the
 * same cards sit in a centred column.
 *
 * Guests never see it. Their attempts carry no account, and a name
 * typed into a form is not enough to show anybody a history.
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
$studentId = Student::id();
if ($studentId === null) {
    redirect('student/select.php');
}
$me = $_SESSION['student'];
// Where the institute hides results, this page must not show them by
// another route: no scores, percentages, trend or weak chapters.
$showResult = get_setting('show_result_to_student') === '1';

Attempt::expireStale();

$running = null;
foreach (Db::all(
    "SELECT * FROM quiz_attempts WHERE student_id = ? AND status = 'in_progress' ORDER BY started_at DESC LIMIT 3",
    [$studentId]
) as $row) {
    if (Attempt::acceptsAnswers($row)) {
        $running = $row;
        break;
    }
}
if ($running) {
    $running['title'] = $running['chapter_id']
        ? (Db::value('SELECT name FROM chapters WHERE id = ?', [(int)$running['chapter_id']]) ?: 'Practice') . ' practice'
        : (Db::value('SELECT name FROM exam_patterns WHERE id = ?', [(int)$running['pattern_id']]) ?: 'Mock test');
    $running['answered'] = (int)Db::value(
        "SELECT COUNT(*) FROM attempt_answers
          WHERE attempt_id = ? AND answer_value IS NOT NULL AND answer_value <> ''",
        [(int)$running['id']]
    );
}

$history = Db::all(
    "SELECT a.id, a.mode, a.status, a.score, a.max_score, a.started_at, a.submitted_at,
            a.total_questions, a.correct_count, a.wrong_count, a.attempted_count,
            p.name AS pattern_name, c.name AS chapter_name
       FROM quiz_attempts a
       LEFT JOIN exam_patterns p ON p.id = a.pattern_id
       LEFT JOIN chapters c ON c.id = a.chapter_id
      WHERE a.student_id = ? AND a.status <> 'in_progress'
      ORDER BY a.started_at DESC
      LIMIT 30",
    [$studentId]
);

$stats = Db::one(
    "SELECT COUNT(*) AS taken,
            AVG(CASE WHEN max_score > 0 THEN 100 * score / max_score END) AS avg_pct,
            COALESCE(SUM(correct_count), 0)   AS correct,
            COALESCE(SUM(attempted_count), 0) AS attempted
       FROM quiz_attempts
      WHERE student_id = ? AND status <> 'in_progress'",
    [$studentId]
);
$accuracy = (int)$stats['attempted'] > 0
    ? (int)round(100 * (int)$stats['correct'] / (int)$stats['attempted'])
    : null;

// The last six scored tests, oldest first, as percentages.
$trend = array_reverse(array_values(array_filter(
    array_map(static fn(array $a): ?int => (float)$a['max_score'] > 0
        ? (int)round(100 * (float)$a['score'] / (float)$a['max_score']) : null, array_slice($history, 0, 6)),
    static fn($v) => $v !== null
)));

// The chapters to go back to: lowest share of fully correct answers,
// among chapters with enough answers to mean something.
$weak = Db::all(
    "SELECT c.name, COUNT(*) AS attempted, SUM(aa.result = 'correct') AS correct
       FROM attempt_answers aa
       JOIN quiz_attempts a ON a.id = aa.attempt_id
       JOIN questions q     ON q.id = aa.question_id
       JOIN chapters c      ON c.id = q.chapter_id
      WHERE a.student_id = ? AND a.status <> 'in_progress'
        AND aa.result <> 'unattempted'
      GROUP BY c.id, c.name
     HAVING attempted >= 3
      ORDER BY SUM(aa.result = 'correct') / COUNT(*) ASC, attempted DESC
      LIMIT 5",
    [$studentId]
);

// Mock papers with a timetable that are open now or open later.
$scheduled = array_values(array_filter(Pattern::active('mock'), static fn(array $p): bool =>
    (!empty($p['opens_at']) || !empty($p['closes_at']))
    && (empty($p['closes_at']) || strtotime((string)$p['closes_at']) > time())));

function home_title(array $a): string
{
    if ($a['mode'] === 'mock') {
        return $a['pattern_name'] ?: 'Mock test';
    }
    return ($a['chapter_name'] ?: 'Practice') . ' practice';
}

function home_pct(array $a): ?int
{
    return (float)$a['max_score'] > 0 ? (int)round(100 * (float)$a['score'] / (float)$a['max_score']) : null;
}

/** "1:42:10" for a running clock. */
function home_clock(int $s): string
{
    return sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
}

/** Points for the trend line in a $w x $h box: 0% on the base line, 100% on the dashed one. */
function home_trend_points(array $pcts, int $w, int $h): array
{
    $n = count($pcts);
    $base = $h - 14;
    $span = $base - 10;
    $pts = [];
    foreach ($pcts as $i => $p) {
        $x = $n === 1 ? $w / 2 : 16 + $i * (($w - 32) / ($n - 1));
        $y = $base - max(0, min(100, $p)) * $span / 100;
        $pts[] = [round($x, 1), round($y, 1), $p];
    }
    return $pts;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <style>
        body {
            font-family: var(--font-ui);
            background: var(--s-page);
            color: var(--s-ink);
            margin: 0;
            /* Room for the phone tab bar, which is fixed to the bottom. */
            padding-bottom: 76px;
        }

        /* ---- top bar ------------------------------------------------ */
        .topbar {
            position: sticky; top: 0; z-index: 10;
            background: var(--s-card); border-bottom: 1px solid var(--s-line);
        }
        .topbar-in {
            max-width: 1180px; margin: 0 auto; box-sizing: border-box;
            display: flex; align-items: center; gap: 10px; padding: 10px 16px;
        }
        .topbar img { max-height: 32px; max-width: 120px; }
        .brand { font-weight: 700; font-size: 16px; }
        .topnav { display: none; }
        .topbar form { margin-left: auto; }

        /* ---- layout ------------------------------------------------- */
        /* Phone: one column, in the order the children are given an
           `order`. The two column wrappers dissolve (display: contents)
           so their cards can be interleaved. Desktop: they become real
           columns. */
        .wrap {
            max-width: 560px; margin: 0 auto; padding: 16px; box-sizing: border-box;
            display: flex; flex-direction: column; gap: 14px;
        }
        .col { display: contents; }
        .o-hello    { order: 1; }
        .o-running  { order: 2; }
        .o-stats    { order: 3; }
        .o-trend    { order: 4; }
        .o-upcoming { order: 5; }
        .o-actions  { order: 6; }
        .o-weak     { order: 7; }
        .o-past     { order: 8; }
        /* Name, roll and batch are already in the greeting on a phone. */
        .card.o-profile { display: none; }
        .trend svg.trend-wide { display: none; }

        /* ---- pieces ------------------------------------------------- */
        .hello-sm { font-size: 14px; color: var(--s-ink-dim); }
        .hello-name { font-size: 22px; font-weight: 700; margin: 2px 0; }
        .hello-sub { font-size: 13px; color: var(--s-ink-dim); }
        .hello-actions { display: none; }
        .card {
            background: var(--s-card); border: 1px solid var(--s-line);
            border-radius: var(--s-radius-lg); padding: 14px;
        }
        .label {
            font-size: 12px; font-weight: 600; color: var(--s-ink-dim);
            text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 8px;
        }
        .running {
            background: var(--s-warn-soft); border: 1px solid var(--s-warn);
            border-radius: var(--s-radius-lg); padding: 14px;
            display: flex; flex-direction: column; gap: 8px;
        }
        .running .label { color: var(--s-warn); margin: 0; }
        .running-title { font-weight: 600; }
        .running-meta { font-size: 14px; color: var(--s-ink-dim); }
        .pair { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .pair form { margin: 0; }
        .btn {
            display: flex; align-items: center; justify-content: center; width: 100%;
            min-height: var(--s-tap-min); padding: 0 14px; box-sizing: border-box;
            border-radius: var(--s-radius); border: 1px solid var(--s-primary);
            background: var(--s-primary); color: var(--s-on-primary);
            font: inherit; font-weight: 600; text-decoration: none; cursor: pointer; white-space: nowrap;
        }
        .btn:hover { background: var(--s-primary-hover); }
        .btn-quiet { background: var(--s-card); color: var(--s-ink); border-color: var(--s-line); }
        .btn-quiet:hover { background: var(--s-sunken); }
        .btn-outline { background: var(--s-card); color: var(--s-primary); }
        .btn-outline:hover { background: var(--s-primary-soft); }
        .btn-sm { min-height: 36px; width: auto; font-size: 14px; }
        .stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
        .stat { background: var(--s-card); border: 1px solid var(--s-line); border-radius: var(--s-radius-lg); padding: 10px; }
        .stat-val { font-size: 20px; font-weight: 700; }
        .stat-lbl { font-size: 12px; color: var(--s-ink-dim); }
        .trend svg { width: 100%; height: auto; display: block; }
        .trend .axis { stroke: var(--s-line); }
        .trend .line { fill: none; stroke: var(--s-primary); stroke-width: 2.5; }
        .trend .dot { fill: var(--s-card); stroke: var(--s-primary); stroke-width: 2; }
        .trend text { font-size: 10px; fill: var(--s-ink-dim); font-family: var(--font-ui); }
        .row {
            background: var(--s-card); border: 1px solid var(--s-line); border-radius: var(--s-radius-lg);
            padding: 12px; display: flex; justify-content: space-between; align-items: center; gap: 10px;
        }
        .row-title { font-weight: 600; }
        .row-sub { font-size: 13px; color: var(--s-ink-dim); }
        .pill { font-size: 12px; font-weight: 600; padding: 4px 10px; border-radius: 999px; white-space: nowrap;
                background: var(--s-sunken); color: var(--s-ink); text-decoration: none; }
        .pill-live { background: var(--s-primary-soft); color: var(--s-primary); }
        .stack { display: flex; flex-direction: column; gap: 8px; }
        .list { list-style: none; margin: 0; padding: 0; }
        .list li { display: flex; justify-content: space-between; align-items: center; gap: 10px;
                   padding: 10px 0; border-bottom: 1px solid var(--s-line-soft); }
        .list li:last-child { border-bottom: none; }
        .acc { display: flex; align-items: center; gap: 8px; font-size: 14px; white-space: nowrap; }
        .acc-bar { width: 70px; height: 6px; border-radius: 3px; background: var(--s-line-soft); overflow: hidden; }
        .acc-bar span { display: block; height: 100%; background: var(--s-primary); }
        .hist-title { font-size: 14px; font-weight: 600; }
        .hist-sub { font-size: 12px; color: var(--s-ink-dim); }
        .hist-right { display: flex; align-items: center; gap: 10px; }
        .hist-score { font-size: 14px; font-weight: 600; white-space: nowrap; }
        .muted { color: var(--s-ink-dim); font-size: 14px; margin: 0; }
        .notice { padding: 10px 14px; border-radius: var(--s-radius);
                  background: var(--s-warn-soft); border-left: 4px solid var(--s-danger); }
        .empty-start { display: flex; flex-direction: column; gap: 10px; }
        .profile { display: flex; flex-direction: column; align-items: center; text-align: center; gap: 6px; }
        .profile img { width: 64px; height: 64px; border-radius: 50%; background: var(--s-sunken); }
        .profile-name { font-weight: 700; font-size: 17px; }
        .profile dl { width: 100%; margin: 8px 0 0; display: grid; grid-template-columns: auto 1fr; gap: 6px 12px;
                      font-size: 14px; text-align: left; border-top: 1px solid var(--s-line-soft); padding-top: 10px; }
        .profile dt { color: var(--s-ink-dim); }
        .profile dd { margin: 0; text-align: right; overflow-wrap: anywhere; }

        .tabbar {
            position: fixed; left: 0; right: 0; bottom: 0; z-index: 10;
            display: grid; grid-template-columns: repeat(4, 1fr);
            background: var(--s-card); border-top: 1px solid var(--s-line);
            padding: 4px 4px calc(6px + env(safe-area-inset-bottom));
        }
        .tabbar a, .topnav a {
            display: flex; align-items: center; gap: 6px; color: var(--s-ink-dim); text-decoration: none;
        }
        .tabbar a {
            min-height: var(--s-tap-min); flex-direction: column; justify-content: center; gap: 2px; font-size: 11px;
        }
        .tabbar a[aria-current="page"], .topnav a[aria-current="page"] { color: var(--s-primary); font-weight: 700; }
        .tabbar svg { width: 22px; height: 22px; }
        .inline { display: inline; margin: 0; }

        /* ---- desktop ------------------------------------------------ */
        @media (min-width: 900px) {
            body { padding-bottom: 0; }
            .tabbar { display: none; }
            .topbar-in { padding: 10px 24px; gap: 24px; }
            .topnav { display: flex; gap: 4px; }
            .topnav a { padding: 8px 12px; border-radius: var(--s-radius); font-size: 14px; }
            .topnav a:hover { background: var(--s-sunken); color: var(--s-ink); }
            .topnav a[aria-current="page"] { background: var(--s-primary-soft); }
            .topnav svg { width: 18px; height: 18px; }

            .wrap {
                max-width: 1180px; padding: 28px 24px 40px;
                display: grid; grid-template-columns: minmax(0, 2fr) minmax(280px, 1fr);
                gap: 20px; align-items: start;
            }
            .o-hello {
                grid-column: 1 / -1;
                display: flex; align-items: flex-end; justify-content: space-between; gap: 16px;
            }
            .hello-name { font-size: 26px; }
            .hello-actions { display: flex; gap: 10px; }
            .hello-actions .btn { width: auto; padding: 0 20px; }
            .o-actions { display: none; }
            /* After the greeting, which keeps order 1. */
            .col { display: flex; flex-direction: column; gap: 16px; min-width: 0; order: 2; }
            .card.o-profile { display: flex; }
            .trend svg.trend-narrow { display: none; }
            .trend svg.trend-wide { display: block; }
            .stats { gap: 12px; }
            .stat { padding: 16px; }
            .stat-val { font-size: 26px; }
            .stat-lbl { font-size: 13px; }
            .card, .running { padding: 18px; }
            .running { flex-direction: row; align-items: center; justify-content: space-between; gap: 16px; }
            .running .pair { width: 280px; flex: none; }
        }
    </style>
</head>
<body>
<?php
$nav = [
    ['Home',     'student/home.php',              '<path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>', true],
    ['Practice', 'student/select.php?mode=practice', '<path d="M4 5h16M4 12h16M4 19h10"/>', false],
    ['Mocks',    'student/select.php?mode=mock',  '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2 2M9 2h6"/>', false],
    ['Results',  '#results',                       '<path d="M5 20V10M12 20V4M19 20v-7"/>', false],
];
$navLink = static function (array $n): string {
    [$label, $href, $icon, $current] = $n;
    return '<a href="' . e(str_starts_with($href, '#') ? $href : url($href)) . '"' . ($current ? ' aria-current="page"' : '') . '>'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">' . $icon . '</svg>'
        . e($label) . '</a>';
};
?>
<header class="topbar">
    <div class="topbar-in">
        <?php if (brand_logo_url()): ?>
            <img src="<?= e(brand_logo_url()) ?>" alt="">
        <?php endif; ?>
        <span class="brand"><?= e(brand_name()) ?></span>
        <nav class="topnav" aria-label="Student menu">
            <?php foreach ($nav as $n) echo $navLink($n); ?>
        </nav>
        <form method="post" action="logout.php" class="inline">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-quiet btn-sm">Sign out</button>
        </form>
    </div>
</header>

<main class="wrap">
    <?php foreach (flash_take() as $f): ?>
        <div class="notice o-hello"><?= e($f['text']) ?></div>
    <?php endforeach; ?>

    <div class="o-hello">
        <div>
            <div class="hello-sm">Welcome back,</div>
            <div class="hello-name"><?= e($me['name']) ?></div>
            <div class="hello-sub">
                <?= !empty($me['batch']) ? 'Batch: ' . e($me['batch']) . ' · ' : '' ?>Roll <?= e($me['roll_no']) ?>
            </div>
        </div>
        <div class="hello-actions">
            <a class="btn" href="<?= e(url('student/select.php?mode=practice')) ?>">+ Start practice</a>
            <a class="btn btn-outline" href="<?= e(url('student/select.php?mode=mock')) ?>">Mock papers</a>
        </div>
    </div>

    <div class="col">
        <?php if ($running): ?>
            <section class="running o-running" aria-label="Test in progress">
                <div>
                    <div class="label">Test in progress</div>
                    <div class="running-title"><?= e($running['title']) ?></div>
                    <div class="running-meta">
                        <?= e(home_clock(Attempt::secondsLeft($running))) ?> left ·
                        <?= (int)$running['answered'] ?> / <?= (int)$running['total_questions'] ?> answered
                    </div>
                </div>
                <div class="pair">
                    <form method="post" action="open_attempt.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int)$running['id'] ?>">
                        <button type="submit" class="btn">Resume</button>
                    </form>
                    <form method="post" action="end_attempt.php"
                          onsubmit="return confirm('Submit this test as it stands? Unanswered questions score nothing, and it cannot be reopened.');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int)$running['id'] ?>">
                        <button type="submit" class="btn btn-quiet">End test</button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($showResult): ?>
            <div class="stats o-stats">
                <div class="stat"><div class="stat-val"><?= (int)$stats['taken'] ?></div><div class="stat-lbl">Tests taken</div></div>
                <div class="stat"><div class="stat-val"><?= $stats['avg_pct'] !== null ? (int)round((float)$stats['avg_pct']) . '%' : '—' ?></div><div class="stat-lbl">Average score</div></div>
                <div class="stat"><div class="stat-val"><?= $accuracy !== null ? $accuracy . '%' : '—' ?></div><div class="stat-lbl">Accuracy</div></div>
            </div>

            <section class="card trend o-trend" aria-label="Score trend">
                <div class="label">Score trend<?= count($trend) >= 2 ? ' (last ' . count($trend) . ' tests)' : '' ?></div>
                <?php if (count($trend) < 2): ?>
                    <p class="muted">Your scores are drawn here as a line once you have finished two tests.</p>
                <?php else:
                    // Two drawings, one per layout: a single SVG scaled up
                    // to a desktop column turns its labels into headlines.
                    foreach ([['trend-narrow', 300, 84], ['trend-wide', 640, 120]] as [$cls, $w, $h]):
                        $pts = home_trend_points($trend, $w, $h); ?>
                        <svg class="<?= $cls ?>" viewBox="0 0 <?= $w ?> <?= $h ?>" role="img"
                             aria-label="Scores, oldest first: <?= e(implode('%, ', $trend)) ?>%">
                            <line class="axis" x1="0" y1="<?= $h - 14 ?>" x2="<?= $w ?>" y2="<?= $h - 14 ?>"/>
                            <line class="axis" x1="0" y1="10" x2="<?= $w ?>" y2="10" stroke-dasharray="3 4"/>
                            <polyline class="line" points="<?= e(implode(' ', array_map(static fn($p) => $p[0] . ',' . $p[1], $pts))) ?>"/>
                            <?php foreach ($pts as $p): ?>
                                <circle class="dot" cx="<?= $p[0] ?>" cy="<?= $p[1] ?>" r="3.5"/>
                                <text x="<?= $p[0] ?>" y="<?= max(8, $p[1] - 7) ?>" text-anchor="middle"><?= (int)$p[2] ?>%</text>
                            <?php endforeach; ?>
                        </svg>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="card o-past" id="results" aria-label="Past tests">
            <div class="label">Past tests</div>
            <?php if (!$history): ?>
                <div class="empty-start">
                    <p class="muted">No tests yet. Start with a short chapter practice; your score, accuracy and trend fill in from there.</p>
                </div>
            <?php else: ?>
                <ul class="list">
                    <?php foreach ($history as $a): $pct = home_pct($a); ?>
                        <li>
                            <div>
                                <div class="hist-title"><?= e(home_title($a)) ?></div>
                                <div class="hist-sub">
                                    <?= e(date('d M Y', (int)strtotime((string)$a['started_at']))) ?>
                                    <?= $a['status'] === 'expired' ? ' · time ran out' : '' ?>
                                </div>
                            </div>
                            <div class="hist-right">
                                <?php if ($showResult): ?>
                                    <span class="hist-score"><?= e((string)(float)$a['score']) ?>/<?= e((string)(float)$a['max_score']) ?><?= $pct !== null ? ' · ' . $pct . '%' : '' ?></span>
                                <?php endif; ?>
                                <form method="post" action="open_attempt.php" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                    <button type="submit" class="btn btn-quiet btn-sm">View</button>
                                </form>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>

    <div class="col">
        <section class="card profile o-profile" aria-label="My details">
            <img src="<?= e(avatar_url()) ?>" alt="">
            <div class="profile-name"><?= e($me['name']) ?></div>
            <dl>
                <dt>Roll no.</dt><dd><?= e($me['roll_no']) ?></dd>
                <?php if (!empty($me['batch'])): ?><dt>Batch</dt><dd><?= e($me['batch']) ?></dd><?php endif; ?>
                <?php if (!empty($me['phone'])): ?><dt>Phone</dt><dd><?= e($me['phone']) ?></dd><?php endif; ?>
                <?php if (!empty($me['email'])): ?><dt>Email</dt><dd><?= e($me['email']) ?></dd><?php endif; ?>
            </dl>
        </section>

        <section class="card stack o-upcoming" aria-label="Upcoming tests">
            <div class="label" style="margin: 0;">Upcoming</div>
            <?php if (!$scheduled): ?>
                <p class="muted">No scheduled tests right now. Mock papers are open any time.</p>
            <?php endif; ?>
            <?php foreach ($scheduled as $p):
                $isOpen = empty($p['opens_at']) || strtotime((string)$p['opens_at']) <= time();
                $why    = Pattern::closedReason($p, $me['phone'] ?? null, $studentId); ?>
                <div class="row">
                    <div>
                        <div class="row-title"><?= e($p['name']) ?></div>
                        <div class="row-sub"><?= e((string)Pattern::scheduleLabel($p)) ?> · <?= (int)$p['duration_min'] ?> min</div>
                        <?php if ($why !== null && $isOpen): ?>
                            <div class="row-sub"><?= e($why) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php if ($isOpen && $why === null): ?>
                        <a class="pill pill-live" href="<?= e(url('student/select.php?mode=mock')) ?>">Open now</a>
                    <?php else: ?>
                        <span class="pill"><?= $isOpen ? 'Done' : 'Soon' ?></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </section>

        <div class="pair o-actions">
            <a class="btn" href="<?= e(url('student/select.php?mode=practice')) ?>">+ Start practice</a>
            <a class="btn btn-outline" href="<?= e(url('student/select.php?mode=mock')) ?>">Mock papers</a>
        </div>

        <?php if ($showResult): ?>
            <section class="card o-weak" aria-label="Chapters to revise">
                <div class="label">Chapters to revise</div>
                <?php if (!$weak): ?>
                    <p class="muted">Shown once you have answered at least three questions from a chapter.</p>
                <?php else: ?>
                    <ul class="list">
                        <?php foreach ($weak as $w):
                            $acc = (int)round(100 * (int)$w['correct'] / max(1, (int)$w['attempted'])); ?>
                            <li>
                                <span><?= e($w['name']) ?></span>
                                <span class="acc"><span class="acc-bar" aria-hidden="true"><span style="width: <?= $acc ?>%"></span></span><?= $acc ?>%</span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</main>

<nav class="tabbar" aria-label="Student menu">
    <?php foreach ($nav as $n) echo $navLink($n); ?>
</nav>
</body>
</html>
