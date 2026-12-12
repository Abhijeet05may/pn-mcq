<?php
/**
 * A signed-in student's dashboard: the test they left running, what is
 * open or coming up, how they are doing, and every paper they have sat.
 *
 * Laid out for a phone first, as most students open it on one: a hero
 * with today's goal, then cards in a single column and a tab bar at the
 * bottom. From 900px the hero runs across the top over two columns.
 * Styles: assets/css/student-home.css.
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
// Every way of signing in lands here: a group test's link the student
// opened before signing in takes them back to it, once.
if (!empty($_SESSION['after_signin'])) {
    $back = (string)$_SESSION['after_signin'];
    unset($_SESSION['after_signin']);
    if (preg_match('#^student/group\.php\?c=[a-z0-9]{6,16}$#', $back)) {
        redirect($back);
    }
}
$me = $_SESSION['student'];
// Where the institute hides results, this page must not show them by
// another route: no scores, percentages, trend or weak chapters.
$showResult = get_setting('show_result_to_student') === '1';

Attempt::expireStale();

$running = null;
foreach (Db::all(
    "SELECT * FROM quiz_attempts WHERE student_id = ? AND status = 'in_progress' AND mode <> 'daily' ORDER BY started_at DESC LIMIT 3",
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
            a.total_questions, a.correct_count, a.wrong_count, a.attempted_count, a.chapter_ids, a.group_test_id, a.teacher_test_id,
            p.name AS pattern_name, c.name AS chapter_name
       FROM quiz_attempts a
       LEFT JOIN exam_patterns p ON p.id = a.pattern_id
       LEFT JOIN chapters c ON c.id = a.chapter_id
      WHERE a.student_id = ? AND a.status <> 'in_progress' AND " . Attempt::shownSql('a') . "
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
      WHERE student_id = ? AND status <> 'in_progress' AND " . Attempt::shownSql('quiz_attempts'),
    [$studentId]
);
$accuracy = (int)$stats['attempted'] > 0
    ? (int)round(100 * (int)$stats['correct'] / (int)$stats['attempted'])
    : null;
$avgPct = $stats['avg_pct'] !== null ? (int)round((float)$stats['avg_pct']) : null;

function home_title(array $a): string
{
    if ($a['mode'] === 'daily') {
        return 'Daily revision';
    }
    if ($a['mode'] === 'mock') {
        return $a['pattern_name'] ?: 'Mock test';
    }
    if ($a['mode'] === 'group' || $a['mode'] === 'teacher') {
        return Attempt::title($a);
    }
    return Attempt::chapterLabel($a['chapter_name'], $a['chapter_ids'] ?? null) . ' practice';
}

function home_pct(array $a): ?int
{
    return (float)$a['max_score'] > 0 ? (int)round(100 * (float)$a['score'] / (float)$a['max_score']) : null;
}

/** The colour a score carries: red below zero, amber below 40%, else green. */
function home_tone(?int $pct): string
{
    if ($pct === null) {
        return '';
    }
    return $pct < 0 ? 'bad' : ($pct < 40 ? 'warn' : 'ok');
}

/** "1:42:10" for a running clock. */
function home_clock(int $s): string
{
    return sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
}

/** "4" for 4.0, "-1.5" for -1.5: marks without a trailing ".0". */
function home_num($v): string
{
    return (string)(float)$v;
}

/** Line icons for this page, drawn in the text colour. */
function home_icon(string $k): string
{
    static $paths = [
        'play'     => '<path d="M7 4.5v15l12-7.5z"/>',
        'timer'    => '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5M9 2h6"/>',
        'flame'    => '<path d="M12 3c1 3.5 5 5.5 5 10a5 5 0 0 1-10 0c0-2.2 1-3.6 2-4.6.3 1.6 1.2 2.6 2.2 2.6 0-3.4.8-5.6.8-8z"/>',
        'id'       => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="12" r="2.5"/><path d="M14 10h4M14 14h4"/>',
        'group'    => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M21.5 20a6.5 6.5 0 0 0-3.5-5.8"/>',
        'tests'    => '<path d="M9 4h6v3H9z"/><path d="M9 5.5H6.5A1.5 1.5 0 0 0 5 7v12.5A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5V7a1.5 1.5 0 0 0-1.5-1.5H15M9 12l2 2 4-4"/>',
        'target'   => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.2"/>',
        'check'    => '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16.5 9.5"/>',
        'notebook' => '<path d="M5 4.5A1.5 1.5 0 0 1 6.5 3H19v15H6.5A1.5 1.5 0 0 0 5 19.5z"/><path d="M5 19.5A1.5 1.5 0 0 0 6.5 21H19v-3M9 7h6M9 10.5h4"/>',
        'chart'    => '<path d="M4 20V10M10 20V4M16 20v-7M21 20H3"/>',
        'doubt'    => '<path d="M20 15a2 2 0 0 1-2 2H8l-4 4V5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2z"/><path d="M10 8.5a2 2 0 1 1 2.8 1.8c-.5.2-.8.7-.8 1.2M12 14h.01"/>',
        'user'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'bell'     => '<path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/>',
        'flag'     => '<path d="M5 21V4h11l-2 4 2 4H5"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'layers'   => '<path d="M12 3l9 5-9 5-9-5z"/><path d="M3 13l9 5 9-5"/>',
        'book'     => '<path d="M12 6.5C10.5 5 8 4.5 4 4.5v14c4 0 6.5.5 8 2 1.5-1.5 4-2 8-2v-14c-4 0-6.5.5-8 2z"/><path d="M12 6.5v14"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($paths[$k] ?? '') . '</svg>';
}

// The last ten scored tests, oldest first, for the bar chart.
$trend = [];
foreach (array_slice($history, 0, 10) as $a) {
    $p = home_pct($a);
    if ($p !== null) {
        $ts = (int)strtotime((string)$a['started_at']);
        $trend[] = ['pct' => $p, 'title' => home_title($a), 'date' => date('j M', $ts), 'day' => date('j', $ts), 'mon' => date('M', $ts)];
    }
}
$trend = array_reverse($trend);

// The chapters to go back to: lowest share of fully correct answers,
// among chapters with enough answers to mean something.
$weak = Db::all(
    "SELECT c.name, COUNT(*) AS attempted, SUM(aa.result = 'correct') AS correct
       FROM attempt_answers aa
       JOIN quiz_attempts a ON a.id = aa.attempt_id
       JOIN questions q     ON q.id = aa.question_id
       JOIN chapters c      ON c.id = q.chapter_id
      WHERE a.student_id = ? AND a.status <> 'in_progress' AND " . Attempt::shownSql('a') . "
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

// Notices for everyone, and for any batch the student is in (migration 042).
$myBatchIds = Batch::idsOf($studentId) ?: [0];
$notices = Db::all(
    "SELECT title, body, created_at FROM announcements
      WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > NOW())
        AND (batch_id IS NULL OR batch_id IN (" . implode(',', array_fill(0, count($myBatchIds), '?')) . "))
      ORDER BY created_at DESC LIMIT 5",
    $myBatchIds
);
// Notes a teacher chose to show the student (migration 046), as from "your teacher".
$teacherNotes = [];
try {
    $teacherNotes = Db::all('SELECT body, created_at FROM teacher_feedback WHERE student_id = ? AND show_student = 1 ORDER BY id DESC LIMIT 3', [$studentId]);
} catch (PDOException $e) {
    // Before migration 046: none.
}
// Today's classes of their batches (migration 049), with the live link when it is open; at the
// top of the page since 2.9.0, and with none today the next class (includes/class_card.php).
require_once __DIR__ . '/../includes/class_card.php';
$classesOn = Features::on('timetable') && Timetable::ready() && Batch::idsOf((int)$studentId);
$todayClasses = $classesOn ? Timetable::forStudent($studentId, date('Y-m-d'), date('Y-m-d')) : [];
$nextClass = $classesOn && !$todayClasses ? class_next_after_today((int)$studentId) : null;
$classMarks = $todayClasses && Features::on('attendance') && Attendance::ready() ? Attendance::studentMarks((int)$studentId, date('Y-m-d'), date('Y-m-d')) : [];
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
$isUser     = ($me['type'] ?? '') === Student::TYPE_USER;
$myPlan     = $isUser ? Plans::active($studentId) : null;
$showPlans  = $isUser && !$myPlan && Plans::all(true);

$hour     = (int)date('G');
$greeting = $hour < 12 ? 'Good morning,' : ($hour < 17 ? 'Good afternoon,' : 'Good evening,');
$goalPct  = min(100, (int)round(100 * $today / max(1, $goal)));

$pastShown = 6;

// The first visit to the dashboard is welcomed, once (lib/Welcome.php, migration 087).
$welcome = Welcome::claim($studentId) ? Welcome::content() : null;
// What is new since they last looked, once after signing in (lib/SignInNews.php).
// The welcome comes first; the news waits for the next visit to the dashboard.
$signinNews = $welcome || !Inbox::ready() ? ['items' => [], 'more' => 0]
    : SignInNews::take('student', static fn(): array => Inbox::student($studentId), SignInNews::since(Inbox::seenAt('student', $studentId), 'student', $studentId));

require_once __DIR__ . '/../includes/student_shell.php';

// What waits for them, and the pages they reach most (2.10.0). Both read the menu
// (student_menu()), so nothing is offered here that the menu leaves out, and each
// count is the one the menu shows.
$menuItems = [];
foreach (student_menu()['groups'] as $g) {
    if (is_array($g)) {
        foreach ($g as $it) {
            $menuItems[$it[0]] = $it;
        }
    }
}
$waiting = static fn(string $k): int => isset($menuItems[$k]) && is_int($menuItems[$k][3] ?? null) ? (int)$menuItems[$k][3] : 0;
$plural = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);

$todo = [];
if ($n = $waiting('homework')) {
    $todo[] = ['homework', $plural($n, 'homework to hand in', 'pieces of homework to hand in'), url('student/homework.php'), ''];
}
if ($n = $waiting('class-tests')) {
    $todo[] = ['class-tests', $plural($n, 'class test open', 'class tests open'), url('student/tests.php'), ''];
}
if ($n = $waiting('dpp')) {
    $todo[] = ['dpp', $plural($n, 'DPP to do', 'DPPs to do'), url('student/dpp.php'), ''];
}
if ($assigned) {
    $todo[] = ['mock', $plural(count($assigned), 'test set for you', 'tests set for you'), '#set-for-you', ''];
}
if (!empty($menuItems['groups'][3])) {
    $todo[] = ['groups', 'A group test is starting', url('student/groups.php'), ''];
}
if (isset($menuItems['fees']) && Fees::ready()) {
    foreach (Fees::accountsOf((int)$studentId) as $fa) {
        $nx = $fa['next'] ?? null;
        if ($nx && ($nx['state'] === 'overdue' || $nx['due_on'] <= date('Y-m-d', strtotime('+7 days')))) {
            $todo[] = ['fees', ($nx['state'] === 'overdue' ? 'Fee overdue: ' : 'Fee due ' . date('j M', (int)strtotime((string)$nx['due_on'])) . ': ')
                . Fees::money((int)$nx['owed']), url('student/fees.php'), $nx['state'] === 'overdue' ? 'bad' : 'warn'];
            break;
        }
    }
}
if ($n = $waiting('messages')) {
    $todo[] = ['messages', $plural($n, 'unread message', 'unread messages'), url('student/chat.php'), ''];
}
if (isset($menuItems['doubts']) && $answeredDoubts) {
    $todo[] = ['doubts', $plural($answeredDoubts, 'doubt answered', 'doubts answered'), url('student/doubts.php'), 'ok'];
}
if ($n = $waiting('surveys')) {
    $todo[] = ['surveys', $plural($n, 'survey to answer', 'surveys to answer'), url('student/surveys.php'), ''];
}

// Quick access: up to ten pages in this order, each only when the menu has it (2.10.1: Practice
// and Group tests too, owner's request). Mock papers are the hero's and the tab bar's.
// Teachers are the ones of the batches they are in; a user with none has the office only.
$hasTeachers = (bool)Batch::idsOf((int)$studentId);
$quickSub = [
    'classes'     => $todayClasses ? $plural(count($todayClasses), 'class today', 'classes today') : 'Every class by date',
    'practice'    => 'Chapter-wise tests',
    'homework'    => $waiting('homework') ? $waiting('homework') . ' to hand in' : 'Up to date',
    'class-tests' => $waiting('class-tests') ? $waiting('class-tests') . ' open' : 'From your teachers',
    'dpp'         => $waiting('dpp') ? $waiting('dpp') . ' to do' : 'Daily practice',
    'groups'      => !empty($menuItems['groups'][3]) ? 'Starting soon' : 'With your friends',
    'notes'       => 'Read and revise',
    'worksheets'  => 'With answer keys',
    'lectures'    => 'Recorded classes',
    'notebook'    => $showResult ? $toRevise . ' to revise' : 'Your mistakes',
    'doubts'      => $answeredDoubts ? $answeredDoubts . ' answered' : ($hasTeachers ? 'Ask a teacher' : 'Ask about a question'),
    'ai-teacher'  => 'Ask any question',
    'messages'    => $waiting('messages') ? $waiting('messages') . ' unread' : ($hasTeachers ? 'Your teachers' : 'Write to the office'),
    'progress'    => 'Chapter map',
    'results'     => 'Every test you sat',
    'calendar'    => 'Holidays and exams',
    'fees'        => 'Dues and receipts',
    'syllabus'    => 'What is in the course',
    'reference'   => 'Books and more',
    'badges'      => 'What you have earned',
    'tickets'     => 'Ask the office',
];
$quick = [];
foreach (array_keys($quickSub) as $k) {
    // A page locked for them stays in the menu (it says how to get it), not here.
    if ($k === 'progress' && !$progressOn) {
        continue;
    }
    if (isset($menuItems[$k]) && count($quick) < 10) {
        $quick[] = [$k, $menuItems[$k][1], $menuItems[$k][2], $quickSub[$k]];
    }
}

require_once __DIR__ . '/../includes/poster_carousel.php';
require_once __DIR__ . '/../includes/badges_view.php';
$posters = poster_carousel();
student_shell_start('Dashboard', 'home', [
    'head' => '<link rel="stylesheet" href="' . e(asset_url('assets/css/student-home.css')) . '">'
        . '<link rel="stylesheet" href="' . e(asset_url('assets/css/student-classes.css')) . '">',
]);

/** One past test as a list row. */
$pastRow = static function (array $a) use ($showResult): void {
    $pct = home_pct($a); ?>
    <li>
        <span class="ico" title="<?= $a['mode'] === 'mock' ? 'Mock paper' : ($a['mode'] === 'teacher' ? 'Class test' : 'Practice') ?>"><?= home_icon($a['mode'] === 'mock' ? 'timer' : ($a['mode'] === 'teacher' ? 'tests' : 'book')) ?></span>
        <div class="t-main">
            <div class="t-title"><?= e(home_title($a)) ?></div>
            <div class="s-small">
                <?= e(date('j M Y', (int)strtotime((string)$a['started_at']))) ?>
                <?php if ($showResult && (float)$a['max_score'] > 0): ?> · <?= e(home_num($a['score'])) ?>/<?= e(home_num($a['max_score'])) ?> marks<?php endif; ?>
                <?= $a['status'] === 'expired' ? ' · time ran out' : '' ?>
            </div>
        </div>
        <div class="t-end">
            <?php if ($showResult && $pct !== null): ?>
                <span class="s-pill <?= home_tone($pct) ?>"><?= $pct ?>%</span>
            <?php endif; ?>
            <form method="post" action="open_attempt.php">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                <button type="submit" class="s-btn quiet sm">View</button>
            </form>
        </div>
    </li>
<?php };
?>
<main class="s-main home">
    <?php if ($posters !== ''): ?><div class="o-poster"><?= $posters ?></div><?php endif; ?>
    <section class="hero o-hero" aria-label="Today">
        <div class="hero-main">
            <p class="hero-hi"><?= e($greeting) ?></p>
            <h1><?= e($me['name']) ?></h1>
            <div class="hero-meta">
                <?php if (Student::showsRoll($me)): ?>
                    <span class="hero-chip"><?= home_icon('id') ?>Roll <?= e($me['roll_no']) ?></span>
                <?php else: ?>
                    <span class="hero-chip"><?= home_icon('layers') ?><?= $myPlan ? e($myPlan['plan_name']) : 'Free account' ?></span>
                <?php endif; ?>
                <?php if (!empty($me['batch'])): ?>
                    <span class="hero-chip"><?= home_icon('group') ?><?= e($me['batch']) ?></span>
                <?php endif; ?>
                <span class="hero-chip"><?= home_icon('flame') ?><?= $streak > 0 ? $streak . '-day streak' : 'No streak yet' ?></span>
            </div>
        </div>
        <p class="hero-goal">
            <?= $today >= $goal
                ? 'Goal reached for today. Well done.'
                : e(($goal - $today) . ' more question' . ($goal - $today === 1 ? '' : 's') . ' to reach today\'s goal.') ?>
            <a href="<?= e(url('student/profile.php')) ?>">Change goal</a>
        </p>
        <div class="ring" role="img" aria-label="<?= e($today . ' of ' . $goal . ' questions answered today') ?>">
            <svg viewBox="0 0 100 100">
                <circle class="track" cx="50" cy="50" r="42"/>
                <?php if ($goalPct > 0): ?>
                    <circle class="fill" cx="50" cy="50" r="42" pathLength="100" stroke-dasharray="<?= $goalPct ?> 100"/>
                <?php endif; ?>
            </svg>
            <div class="ring-txt" aria-hidden="true"><b><?= $today ?>/<?= $goal ?></b><span>today</span></div>
        </div>
        <div class="hero-actions">
            <a class="s-btn" href="<?= e(url('student/select.php?mode=practice')) ?>"><?= home_icon('play') ?>Start practice</a>
            <a class="s-btn ghost" href="<?= e(url('student/select.php?mode=mock')) ?>"><?= home_icon('timer') ?>Mock papers</a>
        </div>
    </section>

    <?php if ($running):
        $total = max(1, (int)$running['total_questions']); ?>
        <section class="running o-running" aria-label="Test in progress">
            <div class="running-head">
                <span class="ico"><?= home_icon('clock') ?></span>
                <div style="min-width: 0;">
                    <div class="s-label">Test in progress</div>
                    <div class="s-row-title"><?= e($running['title']) ?></div>
                    <div class="s-small">
                        <?= e(home_clock(Attempt::secondsLeft($running))) ?> left ·
                        <?= (int)$running['answered'] ?> / <?= (int)$running['total_questions'] ?> answered
                    </div>
                    <div class="running-bar" aria-hidden="true"><span style="width: <?= min(100, (int)round(100 * (int)$running['answered'] / $total)) ?>%"></span></div>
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

    <?php if ($todayClasses || $nextClass): ?>
        <section class="s-card home-classes o-classes" aria-label="Today's classes">
            <div class="card-head"><div class="s-label">Today's classes</div><a class="s-small" href="<?= e(url('student/classes.php')) ?>">All classes &rsaquo;</a></div>
            <?php if ($todayClasses): ?>
                <div class="cl-list">
                    <?php $todayOpts = ['marks' => $classMarks, 'batch' => count(Batch::idsOf((int)$studentId)) > 1, 'notes' => ClassNotes::on() ? ClassNotes::forClasses($todayClasses) : []];
                    foreach ($todayClasses as $tc) { echo class_card($tc, $todayOpts); } ?>
                </div>
            <?php else: ?>
                <p class="cl-empty-line">No class today. Next: <?= e(class_day_word($nextClass['date']) . ', ' . Timetable::time($nextClass['starts_at']) . ', ' . ($nextClass['subject_name'] ?? 'Class')) ?>.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($todo): ?>
        <section class="s-card todo o-todo" aria-label="Still to do">
            <div class="card-head"><div class="s-label">Still to do</div></div>
            <div class="todo-list">
                <?php foreach ($todo as [$tk, $tx, $th, $tone]): ?>
                    <a class="todo-chip<?= $tone !== '' ? ' is-' . e($tone) : '' ?>" href="<?= e($th) ?>"><?= student_icon($tk) ?><span><?= e($tx) ?></span></a>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if (count($quick) >= 2): ?>
        <nav class="quick o-quick" aria-label="Quick access">
            <div class="card-head"><div class="s-label">Quick access</div></div>
            <div class="quick-grid">
                <?php foreach ($quick as [$qk, $ql, $qh, $qs]): ?>
                    <a class="quick-tile" href="<?= e($qh) ?>">
                        <span class="ico"><?= student_icon($qk) ?></span>
                        <span class="quick-tx"><b><?= e($ql) ?></b><small><?= e($qs) ?></small></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </nav>
    <?php endif; ?>

    <div class="col">
        <?php if (DailySet::available()):
            $daily = DailySet::today((int)$studentId);
            $dailyDone = $daily && $daily['status'] !== 'in_progress';
            $dailyAnswered = $daily && !$dailyDone ? (int)Db::value("SELECT COUNT(*) FROM attempt_answers WHERE attempt_id = ? AND answer_value IS NOT NULL AND answer_value <> ''", [(int)$daily['id']]) : 0; ?>
            <a class="s-card daily-card o-daily<?= $dailyDone ? ' is-done' : '' ?>" href="<?= e(url('student/daily.php')) ?>">
                <span class="ico"><?= home_icon($dailyDone ? 'check' : 'calendar') ?></span>
                <span class="daily-tx">
                    <b>Today's revision</b>
                    <span class="s-small"><?= $dailyDone
                        ? e((int)$daily['correct_count'] . ' of ' . (int)$daily['total_questions'] . ' right · a new set tomorrow')
                        : ($daily ? e($dailyAnswered . ' of ' . (int)$daily['total_questions'] . ' answered · carry on') : Attempt::DAILY_SIZE . ' questions, answers as you go') ?></span>
                </span>
                <span class="daily-go"><?= $dailyDone ? 'Review' : ($daily ? 'Continue' : 'Start') ?> &rsaquo;</span>
            </a>
        <?php endif; ?>
        <?php if ($assigned): ?>
            <section class="s-card o-assigned" id="set-for-you" aria-label="Tests set for you">
                <div class="card-head"><div class="s-label">Set for you</div></div>
                <div class="side-list">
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
                </div>
            </section>
        <?php endif; ?>

        <?php $groupTests = !Features::on('group_tests') ? [] : array_slice(array_values(array_filter(GroupTest::forStudent((int)$studentId, 10),
            static fn(array $g): bool => in_array(GroupTest::state($g), ['waiting', 'live'], true))), 0, 3);
        if ($groupTests): ?>
            <section class="s-card o-groups" aria-label="Group tests">
                <div class="card-head"><div class="s-label">Group tests</div><a class="s-small" href="<?= e(url('student/groups.php')) ?>">All</a></div>
                <div class="side-list">
                    <?php foreach ($groupTests as $g): $live = GroupTest::state($g) === 'live'; ?>
                        <a class="s-row" href="<?= e(url(GroupTest::path($g))) ?>">
                            <div>
                                <div class="s-row-title"><?= e($g['title']) ?></div>
                                <div class="s-row-sub"><?= e(GroupTest::when((string)$g['starts_at'])) ?> · <?= (int)$g['members'] ?> in it</div>
                            </div>
                            <span class="s-pill <?= $live ? 'live' : '' ?>"><?= $live ? 'Live now' : 'Upcoming' ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php // Class tests of the student's batches, coming or open and not started, beside the mock papers.
        $classTests = [];
        if ($studentId && Features::on('class_tests')) {
            foreach (TeacherTest::forStudent((int)$studentId) as $t) {
                $st = TeacherTest::state($t);
                if ($t['attempt_id'] === null && in_array($st, ['upcoming', 'open'], true)) {
                    $classTests[] = $t + ['state' => $st];
                }
            }
            usort($classTests, static fn(array $a, array $b): int => strcmp((string)$a['opens_at'], (string)$b['opens_at']));
            $classTests = array_slice($classTests, 0, 4);
        } ?>
        <section class="s-card o-upcoming" aria-label="Upcoming tests">
            <div class="card-head"><div class="s-label">Upcoming</div></div>
            <?php if ($classTests): ?>
                <div class="side-list">
                    <?php foreach ($classTests as $t): $open = $t['state'] === 'open'; ?>
                        <a class="s-row" href="<?= e(url($open ? 'student/instructions.php?mode=teacher&t=' . (int)$t['id'] : 'student/tests.php')) ?>">
                            <div>
                                <div class="s-row-title"><?= e((string)$t['title']) ?></div>
                                <div class="s-row-sub">Class test · <?= $open ? 'open until ' . e(fmt_datetime((string)$t['closes_at'])) : 'opens ' . e(fmt_datetime((string)$t['opens_at'])) ?><?= (int)$t['duration_min'] > 0 ? ' · ' . (int)$t['duration_min'] . ' min' : '' ?></div>
                            </div>
                            <span class="s-pill <?= $open ? 'live' : '' ?>"><?= $open ? 'Open now' : 'Soon' ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if (!$scheduled && !$classTests): ?>
                <p class="s-muted">No scheduled tests right now. Mock papers are open any time.</p>
            <?php elseif ($scheduled): ?>
                <div class="side-list">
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
                </div>
            <?php endif; ?>
        </section>

        <?php if ($showResult): ?>
            <div class="stats o-stats">
                <div class="stat">
                    <span class="ico"><?= home_icon('tests') ?></span>
                    <div><div class="stat-val"><?= (int)$stats['taken'] ?></div><div class="stat-lbl">Tests taken</div></div>
                </div>
                <div class="stat">
                    <span class="ico"><?= home_icon('target') ?></span>
                    <div><div class="stat-val<?= $avgPct !== null && $avgPct < 0 ? ' bad' : '' ?>"><?= $avgPct !== null ? $avgPct . '%' : '—' ?></div><div class="stat-lbl">Average score</div></div>
                </div>
                <div class="stat">
                    <span class="ico"><?= home_icon('check') ?></span>
                    <div><div class="stat-val"><?= $accuracy !== null ? $accuracy . '%' : '—' ?></div><div class="stat-lbl">Accuracy</div></div>
                </div>
            </div>

            <section class="s-card o-trend" aria-label="Score trend">
                <div class="card-head">
                    <div class="s-label">Score trend<?= count($trend) >= 2 ? ' · last ' . count($trend) . ' tests' : '' ?></div>
                </div>
                <?php if (count($trend) < 2): ?>
                    <p class="s-muted">Your scores are drawn here once you have finished two tests.</p>
                <?php else:
                    // The scale fits the scores (at least 0 to 20%), so low
                    // marks are still visible; the labels say where it ends.
                    $pcts = array_column($trend, 'pct');
                    $hi = max(20, (int)ceil(max($pcts) / 10) * 10);
                    $lo = min(0, (int)floor(min($pcts) / 10) * 10);
                    $span = $hi - $lo;
                    $zero = round(100 * $hi / $span, 2);
                    $n = count($trend); ?>
                    <div class="chart" style="--n: <?= $n ?>;" role="img"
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
                                    <li title="<?= e($t['title'] . ', ' . $t['date'] . ': ' . $t['pct'] . '%') ?>">
                                        <span class="bar<?= $t['pct'] < 0 ? ' neg' : '' ?>" style="<?= $pos ?>; height: <?= $h ?>%;"></span>
                                    </li>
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

        <section class="s-card o-past" id="results" aria-label="Past tests">
            <div class="card-head">
                <div class="s-label">Past tests</div>
                <?php if ($history): ?><a href="<?= e(url('student/results.php')) ?>">See all results</a><?php endif; ?>
            </div>
            <?php if (!$history): ?>
                <p class="s-muted">No tests yet. Start with a short chapter practice; your score, accuracy and trend fill in from there.</p>
            <?php else: ?>
                <ul class="tests">
                    <?php foreach (array_slice($history, 0, $pastShown) as $a) { $pastRow($a); } ?>
                </ul>
                <?php if (count($history) > $pastShown): ?>
                    <details class="tests-more">
                        <summary>Show <?= count($history) - $pastShown ?> more</summary>
                        <ul class="tests">
                            <?php foreach (array_slice($history, $pastShown) as $a) { $pastRow($a); } ?>
                        </ul>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>

    <div class="col">
        <?php if ($notices): ?>
            <section class="s-card o-notices" aria-label="Notices">
                <div class="card-head"><div class="s-label">Notices</div></div>
                <?php foreach ($notices as $nt): ?>
                    <div class="notice">
                        <div class="s-row-title"><?= e($nt['title']) ?></div>
                        <?php if ($nt['body']): ?><div class="notice-body"><?= e($nt['body']) ?></div><?php endif; ?>
                        <div class="s-small"><?= e(fmt_datetime($nt['created_at'])) ?></div>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <?php if ($teacherNotes): ?>
            <section class="s-card o-teacher" aria-label="From your teacher">
                <div class="card-head"><div class="s-label">From your teacher</div></div>
                <?php foreach ($teacherNotes as $tn): ?>
                    <div class="notice">
                        <div class="notice-body" style="white-space: pre-wrap;"><?= e((string)$tn['body']) ?></div>
                        <div class="s-small"><?= e(fmt_datetime((string)$tn['created_at'])) ?></div>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <?php if ($studentId && Badges::on()):
            Badges::checkSoon((int)$studentId);
            $myBadges = Badges::earned((int)$studentId); ?>
            <section class="s-card o-badges" aria-label="Badges">
                <div class="card-head"><div class="s-label">Badges<?= $myBadges ? ' · ' . count($myBadges) : '' ?></div><a class="s-small" href="<?= e(url('student/badges.php')) ?>">All</a></div>
                <?= $myBadges ? badge_chips($myBadges, 4) : '<p class="s-small s-muted" style="margin: 8px 0 0;">Finish a test to earn your first badge.</p>' ?>
            </section>
        <?php endif; ?>
        <?php if ($testsLeft !== null || $myPlan): ?>
            <section class="s-card plan-note o-plan" aria-label="My plan">
                <span class="ico"><?= home_icon('layers') ?></span>
                <div>
                    <?php if ($myPlan): ?>
                        <p>Your plan: <strong><?= e($myPlan['plan_name']) ?></strong> until <?= e(date('j M Y', strtotime((string)$myPlan['ends_at']))) ?>.</p>
                    <?php endif; ?>
                    <?php if ($testsLeft !== null): ?>
                        <p><?= $testsLeft > 0
                            ? e($testsLeft . ' test' . ($testsLeft === 1 ? '' : 's') . ' left today.')
                            : 'Today\'s tests are used. Come back tomorrow.' ?>
                            <?php if ($showPlans): ?><a href="<?= e(url('student/plans.php')) ?>">See plans</a><?php endif; ?></p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($showResult && $progressOn): ?>
            <section class="s-card weak o-weak" aria-label="Chapters to revise">
                <div class="card-head">
                    <div class="s-label">Chapters to revise</div>
                    <a href="<?= e(url('student/progress.php')) ?>">All chapters</a>
                </div>
                <?php if (!$weak): ?>
                    <p class="s-muted">Shown once you have answered at least three questions from a chapter.</p>
                <?php else: ?>
                    <ul class="s-list">
                        <?php foreach ($weak as $w):
                            $acc = (int)round(100 * (int)$w['correct'] / max(1, (int)$w['attempted'])); ?>
                            <li>
                                <span><?= e($w['name']) ?></span>
                                <span class="s-acc"><span class="s-bar" aria-hidden="true"><span class="<?= $acc < 40 ? 'low' : '' ?>" style="width: <?= $acc ?>%"></span></span><?= $acc ?>%</span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="s-card me o-profile" aria-label="My details">
            <div class="me-top">
                <img src="<?= e(avatar_url()) ?>" alt="">
                <div style="min-width: 0;">
                    <div class="s-row-title"><?= e($me['name']) ?></div>
                    <div class="s-small"><?= Student::showsRoll($me) ? 'Roll ' . e($me['roll_no']) : e($me['email'] ?: 'Personal account') ?></div>
                </div>
            </div>
            <?php // Without a roll number the email is already the line under the name. ?>
            <?php $emailRow = !empty($me['email']) && Student::showsRoll($me); ?>
            <?php if (!empty($me['batch']) || !empty($me['phone']) || $emailRow): ?>
                <dl>
                    <?php if (!empty($me['batch'])): ?><dt>Batch</dt><dd><?= e($me['batch']) ?></dd><?php endif; ?>
                    <?php if (!empty($me['phone'])): ?><dt>Phone</dt><dd><?= e($me['phone']) ?></dd><?php endif; ?>
                    <?php if ($emailRow): ?><dt>Email</dt><dd><?= e($me['email']) ?></dd><?php endif; ?>
                </dl>
            <?php endif; ?>
        </section>
    </div>
</main>
<?php if ($welcome): ?>
    <?php /* Printed open, so it shows without script too; the script makes it a modal window. */ ?>
    <dialog class="welcome" id="welcome" open aria-labelledby="welcome-title">
        <div class="welcome-head">
            <p class="welcome-kicker">Welcome to <?= e(brand_name()) ?></p>
            <h2 id="welcome-title">Hello, <?= e(trim(strtok($welcome['name'], ' ') ?: $welcome['name'])) ?></h2>
            <p>Your account is ready. This is your dashboard: your tests, results and what to do next start here.</p>
            <?php if ($welcome['roll'] !== '' || $welcome['batches'] !== ''): ?>
                <div class="welcome-facts">
                    <?php if ($welcome['roll'] !== ''): ?><span>Roll number <b><?= e($welcome['roll']) ?></b></span><?php endif; ?>
                    <?php if ($welcome['batches'] !== ''): ?><span>Batch <b><?= e($welcome['batches']) ?></b></span><?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="welcome-body">
            <?php if ($welcome['note'] !== ''): ?>
                <div class="welcome-note"><?= nl2br(e($welcome['note'])) ?></div>
            <?php endif; ?>
            <p class="welcome-sub">What you can do here</p>
            <ul class="welcome-list">
                <?php foreach ($welcome['points'] as $p): ?>
                    <li><a href="<?= e($p['href']) ?>"><span class="ico"><?= home_icon($p['icon']) ?></span>
                        <span><b><?= e($p['title']) ?></b><small><?= e($p['text']) ?></small></span></a></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($welcome['tests'] !== null): ?><p class="s-small welcome-tests"><?= e($welcome['tests']) ?></p><?php endif; ?>
        </div>
        <form method="dialog" class="welcome-foot">
            <?php if ($welcome['plans']): ?><a class="s-btn quiet" href="<?= e(url('student/plans.php')) ?>">See plans</a><?php endif; ?>
            <button type="submit" class="s-btn" autofocus>Go to my dashboard</button>
        </form>
    </dialog>
    <script>
    (function () {
        var d = document.getElementById('welcome');
        if (d && typeof d.showModal === 'function') { d.close(); d.showModal(); d.scrollTop = 0; }
    })();
    </script>
<?php endif; ?>
<?php
require_once __DIR__ . '/../includes/signin_news.php';
signin_news_window($signinNews, 'student', url('student/inbox.php'), url('student/news_seen.php'), 'student/home.php');
student_shell_end(); ?>
