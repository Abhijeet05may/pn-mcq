<?php
/**
 * A signed-in student's own page: the test they left running, what is
 * open or coming up, how they are doing, and every paper they have sat.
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
// another route: no scores, percentages or weak chapters.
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
            MAX(CASE WHEN max_score > 0 THEN 100 * score / max_score END) AS best_pct,
            COALESCE(SUM(attempted_count), 0) AS answered
       FROM quiz_attempts
      WHERE student_id = ? AND status <> 'in_progress'",
    [$studentId]
);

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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My tests - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <style>
        body {
            font-family: var(--font-ui);
            background: var(--s-page);
            color: var(--s-ink);
            margin: 0;
            padding: var(--space-4) 0 var(--space-6);
        }
        .container { max-width: 900px; margin: 0 auto; padding: 0 var(--space-4); }
        .top {
            display: flex; align-items: center; justify-content: space-between; gap: var(--space-3);
            flex-wrap: wrap;
            background: var(--s-card); border: 1px solid var(--s-line-soft);
            border-radius: var(--s-radius-lg); box-shadow: var(--shadow-sm);
            padding: var(--space-4) var(--space-5); margin-bottom: var(--space-5);
        }
        .who { display: flex; align-items: center; gap: var(--space-3); }
        .who img { width: 44px; height: 44px; border-radius: 50%; background: var(--s-sunken); }
        .who-name { font-weight: 700; font-size: 18px; }
        .who-sub { font-size: 13px; color: var(--s-ink-dim); }
        .card {
            background: var(--s-card); border: 1px solid var(--s-line-soft);
            border-radius: var(--s-radius-lg); box-shadow: var(--shadow-sm);
            padding: var(--space-5); margin-bottom: var(--space-4);
        }
        .card h2 { font-size: 17px; margin: 0 0 var(--space-3); }
        .running { border-left: 4px solid var(--s-warn); }
        .running-row { display: flex; justify-content: space-between; align-items: center; gap: var(--space-3); flex-wrap: wrap; }
        .muted { color: var(--s-ink-dim); font-size: 14px; }
        .btn {
            display: inline-flex; align-items: center; justify-content: center;
            min-height: var(--s-tap-min); padding: 0 var(--space-5);
            background: var(--s-primary); color: var(--s-on-primary);
            border: 1px solid var(--s-primary); border-radius: var(--s-radius);
            font: inherit; font-weight: 600; text-decoration: none; cursor: pointer;
        }
        .btn:hover { background: var(--s-primary-hover); }
        .btn-quiet { background: var(--s-card); color: var(--s-primary); border-color: var(--s-line); }
        .btn-quiet:hover { background: var(--s-primary-soft); }
        .btn-sm { min-height: 34px; padding: 0 var(--space-3); font-size: 14px; }
        .start-row { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-3); margin-bottom: var(--space-4); }
        .start-row .btn { min-height: 56px; font-size: 16px; }
        .stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: var(--space-3); }
        .stat { background: var(--s-sunken); border-radius: var(--s-radius); padding: var(--space-3); text-align: center; }
        .stat-val { font-size: 22px; font-weight: 700; }
        .stat-lbl { font-size: 12px; color: var(--s-ink-dim); text-transform: uppercase; letter-spacing: 0.3px; }
        .list { list-style: none; margin: 0; padding: 0; }
        .list li { display: flex; justify-content: space-between; align-items: center; gap: var(--space-3);
                   padding: var(--space-3) 0; border-bottom: 1px solid var(--s-line-soft); }
        .list li:last-child { border-bottom: none; }
        .acc { display: flex; align-items: center; gap: 8px; font-size: 14px; white-space: nowrap; }
        .acc-bar { width: 80px; height: 6px; border-radius: 3px; background: var(--s-line-soft); overflow: hidden; }
        .acc-bar span { display: block; height: 100%; background: var(--s-ok); }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { padding: 8px 10px; border-bottom: 1px solid var(--s-line-soft); text-align: left; white-space: nowrap; }
        td.grow { white-space: normal; }
        th { font-size: 12px; color: var(--s-ink-dim); text-transform: uppercase; letter-spacing: 0.3px; }
        .num { text-align: right; }
        .tag { font-size: 12px; color: var(--s-ink-dim); }
        .inline { display: inline; margin: 0; }
        .notice { padding: var(--space-3) var(--space-4); border-radius: var(--s-radius); margin-bottom: var(--space-4);
                  background: var(--s-warn-soft); border-left: 4px solid var(--s-danger); }
        @media (max-width: 600px) {
            .stats { grid-template-columns: 1fr 1fr; }
            .start-row { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="container">
    <?php foreach (flash_take() as $f): ?>
        <div class="notice"><?= e($f['text']) ?></div>
    <?php endforeach; ?>

    <div class="top">
        <div class="who">
            <img src="<?= e(avatar_url()) ?>" alt="">
            <div>
                <div class="who-name"><?= e($me['name']) ?></div>
                <div class="who-sub">
                    Roll no. <?= e($me['roll_no']) ?><?= !empty($me['batch']) ? ' · ' . e($me['batch']) : '' ?>
                </div>
            </div>
        </div>
        <form method="post" action="logout.php" class="inline">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-quiet btn-sm">Sign out</button>
        </form>
    </div>

    <?php if ($running):
        $runTitle = $running['chapter_id']
            ? (Db::value('SELECT name FROM chapters WHERE id = ?', [(int)$running['chapter_id']]) ?: 'Practice') . ' practice'
            : (Db::value('SELECT name FROM exam_patterns WHERE id = ?', [(int)$running['pattern_id']]) ?: 'Mock test'); ?>
        <div class="card running">
            <div class="running-row">
                <div>
                    <h2 style="margin-bottom: 4px;">Test in progress</h2>
                    <div class="muted"><?= e($runTitle) ?> · about <?= (int)ceil(Attempt::secondsLeft($running) / 60) ?> min left. The clock keeps running while you are away.</div>
                </div>
                <form method="post" action="open_attempt.php" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int)$running['id'] ?>">
                    <button type="submit" class="btn">Resume</button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <div class="start-row">
        <a class="btn" href="<?= e(url('student/select.php?mode=practice')) ?>">Chapter practice</a>
        <a class="btn btn-quiet" href="<?= e(url('student/select.php?mode=mock')) ?>">Mock papers</a>
    </div>

    <?php if ($scheduled): ?>
        <div class="card">
            <h2>Scheduled tests</h2>
            <ul class="list">
                <?php foreach ($scheduled as $p):
                    $why = Pattern::closedReason($p, $me['phone'] ?? null, $studentId); ?>
                    <li>
                        <div>
                            <div style="font-weight: 600;"><?= e($p['name']) ?></div>
                            <div class="muted"><?= e((string)Pattern::scheduleLabel($p)) ?> · <?= (int)$p['duration_min'] ?> min</div>
                        </div>
                        <?php if ($why === null): ?>
                            <a class="btn btn-sm" href="<?= e(url('student/select.php?mode=mock')) ?>">Open</a>
                        <?php else: ?>
                            <span class="tag"><?= e($why) ?></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($showResult): ?>
    <div class="card">
        <h2>How you are doing</h2>
        <?php if ((int)$stats['taken'] === 0): ?>
            <p class="muted" style="margin: 0;">Your results will appear here after your first test.</p>
        <?php else: ?>
            <div class="stats">
                <div class="stat"><div class="stat-val"><?= (int)$stats['taken'] ?></div><div class="stat-lbl">Tests taken</div></div>
                <div class="stat"><div class="stat-val"><?= $stats['avg_pct'] !== null ? (int)round((float)$stats['avg_pct']) . '%' : '—' ?></div><div class="stat-lbl">Average score</div></div>
                <div class="stat"><div class="stat-val"><?= $stats['best_pct'] !== null ? (int)round((float)$stats['best_pct']) . '%' : '—' ?></div><div class="stat-lbl">Best score</div></div>
                <div class="stat"><div class="stat-val"><?= (int)$stats['answered'] ?></div><div class="stat-lbl">Questions answered</div></div>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($weak): ?>
        <div class="card">
            <h2>Chapters to revise</h2>
            <p class="muted" style="margin-top: 0;">Your lowest accuracy so far: fully correct answers out of the questions you attempted.</p>
            <ul class="list">
                <?php foreach ($weak as $w):
                    $acc = (int)round(100 * (int)$w['correct'] / max(1, (int)$w['attempted'])); ?>
                    <li>
                        <span><?= e($w['name']) ?> <span class="tag">· <?= (int)$w['attempted'] ?> attempted</span></span>
                        <span class="acc"><span class="acc-bar" aria-hidden="true"><span style="width: <?= $acc ?>%"></span></span><?= $acc ?>%</span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <?php endif; /* $showResult */ ?>

    <div class="card">
        <h2>Past tests</h2>
        <?php if (!$history): ?>
            <p class="muted" style="margin: 0;">None yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Date</th><th>Test</th><?php if ($showResult): ?><th class="num">Score</th><th class="num">%</th><?php endif; ?><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($history as $a): $pct = home_pct($a); ?>
                        <tr>
                            <td><?= e(date('d M Y', (int)strtotime((string)$a['started_at']))) ?></td>
                            <td class="grow">
                                <?= e(home_title($a)) ?>
                                <?php if ($a['status'] === 'expired'): ?><span class="tag">· time ran out</span><?php endif; ?>
                            </td>
                            <?php if ($showResult): ?>
                            <td class="num"><?= e((string)(float)$a['score']) ?> / <?= e((string)(float)$a['max_score']) ?></td>
                            <td class="num"><?= $pct === null ? '—' : $pct . '%' ?></td>
                            <?php endif; ?>
                            <td class="num">
                                <form method="post" action="open_attempt.php" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                    <button type="submit" class="btn btn-quiet btn-sm">View</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
