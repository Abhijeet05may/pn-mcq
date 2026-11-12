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
    $running['title'] = Attempt::title($running);
    $running['answered'] = (int)Db::value(
        "SELECT COUNT(*) FROM attempt_answers
          WHERE attempt_id = ? AND answer_value IS NOT NULL AND answer_value <> ''",
        [(int)$running['id']]
    );
}

$history = Db::all(
    "SELECT a.id, a.mode, a.status, a.score, a.max_score, a.started_at, a.submitted_at,
            a.total_questions, a.correct_count, a.wrong_count, a.attempted_count, a.chapter_ids,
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

$myBatchId = (int)Db::value('SELECT batch_id FROM students WHERE id = ?', [$studentId]) ?: null;
$notices = Db::all(
    "SELECT title, body, created_at FROM announcements
      WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > NOW())
        AND (batch_id IS NULL OR batch_id = ?)
      ORDER BY created_at DESC LIMIT 5",
    [$myBatchId ?? 0]
);
$assigned  = Pattern::assignedTo($studentId);
$goal      = (int)Db::value('SELECT daily_goal FROM students WHERE id = ?', [$studentId]) ?: 20;
$today     = StudentStats::answeredToday($studentId);
$streak    = StudentStats::streak($studentId);
$toRevise  = $showResult ? count(Notebook::items($studentId, 'mistakes', null, 2000)) : 0;
$answeredDoubts = (int)Db::value(
    "SELECT COUNT(*) FROM doubts WHERE student_id = ? AND status = 'answered' AND replied_at >= NOW() - INTERVAL 14 DAY",
    [$studentId]
);

// What this account includes (lib/Access.php).
$progressOn = Access::allows('progress');
$testsLeft  = Access::testsLeft();

function home_title(array $a): string
{
    if ($a['mode'] === 'mock') {
        return $a['pattern_name'] ?: 'Mock test';
    }
    return Attempt::chapterLabel($a['chapter_name'], $a['chapter_ids'] ?? null) . ' practice';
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
require_once __DIR__ . '/../includes/student_shell.php';
ob_start(); ?>
<style>
    /* Phone: one column in this order. The two column wrappers dissolve
       (display: contents) so their cards can interleave. */
    .home .col { display: contents; }
    .o-hello { order: 1; } .o-notices { order: 2; } .o-running { order: 3; } .o-assigned { order: 4; }
    .o-goal { order: 5; } .o-stats { order: 6; } .o-trend { order: 7; } .o-links { order: 8; }
    .o-upcoming { order: 9; } .o-actions { order: 10; } .o-weak { order: 11; } .o-past { order: 12; }
    .s-card.o-profile { display: none; }
    .hello-actions { display: none; }
    .running {
        background: var(--s-warn-soft); border: 1px solid var(--s-warn);
        border-radius: var(--s-radius-lg); padding: 14px; display: flex; flex-direction: column; gap: 10px;
    }
    .running .s-label { color: var(--s-warn); margin: 0 0 2px; }
    .trend svg { width: 100%; height: auto; display: block; }
    .trend svg.trend-wide { display: none; }
    .trend .axis { stroke: var(--s-line); }
    .trend .line { fill: none; stroke: var(--s-primary); stroke-width: 2.5; }
    .trend .dot { fill: var(--s-card); stroke: var(--s-primary); stroke-width: 2; }
    .trend text { font-size: 10px; fill: var(--s-ink-dim); font-family: var(--font-ui); }
    .profile { flex-direction: column; align-items: center; text-align: center; gap: 6px; }
    .profile img { width: 64px; height: 64px; border-radius: 50%; background: var(--s-sunken); }
    .profile dl { width: 100%; margin: 8px 0 0; display: grid; grid-template-columns: auto 1fr; gap: 6px 12px;
                  font-size: 14px; text-align: left; border-top: 1px solid var(--s-line-soft); padding-top: 10px; }
    .profile dt { color: var(--s-ink-dim); }
    .profile dd { margin: 0; text-align: right; overflow-wrap: anywhere; }
    @media (min-width: 900px) {
        .home { display: grid; grid-template-columns: minmax(0, 2fr) minmax(280px, 1fr); align-items: start; }
        .o-hello { grid-column: 1 / -1; }
        .hello-actions { display: flex; }
        .o-actions { display: none; }
        .home .col { display: flex; flex-direction: column; gap: 16px; min-width: 0; order: 2; }
        .s-card.o-profile { display: flex; }
        .running { flex-direction: row; align-items: center; justify-content: space-between; gap: 16px; padding: 18px; }
        .running .s-pair { width: 280px; flex: none; }
        .trend svg.trend-narrow { display: none; }
        .trend svg.trend-wide { display: block; }
    }
</style>
<?php
student_shell_start('Dashboard', 'home', ['head' => ob_get_clean()]);
?>
<main class="s-main home">
    <div class="s-head-row o-hello">
        <div class="s-head">
            <p>Welcome back,</p>
            <h1><?= e($me['name']) ?></h1>
            <p class="s-small"><?= !empty($me['batch']) ? 'Batch: ' . e($me['batch']) . ' · ' : '' ?>Roll <?= e($me['roll_no']) ?></p>
        </div>
        <div class="s-head-actions hello-actions">
            <a class="s-btn" href="<?= e(url('student/select.php?mode=practice')) ?>">+ Start practice</a>
            <a class="s-btn outline" href="<?= e(url('student/select.php?mode=mock')) ?>">Mock papers</a>
        </div>
    </div>

    <div class="col">
        <?php if ($notices): ?>
            <section class="s-card o-notices" aria-label="Notices" style="border-left: 4px solid var(--s-primary);">
                <div class="s-label">Notices</div>
                <ul class="s-list">
                    <?php foreach ($notices as $n): ?>
                        <li style="display: block;">
                            <div class="s-row-title"><?= e($n['title']) ?></div>
                            <?php if ($n['body']): ?><div class="s-small" style="white-space: pre-wrap; color: var(--s-ink);"><?= e($n['body']) ?></div><?php endif; ?>
                            <div class="s-small"><?= e(fmt_datetime($n['created_at'])) ?></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($running): ?>
            <section class="running o-running" aria-label="Test in progress">
                <div>
                    <div class="s-label">Test in progress</div>
                    <div class="s-row-title"><?= e($running['title']) ?></div>
                    <div class="s-small">
                        <?= e(home_clock(Attempt::secondsLeft($running))) ?> left ·
                        <?= (int)$running['answered'] ?> / <?= (int)$running['total_questions'] ?> answered
                    </div>
                </div>
                <div class="s-pair">
                    <form method="post" action="open_attempt.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int)$running['id'] ?>">
                        <button type="submit" class="s-btn">Resume</button>
                    </form>
                    <form method="post" action="end_attempt.php"
                          onsubmit="return confirm('Submit this test as it stands? Unanswered questions score nothing, and it cannot be reopened.');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int)$running['id'] ?>">
                        <button type="submit" class="s-btn quiet">End test</button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($assigned): ?>
            <section class="s-card o-assigned" aria-label="Tests set for you" style="display: flex; flex-direction: column; gap: 8px;">
                <div class="s-label" style="margin: 0;">Set for you</div>
                <?php foreach ($assigned as $p):
                    $late = $p['due_at'] && strtotime($p['due_at']) < time(); ?>
                    <a class="s-row" href="<?= e(url('student/instructions.php?mode=mock&pattern_id=' . (int)$p['id'] . '&category=' . urlencode((string)($p['category'] ?: Db::value('SELECT category FROM chapters WHERE is_visible = 1 LIMIT 1'))))) ?>">
                        <div>
                            <div class="s-row-title"><?= e($p['name']) ?></div>
                            <div class="s-row-sub"><?= (int)$p['duration_min'] ?> min<?= $p['due_at'] ? ' · due ' . e(fmt_datetime($p['due_at'])) : '' ?></div>
                        </div>
                        <span class="s-pill <?= $late ? 'bad' : 'live' ?>"><?= $late ? 'Overdue' : 'Start' ?></span>
                    </a>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <section class="s-card o-goal" aria-label="Daily goal">
            <div style="display: flex; justify-content: space-between; align-items: baseline; gap: 10px;">
                <div class="s-label" style="margin: 0;">Today</div>
                <span class="s-small"><?= $streak > 0 ? 'Streak: ' . $streak . ' day' . ($streak === 1 ? '' : 's') . ' in a row' : 'Answer a question today to start a streak' ?></span>
            </div>
            <div style="display: flex; align-items: center; gap: 12px; margin-top: 8px;">
                <span class="s-bar" style="flex: 1; height: 10px; border-radius: 5px;" aria-hidden="true"><span style="width: <?= min(100, (int)round(100 * $today / max(1, $goal))) ?>%;<?= $today >= $goal ? ' background: var(--s-ok);' : '' ?>"></span></span>
                <b style="white-space: nowrap;"><?= $today ?> / <?= $goal ?></b>
            </div>
            <p class="s-small" style="margin: 6px 0 0;"><?= $today >= $goal ? 'Goal reached for today. Well done.' : ($goal - $today) . ' more questions to reach today\'s goal. ' ?><a href="<?= e(url('student/profile.php')) ?>">Change goal</a></p>
        </section>

        <?php if ($showResult): ?>
            <div class="s-stats o-stats">
                <div class="s-stat"><div class="s-stat-val"><?= (int)$stats['taken'] ?></div><div class="s-stat-lbl">Tests taken</div></div>
                <div class="s-stat"><div class="s-stat-val"><?= $stats['avg_pct'] !== null ? (int)round((float)$stats['avg_pct']) . '%' : '—' ?></div><div class="s-stat-lbl">Average score</div></div>
                <div class="s-stat"><div class="s-stat-val"><?= $accuracy !== null ? $accuracy . '%' : '—' ?></div><div class="s-stat-lbl">Accuracy</div></div>
            </div>

            <section class="s-card trend o-trend" aria-label="Score trend">
                <div class="s-label">Score trend<?= count($trend) >= 2 ? ' (last ' . count($trend) . ' tests)' : '' ?></div>
                <?php if (count($trend) < 2): ?>
                    <p class="s-muted">Your scores are drawn here as a line once you have finished two tests.</p>
                <?php else:
                    // One drawing per layout: a single SVG scaled up to a
                    // desktop column turns its labels into headlines.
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

        <section class="s-card o-past" id="results" aria-label="Past tests">
            <div class="s-label">Past tests</div>
            <?php if (!$history): ?>
                <p class="s-muted">No tests yet. Start with a short chapter practice; your score, accuracy and trend fill in from there.</p>
            <?php else: ?>
                <ul class="s-list">
                    <?php foreach ($history as $a): $pct = home_pct($a); ?>
                        <li>
                            <div style="min-width: 0;">
                                <div class="s-row-title" style="font-size: 14px;"><?= e(home_title($a)) ?></div>
                                <div class="s-small">
                                    <?= e(date('d M Y', (int)strtotime((string)$a['started_at']))) ?>
                                    <?= $a['status'] === 'expired' ? ' · time ran out' : '' ?>
                                </div>
                            </div>
                            <div style="display: flex; align-items: center; gap: 10px;">
                                <?php if ($showResult): ?>
                                    <span style="font-size: 14px; font-weight: 600; white-space: nowrap;"><?= e((string)(float)$a['score']) ?>/<?= e((string)(float)$a['max_score']) ?><?= $pct !== null ? ' · ' . $pct . '%' : '' ?></span>
                                <?php endif; ?>
                                <form method="post" action="open_attempt.php" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                    <button type="submit" class="s-btn quiet sm">View</button>
                                </form>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>

    <div class="col">
        <section class="s-card profile o-profile" aria-label="My details">
            <img src="<?= e(avatar_url()) ?>" alt="">
            <div class="s-row-title" style="font-size: 17px;"><?= e($me['name']) ?></div>
            <dl>
                <dt>Roll no.</dt><dd><?= e($me['roll_no']) ?></dd>
                <?php if (!empty($me['batch'])): ?><dt>Batch</dt><dd><?= e($me['batch']) ?></dd><?php endif; ?>
                <?php if (!empty($me['phone'])): ?><dt>Phone</dt><dd><?= e($me['phone']) ?></dd><?php endif; ?>
                <?php if (!empty($me['email'])): ?><dt>Email</dt><dd><?= e($me['email']) ?></dd><?php endif; ?>
            </dl>
        </section>

        <nav class="o-links" aria-label="My study tools" style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
            <?php if ($showResult): ?>
                <a class="s-row" href="<?= e(url('student/notebook.php')) ?>"><div><div class="s-row-title">Notebook</div><div class="s-row-sub"><?= $toRevise ?> to revise</div></div></a>
                <a class="s-row" href="<?= e(url('student/progress.php')) ?>"><div><div class="s-row-title">Progress</div><div class="s-row-sub"><?= $progressOn ? 'Chapter map' : 'Not in your plan' ?></div></div></a>
            <?php endif; ?>
            <a class="s-row" href="<?= e(url('student/doubts.php')) ?>"><div><div class="s-row-title">Doubts</div><div class="s-row-sub"><?= $answeredDoubts ? $answeredDoubts . ' answered' : 'Ask a teacher' ?></div></div></a>
            <a class="s-row" href="<?= e(url('student/profile.php')) ?>"><div><div class="s-row-title">Profile</div><div class="s-row-sub">Goal, password</div></div></a>
        </nav>

        <section class="s-card o-upcoming" aria-label="Upcoming tests" style="display: flex; flex-direction: column; gap: 8px;">
            <div class="s-label" style="margin: 0;">Upcoming</div>
            <?php if (!$scheduled): ?>
                <p class="s-muted">No scheduled tests right now. Mock papers are open any time.</p>
            <?php endif; ?>
            <?php foreach ($scheduled as $p):
                $isOpen = empty($p['opens_at']) || strtotime((string)$p['opens_at']) <= time();
                $why    = Pattern::closedReason($p, $me['phone'] ?? null, $studentId); ?>
                <div class="s-row">
                    <div>
                        <div class="s-row-title"><?= e($p['name']) ?></div>
                        <div class="s-row-sub"><?= e((string)Pattern::scheduleLabel($p)) ?> · <?= (int)$p['duration_min'] ?> min</div>
                        <?php if ($why !== null && $isOpen): ?>
                            <div class="s-row-sub"><?= e($why) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php if ($isOpen && $why === null): ?>
                        <a class="s-pill live" href="<?= e(url('student/select.php?mode=mock')) ?>">Open now</a>
                    <?php else: ?>
                        <span class="s-pill"><?= $isOpen ? 'Done' : 'Soon' ?></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </section>

        <?php if ($testsLeft !== null): ?>
            <p class="s-small" style="margin: 0;"><?= $testsLeft > 0
                ? e($testsLeft . ' test' . ($testsLeft === 1 ? '' : 's') . ' left today.')
                : 'Today\'s tests are used. Come back tomorrow.' ?>
                <?php if (($me['type'] ?? '') === Student::TYPE_USER && Plans::all(true)): ?>
                    <a href="<?= e(url('student/plans.php')) ?>">See plans</a>
                <?php endif; ?></p>
        <?php endif; ?>
        <?php if (($me['type'] ?? '') === Student::TYPE_USER && ($myPlan = Plans::active($studentId))): ?>
            <p class="s-small" style="margin: 0;">Your plan: <strong><?= e($myPlan['plan_name']) ?></strong> until <?= e(date('j M Y', strtotime((string)$myPlan['ends_at']))) ?>.</p>
        <?php endif; ?>
        <div class="s-pair o-actions">
            <a class="s-btn" href="<?= e(url('student/select.php?mode=practice')) ?>">+ Start practice</a>
            <a class="s-btn outline" href="<?= e(url('student/select.php?mode=mock')) ?>">Mock papers</a>
        </div>

        <?php if ($showResult && $progressOn): ?>
            <section class="s-card o-weak" aria-label="Chapters to revise">
                <div class="s-label">Chapters to revise</div>
                <?php if (!$weak): ?>
                    <p class="s-muted">Shown once you have answered at least three questions from a chapter.</p>
                <?php else: ?>
                    <ul class="s-list">
                        <?php foreach ($weak as $w):
                            $acc = (int)round(100 * (int)$w['correct'] / max(1, (int)$w['attempted'])); ?>
                            <li>
                                <span><?= e($w['name']) ?></span>
                                <span class="s-acc"><span class="s-bar" aria-hidden="true"><span style="width: <?= $acc ?>%"></span></span><?= $acc ?>%</span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</main>
<?php student_shell_end(); ?>
