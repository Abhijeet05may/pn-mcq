<?php
/**
 * Group tests (lib/GroupTest.php): the ones staff make for institute
 * students, and the ones students make for their friends, with the form
 * that makes a new one. A staff test starts as a draft; it is checked and
 * sent on admin/group_test.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('group_tests');

$errors = [];
$old = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $old = $_POST;
    try {
        $g = GroupTest::create($_POST, null, (int)(Auth::user()['id'] ?? 0));
        flash('Group test made as a draft. Check its questions, invite students, then send it.');
        redirect('admin/group_test.php?id=' . (int)$g['id']);
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$who = in_array($_GET['who'] ?? '', ['staff', 'student'], true) ? $_GET['who'] : 'staff';
$rows = Db::all(
    "SELECT g.*, (SELECT COUNT(*) FROM group_test_members m WHERE m.group_test_id = g.id) AS members,
            (SELECT COUNT(*) FROM group_test_members m WHERE m.group_test_id = g.id AND m.attempt_id IS NOT NULL) AS started,
            s.name AS owner_name, u.display_name AS staff_name
       FROM group_tests g
       LEFT JOIN students s ON s.id = g.owner_student_id
       LEFT JOIN admin_users u ON u.id = g.staff_id
      WHERE g.made_by = ?" . GroupTest::staffListSql('g') . "
      ORDER BY (g.ends_at > NOW()) DESC, CASE WHEN g.ends_at > NOW() THEN g.starts_at END ASC, g.starts_at DESC
      LIMIT 200",
    [$who]
);
$madeCount = [];
foreach (Db::all('SELECT g.made_by, COUNT(*) AS n FROM group_tests g WHERE 1=1' . GroupTest::staffListSql('g') . ' GROUP BY g.made_by') as $r) {
    $madeCount[(string)$r['made_by']] = (int)$r['n'];
}
$exams = Exams::offered();
$examPick = (string)($old['category'] ?? ($exams[0] ?? ''));
$picked = Attempt::chapterList($old['chapters'] ?? []);
$startsVal = (string)($old['starts'] ?? date('Y-m-d\TH:i', (int)(ceil((time() + 3600) / 1800) * 1800)));
$levelPick = (string)($old['level'] ?? 'mixed');
$countPick = (int)($old['count'] ?? 30);
$stateLabel = ['draft' => ['Draft', 'pill-warn'], 'waiting' => ['Sent, upcoming', ''], 'live' => ['Live now', 'pill-ok'],
               'over' => ['Over', ''], 'cancelled' => ['Cancelled', 'pill-danger']];

$now = time();
$counts = ['live' => 0, 'waiting' => 0, 'draft' => 0, 'over' => 0, 'cancelled' => 0];
foreach ($rows as &$g) {
    $g['state'] = GroupTest::state($g, $now);
    $counts[$g['state']]++;
}
unset($g);

/** "in 2 h 10 min", "started 5 min ago", "ended 3 days ago". */
$relative = static function (array $g) use ($now): string {
    $span = static function (int $s): string {
        if ($s < 3600) {
            return max(1, (int)round($s / 60)) . ' min';
        }
        if ($s < 86400) {
            $h = intdiv($s, 3600);
            $m = (int)round(($s % 3600) / 60);
            return $h . ' h' . ($m ? ' ' . $m . ' min' : '');
        }
        $d = (int)round($s / 86400);
        return $d . ($d === 1 ? ' day' : ' days');
    };
    $start = strtotime((string)$g['starts_at']);
    $end = strtotime((string)$g['ends_at']);
    return match (true) {
        $g['state'] === 'cancelled' => 'Cancelled',
        $now < $start               => 'Starts in ' . $span($start - $now),
        $now < $end                 => 'Started ' . $span($now - $start) . ' ago · ends in ' . $span($end - $now),
        default                     => 'Ended ' . $span($now - $end) . ' ago',
    };
};
$chip = static function (string $exam): string {
    $colour = Course::colour($exam);
    return '<span class="gl-chip" style="background: var(--s-x-' . e($colour) . '-soft); color: var(--s-x-' . e($colour) . ');" title="' . e($exam) . '">'
        . e(Course::badge($exam)) . '</span>';
};

$pageTitle = 'Group tests';
$area      = AREA_ADMIN;
$navKey    = 'group-tests';
// The new test's form is a window (1.95.0), open again with what was typed when it came back refused.
$formOpen = (bool)$errors;
require __DIR__ . '/../includes/header.php';
?>
<style>
    .gl-top { display: flex; align-items: center; gap: var(--space-3); flex-wrap: wrap; margin-bottom: var(--space-4); }
    .gl-top .stat-grid { flex: 1; margin-bottom: 0; min-width: 300px; }
    .stat-card.is-live { border-color: var(--state-success); }
    .stat-card.is-live .stat-val { color: var(--state-success); }

    .gl-bar { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: center; justify-content: space-between; padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--border); }
    .gl-seg { display: inline-flex; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; }
    .gl-seg a { padding: 7px 14px; font-size: 14px; color: var(--text-secondary); text-decoration: none; background: var(--surface-raised); }
    .gl-seg a + a { border-left: 1px solid var(--border); }
    .gl-seg a b { font-weight: 600; color: var(--text-muted); margin-left: 4px; }
    .gl-seg a.is-on { background: var(--accent); color: var(--text-on-accent); }
    .gl-seg a.is-on b { color: inherit; opacity: .8; }
    .gl-tabs { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .gl-tab { padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); color: var(--text-secondary); font: inherit; font-size: 13px; background: var(--surface-raised); cursor: pointer; }
    .gl-tab b { font-weight: 600; color: var(--text-muted); margin-left: 4px; }
    .gl-tab:hover { border-color: var(--accent); color: var(--text-primary); }
    .gl-tab[aria-pressed="true"] { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
    .gl-tab[aria-pressed="true"] b { color: var(--accent); }
    .gl-find { display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center; }
    .gl-find .form-control { width: auto; min-width: 200px; }

    .gl-list { display: grid; }
    .gl-row { display: grid; grid-template-columns: 72px minmax(0, 1fr) auto; gap: var(--space-4); align-items: center; padding: var(--space-4); border-top: 1px solid var(--border); }
    .gl-row:first-child { border-top: 0; }
    .gl-row[hidden] { display: none; }
    .gl-row.is-live { background: var(--state-success-soft); }
    .gl-row.is-dim .gl-title, .gl-row.is-dim .gl-date { opacity: .65; }
    .gl-date { text-align: center; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); overflow: hidden; }
    .gl-date .m { display: block; font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; padding: 3px 0; background: var(--surface-sunken); color: var(--text-secondary); }
    .gl-row.is-live .gl-date .m { background: var(--state-success); color: var(--text-on-accent); }
    .gl-date .d { display: block; font-size: 24px; font-weight: 700; line-height: 1.15; color: var(--text-primary); padding-top: 2px; }
    .gl-date .t { display: block; font-size: 11px; color: var(--text-muted); padding-bottom: 4px; }
    .gl-main { min-width: 0; display: grid; gap: 4px; }
    .gl-line { display: flex; align-items: center; gap: var(--space-2); flex-wrap: wrap; }
    .gl-title { margin: 0; font-size: 16px; font-weight: 600; color: var(--text-primary); }
    .gl-title a { color: inherit; text-decoration: none; }
    .gl-title a:hover { color: var(--accent); }
    .gl-meta { display: flex; flex-wrap: wrap; gap: 4px 14px; font-size: 13px; color: var(--text-muted); }
    .gl-when { font-size: 13px; color: var(--text-secondary); }
    .gl-row.is-live .gl-when { color: var(--state-success); font-weight: 600; }
    .gl-chip { display: inline-grid; place-items: center; min-width: 32px; height: 22px; padding: 0 6px; border-radius: 6px; font-size: 11px; font-weight: 800; letter-spacing: .02em; }
    .gl-side { display: flex; align-items: center; gap: var(--space-4); }
    .gl-people { width: 130px; font-size: 13px; color: var(--text-secondary); }
    .gl-people b { font-size: 16px; color: var(--text-primary); font-variant-numeric: tabular-nums; }
    .gl-bar-mini { height: 5px; border-radius: 3px; background: var(--surface-sunken); overflow: hidden; margin-top: 5px; }
    .gl-bar-mini i { display: block; height: 100%; background: var(--state-success); }
    @media (max-width: 720px) {
        .gl-row { grid-template-columns: 60px minmax(0, 1fr); }
        .gl-side { grid-column: 1 / -1; justify-content: space-between; }
    }
    .gl-none { padding: var(--space-6) var(--space-4); text-align: center; color: var(--text-muted); }
    .gl-none[hidden] { display: none; }
    .gl-empty { text-align: center; padding: var(--space-7) var(--space-4); }
    .gl-empty h3 { margin: 0 0 var(--space-2); font-size: 19px; }
    .gl-empty p { margin: 0 auto var(--space-4); max-width: 520px; color: var(--text-secondary); }

    /* The form */
    .gn-layout { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: var(--space-5); align-items: start; }
    @media (max-width: 1100px) { .gn-layout { grid-template-columns: minmax(0, 1fr); } }
    .gn-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: var(--space-3) var(--space-4); }
    .gn-sub { display: block; font-size: 12px; color: var(--text-muted); margin-top: 4px; }
    .gn-chhead { display: flex; justify-content: space-between; align-items: center; gap: var(--space-2); flex-wrap: wrap; margin-bottom: var(--space-2); }
    .gn-chhead .form-control { width: auto; min-width: 200px; }
    .gn-picked { font-size: 13px; color: var(--text-secondary); }
    .gn-picked.is-warn { color: var(--state-warning); }
    .gt-chlist { max-height: 260px; overflow-y: auto; display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
                 gap: 4px; padding: var(--space-2); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-sunken); }
    .gt-chlist[hidden] { display: none; }
    .gt-chlist label { display: flex; gap: 8px; align-items: center; font-size: 14px; padding: 6px 8px; margin: 0; border-radius: var(--radius); background: var(--surface-raised); border: 1px solid transparent; cursor: pointer; font-weight: 400; }
    .gt-chlist label:hover { border-color: var(--border-strong); }
    .gt-chlist label:has(input:checked) { border-color: var(--accent); background: var(--accent-soft); color: var(--accent); }
    .gt-chlist label[hidden] { display: none; }
    /* Shorter in the window, so the whole form shows on a computer screen (1.95.0). */
    dialog.pp .gt-chlist { max-height: 170px; }
    .gt-chlist .gt-subj { grid-column: 1 / -1; margin: 6px 0 0; font-size: 12px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--text-muted); }
    .gn-seg { display: inline-flex; flex-wrap: wrap; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; }
    .gn-seg label { margin: 0; cursor: pointer; }
    .gn-seg input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .gn-seg span { display: block; padding: 7px 14px; font-size: 14px; font-weight: 400; color: var(--text-secondary); background: var(--surface-raised); }
    .gn-seg label + label span { border-left: 1px solid var(--border); }
    .gn-seg input:checked + span { background: var(--accent); color: var(--text-on-accent); font-weight: 600; }
    .gn-seg input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: -3px; }
    .gn-quick { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
    .gn-quick button { padding: 3px 10px; border-radius: var(--radius-pill); border: 1px solid var(--border); background: var(--surface-raised); color: var(--text-secondary); font: inherit; font-size: 12px; cursor: pointer; }
    .gn-quick button:hover { border-color: var(--accent); color: var(--accent); }
    .gn-steps { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); counter-reset: s; }
    .gn-steps li { display: grid; grid-template-columns: 26px minmax(0, 1fr); gap: var(--space-2); font-size: 13px; color: var(--text-secondary); line-height: 1.45; counter-increment: s; }
    .gn-steps li::before { content: counter(s); display: grid; place-items: center; width: 24px; height: 24px; border-radius: 50%; background: var(--accent-soft); color: var(--accent); font-weight: 700; font-size: 12px; }
    .gn-steps b { color: var(--text-primary); display: block; }
    .gn-steps li.is-now::before { background: var(--accent); color: var(--text-on-accent); }
</style>

<?= pp_assets() ?>

<div class="gl-top">
    <div class="stat-grid">
        <div class="stat-card<?= $counts['live'] ? ' is-live' : '' ?>"><div class="stat-val"><?= $counts['live'] ?></div><div class="stat-label">Live now</div></div>
        <div class="stat-card"><div class="stat-val"><?= $counts['waiting'] ?></div><div class="stat-label">Sent, upcoming</div></div>
        <?php if ($who === 'staff'): ?>
            <div class="stat-card"><div class="stat-val"><?= $counts['draft'] ?></div><div class="stat-label">Drafts to send</div></div>
        <?php endif; ?>
        <div class="stat-card"><div class="stat-val"><?= $counts['over'] ?></div><div class="stat-label">Over</div></div>
    </div>
    <?php if ($exams): ?><a class="btn btn-primary" href="group_tests.php?open=new#pp-new" data-pp="pp-new">+ Make a group test</a><?php endif; ?>
</div>

<div class="panel">
    <div class="gl-bar">
        <nav class="gl-seg" aria-label="Who made them">
            <a href="?who=staff" class="<?= $who === 'staff' ? 'is-on' : '' ?>"<?= $who === 'staff' ? ' aria-current="page"' : '' ?>>Made by the institute<b><?= $madeCount['staff'] ?? 0 ?></b></a>
            <a href="?who=student" class="<?= $who === 'student' ? 'is-on' : '' ?>"<?= $who === 'student' ? ' aria-current="page"' : '' ?>>Made by students<b><?= $madeCount['student'] ?? 0 ?></b></a>
        </nav>
        <?php if ($rows): ?>
            <div class="gl-find">
                <div class="gl-tabs" role="group" aria-label="Show">
                    <button type="button" class="gl-tab" data-state="" aria-pressed="true">All<b><?= count($rows) ?></b></button>
                    <?php foreach (['live' => 'Live', 'waiting' => 'Upcoming', 'draft' => 'Drafts', 'over' => 'Over', 'cancelled' => 'Cancelled'] as $k => $label): if (!$counts[$k]) continue; ?>
                        <button type="button" class="gl-tab" data-state="<?= e($k) ?>" aria-pressed="false"><?= e($label) ?><b><?= $counts[$k] ?></b></button>
                    <?php endforeach; ?>
                </div>
                <input type="search" class="form-control" id="gl-q" placeholder="Find a test" aria-label="Find a test">
            </div>
        <?php endif; ?>
    </div>

    <?php if (!$rows): ?>
        <div class="gl-empty">
            <?php if ($who === 'staff'): ?>
                <h3>No group tests yet</h3>
                <p>A group test is one paper sat by your students together at a set time, with the standings after. Press Make a group test.</p>
                <?php if ($exams): ?><a class="btn btn-primary" href="group_tests.php?open=new#pp-new" data-pp="pp-new">+ Make a group test</a><?php endif; ?>
            <?php else: ?>
                <h3>None made by students yet</h3>
                <p>Students with an account can make a test for their friends and share its link. Those tests appear here; staff can see them but not change them.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="gl-list" id="gl-list">
            <?php foreach ($rows as $g):
                [$label, $cls] = $stateLabel[$g['state']];
                $ts = strtotime((string)$g['starts_at']);
                $members = (int)$g['members'];
                $started = (int)$g['started'];
                $by = $g['made_by'] === 'staff' ? (string)($g['staff_name'] ?? 'staff') : (string)($g['owner_name'] ?? 'a student');
            ?>
                <div class="gl-row<?= $g['state'] === 'live' ? ' is-live' : '' ?><?= in_array($g['state'], ['over', 'cancelled'], true) ? ' is-dim' : '' ?>"
                     data-state="<?= e($g['state']) ?>" data-text="<?= e(mb_strtolower((string)$g['title'] . ' ' . GroupTest::chapterLabel($g) . ' ' . $by . ' ' . (string)$g['category'])) ?>">
                    <div class="gl-date" aria-label="<?= e(GroupTest::when((string)$g['starts_at'])) ?>">
                        <span class="m"><?= e(date('M', $ts)) ?></span>
                        <span class="d"><?= e(date('j', $ts)) ?></span>
                        <span class="t"><?= e(date('g:i a', $ts)) ?></span>
                    </div>
                    <div class="gl-main">
                        <div class="gl-line">
                            <h3 class="gl-title"><a href="<?= e(url('admin/group_test.php?id=' . (int)$g['id'])) ?>"><?= e((string)$g['title']) ?></a></h3>
                            <span class="pill <?= e($cls) ?>"><?= e($label) ?></span>
                        </div>
                        <div class="gl-meta">
                            <span class="gl-line" style="gap: 6px;"><?= $chip((string)$g['category']) ?><?= e(Exams::label((string)$g['category'])) ?></span>
                            <span><?= e(GroupTest::chapterLabel($g)) ?></span>
                            <span><?= (int)$g['question_count'] ?> questions · <?= (int)$g['duration_min'] ?> min<?= $g['level'] ? ' · ' . e(GroupTest::LEVELS[$g['level']] ?? (string)$g['level']) : '' ?></span>
                            <span>by <?= e($by) ?></span>
                        </div>
                        <div class="gl-when"><?= e($relative($g)) ?></div>
                    </div>
                    <div class="gl-side">
                        <div class="gl-people">
                            <b><?= $members ?></b> <?= $g['made_by'] === 'staff' ? ($members === 1 ? 'student' : 'students') : ($members === 1 ? 'member' : 'members') ?>
                            <?php if ($members && in_array($g['state'], ['live', 'over'], true)): ?>
                                <div class="gl-bar-mini" title="<?= $started ?> of <?= $members ?> started"><i style="width: <?= (int)round($started / max(1, $members) * 100) ?>%;"></i></div>
                                <span class="gn-sub"><?= $started ?> started</span>
                            <?php endif; ?>
                        </div>
                        <a class="btn btn-sm<?= $g['state'] === 'draft' ? ' btn-primary' : '' ?>" href="<?= e(url('admin/group_test.php?id=' . (int)$g['id'])) ?>"><?= $g['state'] === 'draft' ? 'Check and send' : 'Open' ?></a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="gl-none" id="gl-none" hidden>No test matches.</p>
    <?php endif; ?>
</div>

<?php if ($exams): ?>
<?= pp_open('new', 'Make a group test for your students', 'One paper sat together at a set time, with the standings after.', $formOpen, 'xwide') ?>
        <form method="post" action="group_tests.php" id="gn-form">
          <div class="pp-body">
            <?php foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; ?>
          <div class="gn-layout">
          <div style="display: grid; gap: var(--space-4); min-width: 0;">
            <?= csrf_field() ?>
            <div class="gn-grid" style="grid-template-columns: minmax(0, 2fr) minmax(200px, 1fr);">
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="gt-title">Name</label>
                    <input class="form-control" id="gt-title" name="title" required minlength="3" maxlength="120" value="<?= e((string)($old['title'] ?? '')) ?>" placeholder="Weekly test: Mechanics">
                    <span class="gn-sub">Students see it on the invitation and the test page.</span>
                </div>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="gt-exam">Exam</label>
                    <select class="form-control" id="gt-exam" name="category">
                        <?php foreach ($exams as $x): ?>
                            <option value="<?= e($x) ?>" <?= $x === $examPick ? 'selected' : '' ?>><?= e(Exams::label($x)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="gn-sub">Sets the marking and the chapters.</span>
                </div>
            </div>

            <div>
                <div class="gn-chhead">
                    <span class="form-label" style="margin: 0;">Chapters</span>
                    <span class="gn-picked" id="gn-picked" aria-live="polite"></span>
                    <input type="search" class="form-control" id="gn-chfind" placeholder="Find a chapter" aria-label="Find a chapter">
                </div>
                <?php foreach ($exams as $x): ?>
                    <div class="gt-chlist" data-exam="<?= e($x) ?>" <?= $x === $examPick ? '' : 'hidden' ?>>
                        <?php $gtSub = null; $gtRows = GroupTest::chapterRows($x); $gtMany = count(array_unique(array_column($gtRows, 'subject_id'))) > 1;
                        foreach ($gtRows as $gtRow): $cid = (int)$gtRow['id']; $cname = (string)$gtRow['name'];
                            if ($gtMany && $gtRow['subject_name'] !== $gtSub): $gtSub = $gtRow['subject_name']; ?><p class="gt-subj"><?= e((string)$gtSub) ?></p><?php endif; ?>
                            <label><input type="checkbox" name="chapters[]" value="<?= (int)$cid ?>" <?= in_array((int)$cid, $picked, true) && $x === $examPick ? 'checked' : '' ?> <?= $x === $examPick ? '' : 'disabled' ?>> <span><?= e($cname) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                <span class="gn-sub">None ticked: questions from every chapter. Up to <?= Attempt::MAX_CHAPTERS ?>. <button type="button" class="btn btn-sm" id="gn-clear" style="margin-left: 6px;">Clear</button></span>
            </div>

            <div>
                <span class="form-label">Level</span>
                <div class="gn-seg" role="radiogroup" aria-label="Level">
                    <?php foreach (GroupTest::LEVELS as $k => $label): ?>
                        <label><input type="radio" name="level" value="<?= e($k) ?>"<?= $levelPick === $k ? ' checked' : '' ?>><span><?= e($label) ?></span></label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="gn-grid">
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="gt-count">Questions</label>
                    <input class="form-control" type="number" id="gt-count" name="count" min="5" max="90" required value="<?= $countPick ?>">
                    <div class="gn-quick" data-for="gt-count"><?php foreach (GroupTest::COUNTS as $c): ?><button type="button" data-v="<?= $c ?>"><?= $c ?></button><?php endforeach; ?></div>
                    <span class="gn-sub">5 to 90.</span>
                </div>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="gt-starts">Starts at</label>
                    <input class="form-control" type="datetime-local" id="gt-starts" name="starts" required value="<?= e($startsVal) ?>">
                    <div class="gn-quick" id="gn-when"><button type="button" data-in="60">In an hour</button><button type="button" data-at="18">Today 6 pm</button><button type="button" data-tomorrow="10">Tomorrow 10 am</button></div>
                    <span class="gn-sub" id="gn-starts-note">Within the next <?= GroupTest::MAX_AHEAD_DAYS ?> days.</span>
                </div>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="gt-min">Minutes</label>
                    <input class="form-control" type="number" id="gt-min" name="minutes" min="5" max="240" value="<?= e((string)($old['minutes'] ?? '')) ?>" placeholder="At the exam's pace">
                    <div class="gn-quick" data-for="gt-min"><button type="button" data-v="30">30</button><button type="button" data-v="60">60</button><button type="button" data-v="90">90</button><button type="button" data-v="">Exam's pace</button></div>
                    <span class="gn-sub">Empty: worked out from the questions.</span>
                </div>
            </div>

          </div>
        <aside>
            <ol class="gn-steps">
                <li class="is-now"><span><b>Make the draft</b>The questions are picked now, the same paper for everyone.</span></li>
                <li><span><b>Check the questions</b>See each with its answer and swap any you do not want.</span></li>
                <li><span><b>Invite students</b>Institute students only, by batch or by name.</span></li>
                <li><span><b>Send it</b>Each student is emailed the link, with reminders about 30 and 15 minutes before. Nobody sees a question before the start.</span></li>
            </ol>
            <p class="hint" style="margin: var(--space-4) 0 0;">Nothing is sent yet. On the next page you check the questions, invite students and send it.</p>
        </aside>
          </div>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="group_tests.php">Cancel</a><button type="submit" class="btn btn-primary">Make the draft and pick its questions</button></div>
        </form>
<?= pp_close() ?>
<?php else: ?>
    <p class="hint">No exam has chapters yet, so a group test cannot be made.</p>
<?php endif; ?>
<script>
    (function () {
        // The list: filter by state and words, in place.
        var list = document.getElementById('gl-list');
        if (list) {
            var tabs = document.querySelectorAll('.gl-tab'), q = document.getElementById('gl-q'), none = document.getElementById('gl-none'), state = '';
            var apply = function () {
                var w = q.value.trim().toLowerCase(), shown = 0;
                list.querySelectorAll('.gl-row').forEach(function (r) {
                    var ok = (state === '' || r.dataset.state === state) && (w === '' || r.dataset.text.indexOf(w) !== -1);
                    r.hidden = !ok;
                    if (ok) shown++;
                });
                none.hidden = shown > 0;
            };
            tabs.forEach(function (t) {
                t.addEventListener('click', function () {
                    state = t.dataset.state;
                    tabs.forEach(function (o) { o.setAttribute('aria-pressed', String(o === t)); });
                    apply();
                });
            });
            q.addEventListener('input', apply);
        }

        // The form.
        var exam = document.getElementById('gt-exam');
        if (!exam) return;
        var max = <?= (int)Attempt::MAX_CHAPTERS ?>, find = document.getElementById('gn-chfind'), picked = document.getElementById('gn-picked');
        function current() { return document.querySelector('.gt-chlist[data-exam="' + CSS.escape(exam.value) + '"]'); }
        function count() {
            var l = current(), n = l ? l.querySelectorAll('input:checked').length : 0;
            picked.textContent = n === 0 ? 'Every chapter' : n + ' of ' + max + ' ticked';
            picked.classList.toggle('is-warn', n >= max);
            if (l) l.querySelectorAll('input').forEach(function (i) { if (!i.checked) i.disabled = n >= max; });
        }
        function sync() {
            document.querySelectorAll('.gt-chlist').forEach(function (l) {
                var on = l.dataset.exam === exam.value;
                l.hidden = !on;
                l.querySelectorAll('input').forEach(function (i) { i.disabled = !on; });
            });
            filter();
            count();
        }
        function filter() {
            var w = find.value.trim().toLowerCase(), l = current();
            if (!l) return;
            l.querySelectorAll('label').forEach(function (lab) { lab.hidden = w !== '' && lab.textContent.toLowerCase().indexOf(w) === -1; });
        }
        exam.addEventListener('change', sync);
        find.addEventListener('input', filter);
        document.getElementById('gn-form').addEventListener('change', function (e) { if (e.target.name === 'chapters[]') count(); });
        document.getElementById('gn-clear').addEventListener('click', function () {
            var l = current();
            if (l) l.querySelectorAll('input').forEach(function (i) { i.checked = false; });
            count();
        });
        document.querySelectorAll('.gn-quick[data-for]').forEach(function (box) {
            var input = document.getElementById(box.dataset.for);
            box.addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) { input.value = b.dataset.v; input.focus(); } });
        });
        var starts = document.getElementById('gt-starts');
        function local(d) {
            var p = function (n) { return (n < 10 ? '0' : '') + n; };
            return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
        }
        document.getElementById('gn-when').addEventListener('click', function (e) {
            var b = e.target.closest('button'), d = new Date();
            if (!b) return;
            if (b.dataset.in) { d = new Date(Math.ceil((Date.now() + b.dataset.in * 60000) / 300000) * 300000); }
            else if (b.dataset.at) { d.setHours(+b.dataset.at, 0, 0, 0); if (d < new Date()) d.setDate(d.getDate() + 1); }
            else { d.setDate(d.getDate() + 1); d.setHours(+b.dataset.tomorrow, 0, 0, 0); }
            starts.value = local(d);
            starts.dispatchEvent(new Event('input'));
        });
        var note = document.getElementById('gn-starts-note');
        starts.addEventListener('input', function () {
            var d = new Date(starts.value);
            if (isNaN(d)) return;
            var mins = Math.round((d - Date.now()) / 60000);
            note.textContent = mins < 5 ? 'Choose a time at least 5 minutes from now.'
                : 'Starts in ' + (mins < 60 ? mins + ' min' : (mins < 1440 ? Math.floor(mins / 60) + ' h ' + (mins % 60) + ' min' : (Math.round(mins / 1440) === 1 ? '1 day' : Math.round(mins / 1440) + ' days'))) + '.';
            note.style.color = mins < 5 ? 'var(--state-warning)' : '';
        });
        sync();
    })();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
