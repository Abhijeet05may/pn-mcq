<?php

/**
 * Test patterns for the admin: how each course is marked in practice
 * (Pattern::practiceFor, the same choice a student's practice paper
 * makes), every practice pattern, and every mock paper with its schedule,
 * size and marks. Editing is admin/pattern_edit.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$patterns = Db::all("SELECT * FROM exam_patterns WHERE mode <> 'teacher' ORDER BY mode, is_active DESC, name");
// An uploaded mock paper is fixed: its sections are its file's, and it is
// managed on qbank/mock_papers.php (lib/MockPaper.php), never here.
$uploaded = MockPaper::patternIds();
$patterns = array_values(array_filter($patterns, static fn(array $p): bool => !in_array((int)$p['id'], $uploaded, true)));
$sectionsBy = [];
foreach (Db::all('SELECT * FROM exam_sections ORDER BY pattern_id, sort_order, section_no') as $s) {
    $sectionsBy[(int)$s['pattern_id']][] = $s;
}
$sat = [];
foreach (Db::all('SELECT pattern_id, COUNT(*) AS n FROM quiz_attempts WHERE pattern_id IS NOT NULL GROUP BY pattern_id') as $r) {
    $sat[(int)$r['pattern_id']] = (int)$r['n'];
}
$batches = [];
foreach (Db::all('SELECT pattern_id, COUNT(*) AS n FROM pattern_batches GROUP BY pattern_id') as $r) {
    $batches[(int)$r['pattern_id']] = (int)$r['n'];
}

/** "4", "-1", "0.5": a mark without trailing zeros. */
$mark = static function ($v, bool $sign = false): string {
    $s = rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
    $s = $s === '-0' ? '0' : $s;
    return $sign && (float)$v > 0 ? '+' . $s : $s;
};
$typeLabel = ['single' => 'Single correct', 'multiple' => 'One or more', 'numerical' => 'Numerical', 'passage' => 'Passage'];

/** Questions, full marks and whether every section has its own minutes. */
$size = static function (array $p) use ($sectionsBy): array {
    $secs = $sectionsBy[(int)$p['id']] ?? [];
    $q = 0;
    $marks = 0.0;
    $timed = $secs !== [];
    foreach ($secs as $s) {
        $q += (int)$s['question_count'];
        $marks += (int)$s['question_count'] * (float)$s['marks_correct'];
        $timed = $timed && (int)$s['time_limit_min'] > 0;
    }
    return ['sections' => count($secs), 'questions' => $q, 'marks' => $marks, 'timed' => $timed];
};

$now = time();
/** "hidden", "upcoming", "closed" or "open": what a student finds now. */
$mockState = static function (array $p) use ($now): string {
    if (!(int)$p['is_active']) {
        return 'hidden';
    }
    if (!empty($p['opens_at']) && $now < strtotime((string)$p['opens_at'])) {
        return 'upcoming';
    }
    if (!empty($p['closes_at']) && $now >= strtotime((string)$p['closes_at'])) {
        return 'closed';
    }
    return 'open';
};
$stateLabel = ['open' => 'Open now', 'upcoming' => 'Upcoming', 'closed' => 'Closed', 'hidden' => 'Hidden'];
$stateClass = ['open' => 'pill-ok', 'upcoming' => '', 'closed' => '', 'hidden' => 'pill-warn'];

$practice = [];
$mocks = [];
foreach ($patterns as $p) {
    if ($p['mode'] === 'mock') {
        $mocks[] = $p;
    } else {
        $practice[] = $p;
    }
}

// Which pattern each course's practice papers are marked with, and why.
$courses = Course::all(true);
$usedBy = [];
$routes = [];
foreach ($courses as $c) {
    $r = Pattern::practiceFor((string)$c['name']);
    if ($r['pattern'] === null) {
        // What Attempt and the student pages fall back to.
        $r['pattern'] = Pattern::byCode(Pattern::PRACTICE_CODE);
    }
    $routes[] = ['course' => $c] + $r;
    if ($r['pattern']) {
        $usedBy[(int)$r['pattern']['id']][] = $c;
    }
}
$attention = count(array_filter($routes, static fn(array $r): bool => in_array($r['how'], ['fallback', 'none'], true)));

$mockCounts = ['open' => 0, 'upcoming' => 0, 'closed' => 0, 'hidden' => 0];
$mockCourses = [];
foreach ($mocks as $p) {
    $mockCounts[$mockState($p)]++;
    if ((string)$p['category'] !== '') {
        $mockCourses[(string)$p['category']] = true;
    }
}
ksort($mockCourses);
$activePractice = count(array_filter($practice, static fn(array $p): bool => (bool)(int)$p['is_active']));
$totalSat = array_sum($sat);
$multiCourse = count($courses) > 1;
$satLine = static fn(int $id): string => !isset($sat[$id]) ? 'Not sat yet' : number_format($sat[$id]) . ($sat[$id] === 1 ? ' paper sat' : ' papers sat');

$chip = static function (string $name): string {
    $colour = Course::colour($name);
    return '<span class="pt-chip" style="background: var(--s-x-' . e($colour) . '-soft); color: var(--s-x-' . e($colour) . ');" title="' . e($name) . '">'
        . e(Course::badge($name)) . '</span>';
};
$uiLabel = ['modern' => 'Modern screen only', 'exam_center' => 'Exam Center screen only'];

$pageTitle = 'Exam patterns';
$area      = AREA_ADMIN;
$navKey    = 'patterns';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .pt-top { display: flex; align-items: center; gap: var(--space-3); flex-wrap: wrap; margin-bottom: var(--space-5); }
    .pt-top .stat-grid { flex: 1; margin-bottom: 0; min-width: 300px; }
    .pt-top-actions { display: flex; flex-direction: column; gap: var(--space-2); }
    .stat-of { font-size: 15px; font-weight: 500; color: var(--text-muted); }
    .stat-card.is-warn { border-color: var(--state-warning); }
    .stat-card.is-warn .stat-val { color: var(--state-warning); }

    .pt-head { display: flex; align-items: flex-end; justify-content: space-between; gap: var(--space-3); flex-wrap: wrap; margin: var(--space-6) 0 var(--space-3); }
    .pt-head:first-of-type { margin-top: 0; }
    .pt-head h2 { margin: 0 0 4px; font-size: 20px; }
    .pt-head p { margin: 0; max-width: 760px; color: var(--text-secondary); font-size: 14px; line-height: 1.5; }

    .pt-chip { display: inline-grid; place-items: center; min-width: 34px; height: 24px; padding: 0 6px; border-radius: 7px; font-size: 11px; font-weight: 800; letter-spacing: .02em; vertical-align: middle; flex: 0 0 auto; }

    /* How each course is marked */
    .pt-routes { display: grid; }
    .pt-route { display: grid; grid-template-columns: minmax(180px, 1.1fr) 24px minmax(200px, 1.4fr) minmax(160px, 1fr); gap: var(--space-3); align-items: center; padding: var(--space-3) var(--space-4); border-top: 1px solid var(--border); }
    .pt-route:first-child { border-top: 0; }
    .pt-route.is-warn { background: var(--state-warning-soft); }
    .pt-course { display: flex; align-items: center; gap: var(--space-2); font-weight: 600; min-width: 0; }
    .pt-arrow { color: var(--text-faint); text-align: center; }
    .pt-uses a { font-weight: 600; color: var(--text-primary); text-decoration: none; }
    .pt-uses a:hover { color: var(--accent); }
    .pt-uses small, .pt-why { display: block; font-size: 13px; color: var(--text-muted); line-height: 1.4; }
    .pt-route.is-warn .pt-why { color: var(--state-warning); }
    /* The four columns need about 630px; beside the sidebar on a tablet held upright there is less. */
    @media (max-width: 1023px) {
        .pt-route { grid-template-columns: 1fr; gap: 4px; }
        .pt-arrow { display: none; }
    }

    /* Cards */
    .pt-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: var(--space-4); padding: var(--space-4); }
    @media (max-width: 480px) { .pt-grid { grid-template-columns: minmax(0, 1fr); } }
    .pt-card { border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); display: flex; flex-direction: column; overflow: hidden; }
    .pt-card[hidden] { display: none; }
    .pt-card:hover { border-color: var(--border-strong); }
    .pt-card.is-dim { background: var(--surface-sunken); }
    .pt-card.is-dim .pt-name { color: var(--text-secondary); }
    .pt-card-body { padding: var(--space-4); display: grid; gap: var(--space-3); flex: 1; align-content: start; }
    .pt-card-top { display: flex; align-items: center; gap: var(--space-2); flex-wrap: wrap; }
    .pt-card-top .grow { flex: 1; }
    .pt-name { margin: 0; font-size: 17px; font-weight: 600; line-height: 1.35; }
    .pt-name a { color: inherit; text-decoration: none; }
    .pt-name a:hover { color: var(--accent); }
    .pt-desc { margin: -6px 0 0; font-size: 13px; color: var(--text-muted); line-height: 1.45; }
    .pt-code { font-family: var(--font-mono); font-size: 12px; color: var(--text-faint); }
    .pt-facts { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; }
    .pt-facts div { padding: 8px 10px; text-align: center; }
    .pt-facts div + div { border-left: 1px solid var(--border); }
    .pt-facts b { display: block; font-size: 17px; font-variant-numeric: tabular-nums; color: var(--text-primary); }
    .pt-facts span { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); }
    .pt-secs { list-style: none; margin: 0; padding: 0; display: grid; gap: 4px; }
    .pt-secs li { display: flex; justify-content: space-between; gap: var(--space-2); font-size: 13px; color: var(--text-secondary); padding: 4px 0; border-bottom: 1px dashed var(--border); }
    .pt-secs li:last-child { border-bottom: 0; }
    .pt-secs .m { font-variant-numeric: tabular-nums; white-space: nowrap; color: var(--text-primary); }
    .pt-secs .m em { font-style: normal; color: var(--text-muted); }
    .pt-tags { display: flex; flex-wrap: wrap; gap: 6px; }
    .pt-tag { font-size: 12px; padding: 2px 9px; border-radius: var(--radius-pill); border: 1px solid var(--border); color: var(--text-secondary); background: var(--surface-sunken); }
    .pt-tag.is-warn { border-color: var(--state-warning); color: var(--state-warning); background: var(--state-warning-soft); }
    .pt-foot { display: flex; align-items: center; gap: var(--space-2); padding: var(--space-3) var(--space-4); border-top: 1px solid var(--border); background: var(--surface-sunken); font-size: 13px; color: var(--text-muted); }
    .pt-foot .grow { flex: 1; }

    /* Mock filters */
    .pt-bar { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: center; justify-content: space-between; padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--border); }
    .pt-tabs { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .pt-tab { padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); color: var(--text-secondary); font: inherit; font-size: 13px; background: var(--surface-raised); cursor: pointer; }
    .pt-tab b { font-weight: 600; color: var(--text-muted); margin-left: 4px; }
    .pt-tab:hover { border-color: var(--accent); color: var(--text-primary); }
    .pt-tab[aria-pressed="true"] { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
    .pt-tab[aria-pressed="true"] b { color: var(--accent); }
    .pt-find { display: flex; gap: var(--space-2); flex-wrap: wrap; }
    .pt-find .form-control { width: auto; min-width: 170px; }
    .pt-none { padding: var(--space-6) var(--space-4); text-align: center; color: var(--text-muted); }
    .pt-empty { text-align: center; padding: var(--space-7) var(--space-4); }
    .pt-empty h3 { margin: 0 0 var(--space-2); font-size: 19px; }
    .pt-empty p { margin: 0 auto var(--space-4); max-width: 560px; color: var(--text-secondary); }
</style>

<div class="pt-top">
    <div class="stat-grid">
        <a class="stat-card stat-link" href="#practice"><div class="stat-val"><?= $activePractice ?> <span class="stat-of">of <?= count($practice) ?></span></div><div class="stat-label">Practice patterns on</div></a>
        <a class="stat-card stat-link" href="#mocks"><div class="stat-val"><?= $mockCounts['open'] ?> <span class="stat-of">of <?= count($mocks) ?></span></div><div class="stat-label">Mock papers open now</div></a>
        <div class="stat-card"><div class="stat-val"><?= number_format($totalSat) ?></div><div class="stat-label">Papers sat on these</div></div>
        <a class="stat-card stat-link<?= $attention ? ' is-warn' : '' ?>" href="#courses"><div class="stat-val"><?= $attention ?></div><div class="stat-label"><?= $attention === 1 ? 'Course left to the fallback pattern' : 'Courses left to the fallback pattern' ?></div></a>
    </div>
    <div class="pt-top-actions">
        <a class="btn btn-primary" href="<?= e(url('admin/pattern_edit.php?mode=mock')) ?>">New mock paper</a>
        <a class="btn" href="<?= e(url('admin/pattern_edit.php')) ?>">New practice pattern</a>
    </div>
</div>

<?php if ($routes): ?>
<div class="pt-head" id="courses">
    <div>
        <h2>How each course is marked in practice</h2>
        <p>When a student practises chapters of a course, the paper takes its length, sections and marks from the pattern shown here. To change how a course is marked, edit that pattern, or make a practice pattern of its own and choose the course under "Listed under".</p>
    </div>
</div>
<div class="panel" style="margin: 0;">
    <div class="pt-routes">
        <?php foreach ($routes as $r):
            $c = $r['course'];
            $p = $r['pattern'];
            $warn = in_array($r['how'], ['fallback', 'none'], true);
            $why = match ($r['how']) {
                'own'      => 'Its own pattern, filed under this course.',
                'name'     => 'Matched by the pattern\'s name.',
                'bank'     => 'Has no pattern of its own: marked like ' . Course::label($r['via']) . ', whose chapters it offers.',
                'fallback' => 'No pattern of its own: the first practice pattern in the list is used.',
                default    => 'No practice pattern is switched on: the built-in one is used.',
            };
            $sz = $p ? $size($p) : null;
            $secs = $p ? ($sectionsBy[(int)$p['id']] ?? []) : [];
        ?>
            <div class="pt-route<?= $warn ? ' is-warn' : '' ?>">
                <div class="pt-course"><?= $chip((string)$c['name']) ?><span><?= e((string)$c['name']) ?></span></div>
                <div class="pt-arrow" aria-hidden="true">&rarr;</div>
                <div class="pt-uses">
                    <?php if ($p): ?>
                        <a href="<?= e(url('admin/pattern_edit.php?id=' . (int)$p['id'])) ?>"><?= e((string)$p['name']) ?></a>
                        <small><?= (int)$sz['questions'] ?> questions · <?= (int)$p['duration_min'] ?> min<?php if (count($secs) === 1): ?> · <?= e($mark($secs[0]['marks_correct'], true)) ?> / <?= e($mark($secs[0]['marks_wrong'])) ?><?php elseif ($secs): ?> · <?= count($secs) ?> sections<?php endif; ?></small>
                    <?php else: ?>
                        <span class="pt-why">No pattern found.</span>
                    <?php endif; ?>
                </div>
                <div class="pt-why"><?= e($why) ?></div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="pt-head" id="practice">
    <div>
        <h2>Practice patterns</h2>
        <p>The blueprint for chapter practice: sections, question types, marks and time. A student who asks for a shorter or longer paper gets the same marking, with the sections scaled to fit.</p>
    </div>
    <a class="btn btn-sm" href="<?= e(url('admin/pattern_edit.php')) ?>">New practice pattern</a>
</div>
<div class="panel" style="margin: 0;">
    <?php if (!$practice): ?>
        <div class="pt-empty">
            <h3>No practice patterns yet</h3>
            <p>Without one, practice papers use a built-in pattern. Make one for each course so its practice is marked like the real exam.</p>
            <a class="btn btn-primary" href="<?= e(url('admin/pattern_edit.php')) ?>">New practice pattern</a>
        </div>
    <?php else: ?>
        <div class="pt-grid">
            <?php foreach ($practice as $p):
                $sz = $size($p);
                $secs = $sectionsBy[(int)$p['id']] ?? [];
                $on = (bool)(int)$p['is_active'];
                $users = $usedBy[(int)$p['id']] ?? [];
            ?>
                <article class="pt-card<?= $on ? '' : ' is-dim' ?>">
                    <div class="pt-card-body">
                        <div class="pt-card-top">
                            <span class="pill <?= $on ? 'pill-ok' : 'pill-warn' ?>"><?= $on ? 'On' : 'Hidden' ?></span>
                            <?php if ((string)$p['category'] !== ''): ?><?= $chip((string)$p['category']) ?><?php endif; ?>
                            <span class="grow"></span>
                            <span class="pt-code"><?= e((string)$p['code']) ?></span>
                        </div>
                        <h3 class="pt-name"><a href="<?= e(url('admin/pattern_edit.php?id=' . (int)$p['id'])) ?>"><?= e((string)$p['name']) ?></a></h3>
                        <?php if ((string)$p['description'] !== ''): ?><p class="pt-desc"><?= e((string)$p['description']) ?></p><?php endif; ?>
                        <div class="pt-facts">
                            <div><b><?= (int)$sz['questions'] ?></b><span>Questions</span></div>
                            <div><b><?= (int)$p['duration_min'] ?></b><span>Minutes</span></div>
                            <div><b><?= e($mark($sz['marks'])) ?></b><span>Marks</span></div>
                            <div><b><?= (int)$sz['sections'] ?></b><span>Sections</span></div>
                        </div>
                        <?php if ($secs): ?>
                            <ul class="pt-secs">
                                <?php foreach ($secs as $s): ?>
                                    <li><span><?= e($typeLabel[$s['question_type']] ?? (string)$s['question_type']) ?> · <?= (int)$s['question_count'] ?> Q</span>
                                        <span class="m"><?= e($mark($s['marks_correct'], true)) ?> <em>/</em> <?= e($mark($s['marks_wrong'])) ?><?= $s['partial_scheme'] === 'jee_adv_partial' ? ' <em>· part marks</em>' : '' ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <span class="pt-tag is-warn">No sections yet: a paper on it would be empty</span>
                        <?php endif; ?>
                        <div class="pt-tags">
                            <?php if ($users): ?>
                                <span class="pt-tag">Used by <?= e(implode(', ', array_map(static fn(array $c): string => Course::label((string)$c['name']), $users))) ?></span>
                            <?php elseif ($on && $multiCourse): ?>
                                <span class="pt-tag">No course uses it now</span>
                            <?php endif; ?>
                            <?php if ($sz['timed']): ?><span class="pt-tag">Time for each section</span><?php endif; ?>
                        </div>
                    </div>
                    <div class="pt-foot">
                        <span class="grow"><?= e($satLine((int)$p['id'])) ?></span>
                        <?php if (isset($sat[(int)$p['id']])): ?><a class="btn btn-sm" href="<?= e(url('admin/paper_analysis.php?pattern=' . (int)$p['id'])) ?>">Questions</a><?php endif; ?>
                        <a class="btn btn-sm" href="<?= e(url('admin/pattern_edit.php?id=' . (int)$p['id'])) ?>">Edit</a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="pt-head" id="mocks">
    <div>
        <h2>Mock papers</h2>
        <p>Full papers a student picks from the list, drawn from many chapters. Make the paper, then edit it to set its sections, the chapters each one draws from, its dates and who may sit it.</p>
    </div>
    <a class="btn btn-primary btn-sm" href="<?= e(url('admin/pattern_edit.php?mode=mock')) ?>">New mock paper</a>
</div>
<div class="panel" style="margin: 0;">
    <?php if (!$mocks): ?>
        <div class="pt-empty">
            <h3>No mock papers yet</h3>
            <p>A mock paper is a full test on the clock, like the real exam. Make one, then add its sections and choose the chapters and levels each section draws from.</p>
            <a class="btn btn-primary" href="<?= e(url('admin/pattern_edit.php?mode=mock')) ?>">New mock paper</a>
        </div>
    <?php else: ?>
        <div class="pt-bar">
            <div class="pt-tabs" role="group" aria-label="Show papers">
                <button type="button" class="pt-tab" data-state="" aria-pressed="true">All<b><?= count($mocks) ?></b></button>
                <?php foreach ($stateLabel as $k => $label): if (!$mockCounts[$k]) continue; ?>
                    <button type="button" class="pt-tab" data-state="<?= e($k) ?>" aria-pressed="false"><?= e($label) ?><b><?= $mockCounts[$k] ?></b></button>
                <?php endforeach; ?>
            </div>
            <div class="pt-find">
                <?php if ($multiCourse && $mockCourses): ?>
                    <select class="form-control" id="pt-course" aria-label="Course">
                        <option value="">Every course</option>
                        <?php foreach (array_keys($mockCourses) as $c): ?><option value="<?= e($c) ?>"><?= e($c) ?></option><?php endforeach; ?>
                        <option value="-">Listed under every course</option>
                    </select>
                <?php endif; ?>
                <input type="search" class="form-control" id="pt-q" placeholder="Find a paper" aria-label="Find a paper">
            </div>
        </div>
        <div class="pt-grid" id="pt-mocks">
            <?php foreach ($mocks as $p):
                $st = $mockState($p);
                $sz = $size($p);
                $secs = $sectionsBy[(int)$p['id']] ?? [];
                $sched = Pattern::scheduleLabel($p);
                $nb = $batches[(int)$p['id']] ?? 0;
            ?>
                <article class="pt-card<?= $st === 'hidden' || $st === 'closed' ? ' is-dim' : '' ?>" data-state="<?= e($st) ?>"
                         data-course="<?= e((string)$p['category'] !== '' ? (string)$p['category'] : '-') ?>"
                         data-text="<?= e(mb_strtolower((string)$p['name'] . ' ' . (string)$p['code'] . ' ' . (string)$p['description'])) ?>">
                    <div class="pt-card-body">
                        <div class="pt-card-top">
                            <span class="pill <?= $stateClass[$st] ?>"><?= e($stateLabel[$st]) ?></span>
                            <?php if ((string)$p['category'] !== ''): ?><?= $chip((string)$p['category']) ?><?php elseif ($multiCourse): ?><span class="pt-tag">Every course</span><?php endif; ?>
                            <span class="grow"></span>
                            <span class="pt-code"><?= e((string)$p['code']) ?></span>
                        </div>
                        <h3 class="pt-name"><a href="<?= e(url('admin/pattern_edit.php?id=' . (int)$p['id'])) ?>"><?= e((string)$p['name']) ?></a></h3>
                        <?php if ((string)$p['description'] !== ''): ?><p class="pt-desc"><?= e((string)$p['description']) ?></p><?php endif; ?>
                        <div class="pt-facts">
                            <div><b><?= (int)$sz['questions'] ?></b><span>Questions</span></div>
                            <div><b><?= (int)$p['duration_min'] ?></b><span>Minutes</span></div>
                            <div><b><?= e($mark($sz['marks'])) ?></b><span>Marks</span></div>
                            <div><b><?= (int)$sz['sections'] ?></b><span>Sections</span></div>
                        </div>
                        <?php if ($secs): ?>
                            <ul class="pt-secs">
                                <?php foreach ($secs as $s): ?>
                                    <li><span><?= e((string)$s['name'] !== '' ? (string)$s['name'] : ($typeLabel[$s['question_type']] ?? '')) ?> · <?= (int)$s['question_count'] ?> Q<?= (int)$s['time_limit_min'] > 0 ? ' · ' . (int)$s['time_limit_min'] . ' min' : '' ?></span>
                                        <span class="m"><?= e($mark($s['marks_correct'], true)) ?> <em>/</em> <?= e($mark($s['marks_wrong'])) ?><?= $s['partial_scheme'] === 'jee_adv_partial' ? ' <em>· part marks</em>' : '' ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <span class="pt-tag is-warn">No sections yet: edit it to add them</span>
                        <?php endif; ?>
                        <div class="pt-tags">
                            <?php if ($sched): ?><span class="pt-tag"><?= e($sched) ?></span><?php elseif ($st === 'open'): ?><span class="pt-tag">Always open</span><?php endif; ?>
                            <?php if ($nb): ?><span class="pt-tag">Set for <?= $nb ?> <?= $nb === 1 ? 'batch' : 'batches' ?></span><?php endif; ?>
                            <?php if (isset($uiLabel[(string)$p['ui_allowed']])): ?><span class="pt-tag"><?= e($uiLabel[(string)$p['ui_allowed']]) ?></span><?php endif; ?>
                            <?php if ($sz['timed']): ?><span class="pt-tag">Time for each section</span><?php endif; ?>
                        </div>
                    </div>
                    <div class="pt-foot">
                        <span class="grow"><?= e($satLine((int)$p['id'])) ?></span>
                        <?php if (isset($sat[(int)$p['id']])): ?><a class="btn btn-sm" href="<?= e(url('admin/paper_analysis.php?pattern=' . (int)$p['id'])) ?>">Questions</a><?php endif; ?>
                        <a class="btn btn-sm" href="<?= e(url('admin/pattern_edit.php?id=' . (int)$p['id'])) ?>">Edit</a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <p class="pt-none" id="pt-none" hidden>No paper matches. <button type="button" class="btn btn-sm" id="pt-reset">Show every paper</button></p>
    <?php endif; ?>
</div>

<script>
// Filters the mock papers in place; without script every paper is shown.
(function () {
    var grid = document.getElementById('pt-mocks');
    if (!grid) return;
    var tabs = document.querySelectorAll('.pt-tab'), q = document.getElementById('pt-q'), course = document.getElementById('pt-course');
    var none = document.getElementById('pt-none'), state = '';
    function apply() {
        var words = q.value.trim().toLowerCase(), c = course ? course.value : '', shown = 0;
        grid.querySelectorAll('.pt-card').forEach(function (card) {
            var ok = (state === '' || card.dataset.state === state)
                && (c === '' || card.dataset.course === c || (c !== '-' && card.dataset.course === '-'))
                && (words === '' || card.dataset.text.indexOf(words) !== -1);
            card.hidden = !ok;
            if (ok) shown++;
        });
        none.hidden = shown > 0;
    }
    tabs.forEach(function (t) {
        t.addEventListener('click', function () {
            state = t.dataset.state;
            tabs.forEach(function (o) { o.setAttribute('aria-pressed', String(o === t)); });
            apply();
        });
    });
    q.addEventListener('input', apply);
    if (course) course.addEventListener('change', apply);
    document.getElementById('pt-reset').addEventListener('click', function () {
        state = ''; q.value = ''; if (course) course.value = '';
        tabs.forEach(function (o) { o.setAttribute('aria-pressed', String(o.dataset.state === '')); });
        apply();
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
