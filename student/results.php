<?php
/**
 * Every paper a signed-in student has finished: how they are doing, the
 * trend, and the papers by month, filtered by kind and found by name.
 * The menu's "Results" opens it; the dashboard keeps a short list.
 *
 * Shows only what the result page itself would (Attempt::shownSql(): a
 * class test before its results are published is left out) and no score
 * at all while the institute hides results (show_result_to_student).
 * Guests have no history here, as on the dashboard.
 * Styles: assets/css/student-home.css (tiles, chart) and student-results.css.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
$studentId = Student::id();
if ($studentId === null) {
    redirect('student/select.php');
}
$showResult = get_setting('show_result_to_student') === '1';

const RESULTS_PER_PAGE = 30;
// A DPP a teacher set (migration 097) is a teacher's paper too, so it sits under the same tab.
$kinds = ['practice' => 'Practice', 'mock' => 'Mock tests', 'teacher' => Features::on('dpp') ? 'Class tests & DPPs' : 'Class tests', 'group' => 'Group tests', 'daily' => 'Daily revision', 'dpp' => 'My DPPs'];
$base = "FROM quiz_attempts a
          LEFT JOIN exam_patterns p ON p.id = a.pattern_id
          LEFT JOIN chapters c ON c.id = a.chapter_id
          LEFT JOIN group_tests g ON g.id = a.group_test_id
          LEFT JOIN teacher_tests tt ON tt.id = a.teacher_test_id
         WHERE a.student_id = ? AND a.status <> 'in_progress' AND " . Attempt::shownSql('a');

// Counts per kind for the tabs; a kind never sat has no tab.
$perKind = array_map('intval', array_column(Db::all("SELECT a.mode, COUNT(*) AS n $base GROUP BY a.mode", [$studentId]), 'n', 'mode'));
$kinds = array_filter($kinds, static fn(string $k): bool => ($perKind[$k] ?? 0) > 0, ARRAY_FILTER_USE_KEY);
$kind = isset($kinds[$_GET['kind'] ?? '']) ? (string)$_GET['kind'] : '';
$q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 80));
$page = max(1, (int)($_GET['p'] ?? 1));

$where = $base;
$args = [$studentId];
if ($kind !== '') {
    $where .= ' AND a.mode = ?';
    $args[] = $kind;
}
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q) . '%';
    $where .= ' AND (p.name LIKE ? OR c.name LIKE ? OR g.title LIKE ? OR tt.title LIKE ?)';
    array_push($args, $like, $like, $like, $like);
}
$total = (int)Db::value("SELECT COUNT(*) $where", $args);
$pages = max(1, (int)ceil($total / RESULTS_PER_PAGE));
$page = min($page, $pages);
$rows = Db::all(
    "SELECT a.id, a.mode, a.status, a.score, a.max_score, a.started_at, a.submitted_at, a.total_questions, a.correct_count,
            a.wrong_count, a.attempted_count, a.chapter_ids, p.name AS pattern_name, c.name AS chapter_name,
            g.title AS group_title, tt.title AS teacher_title
       $where ORDER BY a.started_at DESC, a.id DESC
      LIMIT " . RESULTS_PER_PAGE . ' OFFSET ' . (($page - 1) * RESULTS_PER_PAGE),
    $args
);

// The tiles: every paper shown, whatever the filter.
$stats = Db::one(
    "SELECT COUNT(*) AS taken,
            AVG(CASE WHEN a.max_score > 0 THEN 100 * a.score / a.max_score END) AS avg_pct,
            MAX(CASE WHEN a.max_score > 0 THEN 100 * a.score / a.max_score END) AS best_pct,
            COALESCE(SUM(a.correct_count), 0) AS correct, COALESCE(SUM(a.attempted_count), 0) AS attempted
       $base",
    [$studentId]
);
$accuracy = (int)$stats['attempted'] > 0 ? (int)round(100 * (int)$stats['correct'] / (int)$stats['attempted']) : null;

// The trend: the latest fifteen scored papers of the tab, oldest first.
$trend = [];
if ($showResult) {
    $tw = $base . ($kind !== '' ? ' AND a.mode = ?' : '') . ' AND a.max_score > 0';
    foreach (array_reverse(Db::all("SELECT a.score, a.max_score, a.started_at $tw ORDER BY a.started_at DESC, a.id DESC LIMIT 15",
        $kind !== '' ? [$studentId, $kind] : [$studentId])) as $t) {
        $ts = (int)strtotime((string)$t['started_at']);
        $trend[] = ['pct' => (int)round(100 * (float)$t['score'] / (float)$t['max_score']), 'date' => date('j M', $ts), 'day' => date('j', $ts), 'mon' => date('M', $ts)];
    }
}

$title = static function (array $a): string {
    return match ($a['mode']) {
        'daily' => 'Daily revision',
        'mock' => (string)($a['pattern_name'] ?: 'Mock test'),
        'group' => (string)($a['group_title'] ?: 'Group test'),
        'teacher' => (string)($a['teacher_title'] ?: 'Class test'),
        'dpp' => 'My DPP: ' . (string)($a['chapter_name'] ?: 'practice'),
        default => Attempt::chapterLabel($a['chapter_name'], $a['chapter_ids'] ?? null) . ' practice',
    };
};
$pct = static fn(array $a): ?int => (float)$a['max_score'] > 0 ? (int)round(100 * (float)$a['score'] / (float)$a['max_score']) : null;
$tone = static fn(?int $p): string => $p === null ? '' : ($p < 0 ? 'bad' : ($p < 40 ? 'warn' : 'ok'));
$num = static fn($v): string => (string)(float)$v;
$icons = [
    'practice' => '<path d="M5 4.5A1.5 1.5 0 0 1 6.5 3H19v15H6.5A1.5 1.5 0 0 0 5 19.5z"/><path d="M5 19.5A1.5 1.5 0 0 0 6.5 21H19v-3"/>',
    'mock'     => '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5M9 2h6"/>',
    'teacher'  => '<path d="M9 4h6v3H9z"/><path d="M9 5.5H6.5A1.5 1.5 0 0 0 5 7v12.5A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5V7a1.5 1.5 0 0 0-1.5-1.5H15M9 12l2 2 4-4"/>',
    'group'    => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M21.5 20a6.5 6.5 0 0 0-3.5-5.8"/>',
    'daily'    => '<rect x="3.5" y="5" width="17" height="15" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
    'dpp'      => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
    'tests'    => '<path d="M4 20V10M10 20V4M16 20v-7M21 20H3"/>',
    'avg'      => '<circle cx="12" cy="12" r="9"/><path d="M8 15l3-3 2 2 3-4"/>',
    'target'   => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.2"/>',
    'best'     => '<path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0z"/><path d="M7 6H4.5a2.5 2.5 0 0 0 2.5 4M17 6h2.5a2.5 2.5 0 0 1-2.5 4"/>',
];
$icon = static fn(string $k): string => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($icons[$k] ?? '') . '</svg>';
$link = static function (array $over) use ($kind, $q): string {
    $p = array_filter(array_merge(['kind' => $kind, 'q' => $q], $over), static fn($v) => $v !== '' && $v !== null && $v !== 1);
    return url('student/results.php' . ($p ? '?' . http_build_query($p) : ''));
};

student_shell_start('Results', 'results', ['head' =>
    '<link rel="stylesheet" href="' . e(asset_url('assets/css/student-home.css')) . '">'
    . '<link rel="stylesheet" href="' . e(asset_url('assets/css/student-results.css')) . '">']);
?>
<main class="s-main rs-main">
    <div class="s-head">
        <h1>Results</h1>
        <p>Every test you have finished<?= $showResult ? ', how you are doing, and your scores over time' : '' ?>.</p>
    </div>

    <?php if ((int)$stats['taken'] === 0): ?>
        <div class="s-card rs-empty">
            <b>No tests yet</b>
            Start with a short chapter practice; your scores fill in here.
            <a class="s-btn" href="<?= e(url('student/select.php?mode=practice')) ?>">Start a practice</a>
        </div>
    <?php else: ?>
        <?php if ($showResult): ?>
            <div class="stats rs-stats">
                <div class="stat"><span class="ico"><?= $icon('tests') ?></span><div><div class="stat-val"><?= (int)$stats['taken'] ?></div><div class="stat-lbl">Tests finished</div></div></div>
                <div class="stat"><span class="ico"><?= $icon('avg') ?></span><div>
                    <div class="stat-val<?= $stats['avg_pct'] !== null && (float)$stats['avg_pct'] < 0 ? ' bad' : '' ?>"><?= $stats['avg_pct'] !== null ? (int)round((float)$stats['avg_pct']) . '%' : '–' ?></div><div class="stat-lbl">Average score</div></div></div>
                <div class="stat"><span class="ico"><?= $icon('target') ?></span><div><div class="stat-val"><?= $accuracy !== null ? $accuracy . '%' : '–' ?></div><div class="stat-lbl">Accuracy</div></div></div>
                <div class="stat"><span class="ico"><?= $icon('best') ?></span><div><div class="stat-val"><?= $stats['best_pct'] !== null ? (int)round((float)$stats['best_pct']) . '%' : '–' ?></div><div class="stat-lbl">Best score</div></div></div>
            </div>

            <section class="s-card" aria-label="Score trend">
                <div class="card-head"><div class="s-label">Score trend<?= $kind !== '' ? ' · ' . e($kinds[$kind]) : '' ?><?= count($trend) >= 2 ? ' · last ' . count($trend) . ' tests' : '' ?></div></div>
                <?php if (count($trend) < 2): ?>
                    <p class="s-muted" style="margin: 0;">Your scores are drawn here once you have finished two tests<?= $kind !== '' ? ' of this kind' : '' ?>.</p>
                <?php else:
                    // The scale fits the scores (at least 0 to 20%), as on the dashboard.
                    $pcts = array_column($trend, 'pct');
                    $hi = max(20, (int)ceil(max($pcts) / 10) * 10);
                    $lo = min(0, (int)floor(min($pcts) / 10) * 10);
                    $span = $hi - $lo;
                    $zero = round(100 * $hi / $span, 2); ?>
                    <div class="chart" style="--n: <?= count($trend) ?>;" role="img"
                         aria-label="<?= e('Scores, oldest first: ' . implode(', ', array_map(static fn($t) => $t['pct'] . '%', $trend))) ?>">
                        <div class="chart-vals" aria-hidden="true">
                            <?php foreach ($trend as $t): ?><span class="<?= $t['pct'] < 0 ? 'neg' : '' ?>"><?= $t['pct'] ?>%</span><?php endforeach; ?>
                        </div>
                        <div class="chart-plot" aria-hidden="true">
                            <span class="grid" style="top: 0;"><em><?= $hi ?>%</em></span>
                            <span class="grid zero" style="top: <?= $zero ?>%;"><em>0</em></span>
                            <?php if ($lo < 0): ?><span class="grid" style="top: 100%;"><em><?= $lo ?>%</em></span><?php endif; ?>
                            <ol class="chart-bars">
                                <?php foreach ($trend as $t):
                                    $h = round(100 * abs($t['pct']) / $span, 2);
                                    $pos = $t['pct'] < 0 ? 'top: ' . $zero . '%' : 'bottom: ' . round(100 - $zero, 2) . '%'; ?>
                                    <li title="<?= e($t['date'] . ': ' . $t['pct'] . '%') ?>"><span class="bar<?= $t['pct'] < 0 ? ' neg' : '' ?>" style="<?= $pos ?>; height: <?= $h ?>%;"></span></li>
                                <?php endforeach; ?>
                            </ol>
                        </div>
                        <div class="chart-x" aria-hidden="true">
                            <?php foreach ($trend as $t): ?><span><?= e($t['day']) ?><small><?= e($t['mon']) ?></small></span><?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <div class="rs-tools">
            <?php if (count($kinds) > 1): ?>
                <nav class="rs-tabs" aria-label="Kind of test">
                    <a href="<?= e($link(['kind' => '', 'p' => 1])) ?>" <?= $kind === '' ? 'aria-current="page"' : '' ?>>All <span class="rs-n"><?= array_sum($perKind) ?></span></a>
                    <?php foreach ($kinds as $k => $label): ?>
                        <a href="<?= e($link(['kind' => $k, 'p' => 1])) ?>" <?= $kind === $k ? 'aria-current="page"' : '' ?>><?= e($label) ?> <span class="rs-n"><?= $perKind[$k] ?></span></a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>
            <form method="get" action="<?= e(url('student/results.php')) ?>" class="rs-search" role="search">
                <?php if ($kind !== ''): ?><input type="hidden" name="kind" value="<?= e($kind) ?>"><?php endif; ?>
                <label class="sr-only" for="rs-q">Find a test by name</label>
                <input type="search" id="rs-q" name="q" class="s-input" placeholder="Find a test or chapter" value="<?= e($q) ?>">
                <button type="submit" class="s-btn quiet sm">Find</button>
                <?php if ($q !== ''): ?><a class="s-small" href="<?= e($link(['q' => '', 'p' => 1])) ?>">Clear</a><?php endif; ?>
            </form>
        </div>

        <?php if (!$rows): ?>
            <div class="s-card rs-empty"><b>No test found</b><?= $q !== '' ? 'Nothing matches "' . e($q) . '".' : 'No test of this kind yet.' ?></div>
        <?php else:
            $month = null; ?>
            <?php foreach ($rows as $a):
                $ts = (int)strtotime((string)$a['started_at']);
                $m = date('F Y', $ts);
                if ($m !== $month):
                    if ($month !== null): ?></div><?php endif;
                    $month = $m; ?>
                    <h2 class="rs-month"><?= e($m) ?></h2>
                    <div class="rs-list">
                <?php endif;
                $p = $showResult ? $pct($a) : null;
                $tq = max(1, (int)$a['total_questions']);
                $right = (int)$a['correct_count'];
                $wrong = (int)$a['wrong_count'];
                $skip = max(0, (int)$a['total_questions'] - (int)$a['attempted_count']); ?>
                <article class="rs-card">
                    <span class="ico rs-ico k-<?= e((string)$a['mode']) ?>" title="<?= e($kinds[$a['mode']] ?? 'Test') ?>"><?= $icon((string)$a['mode']) ?></span>
                    <div class="rs-body">
                        <div class="rs-title"><?= e($title($a)) ?></div>
                        <div class="rs-meta">
                            <?= e(date('j M Y, g:i a', $ts)) ?>
                            <?php if ($showResult && (float)$a['max_score'] > 0): ?> · <b><?= e($num($a['score'])) ?></b> / <?= e($num($a['max_score'])) ?> marks<?php endif; ?>
                            <?= $a['status'] === 'expired' ? ' · <span class="rs-late">time ran out</span>' : '' ?>
                        </div>
                        <?php if ($showResult && (int)$a['total_questions'] > 0): ?>
                            <div class="rs-strip" role="img" aria-label="<?= e("$right right, $wrong wrong, $skip skipped of " . (int)$a['total_questions']) ?>">
                                <span class="ok" style="width: <?= round(100 * $right / $tq, 2) ?>%;"></span><span class="bad" style="width: <?= round(100 * $wrong / $tq, 2) ?>%;"></span>
                            </div>
                            <div class="rs-counts"><span class="c-ok"><?= $right ?> right</span><span class="c-bad"><?= $wrong ?> wrong</span><span><?= $skip ?> skipped</span><span><?= (int)$a['total_questions'] ?> questions</span></div>
                        <?php endif; ?>
                    </div>
                    <div class="rs-end">
                        <?php if ($p !== null): ?><span class="s-pill <?= $tone($p) ?> rs-pct"><?= $p ?>%</span><?php endif; ?>
                        <form method="post" action="open_attempt.php">
                            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                            <button type="submit" class="s-btn quiet sm">View<span class="rs-hide-sm"> result</span></button>
                        </form>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
            <?php if ($pages > 1): ?>
                <nav class="rs-pager" aria-label="Pages">
                    <?php if ($page > 1): ?><a class="s-btn quiet sm" href="<?= e($link(['p' => $page - 1])) ?>">← Newer</a><?php else: ?><span></span><?php endif; ?>
                    <span class="s-small">Page <?= $page ?> of <?= $pages ?> · <?= $total ?> tests</span>
                    <?php if ($page < $pages): ?><a class="s-btn quiet sm" href="<?= e($link(['p' => $page + 1])) ?>">Older →</a><?php else: ?><span></span><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
