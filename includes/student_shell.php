<?php
/**
 * The frame round every student page except the test screen and the
 * entry forms: a sidebar with the menu, the student and the day/night
 * switch (from 900px, fixed at the left and foldable to icons; below
 * that a drawer opened from the top bar, beside the phone tab bar), the
 * site footer, and the closing tags.
 *
 *     student_shell_start('Practice', 'practice');
 *     ... page ...
 *     student_shell_end();
 *
 * A guest has no dashboard or history, so their menu is Practice and
 * Mocks only, with a way to sign in when sign-in is offered.
 */

declare(strict_types=1);

require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/site_footer.php';

/** One line icon of the student menu, drawn in the text colour. */
function student_icon(string $k): string
{
    static $icons = null;
    $icons ??= [
        'home'     => '<path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'daily'    => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4M8.5 15l2.5 2.5 4.5-5"/>',
        'practice' => '<path d="M4 5h16M4 12h16M4 19h10"/>',
        'groups'   => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20a6 6 0 0 1 12 0"/><circle cx="17" cy="9" r="2.6"/><path d="M15.5 14.2A5 5 0 0 1 21 19"/>',
        'mock'     => '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2 2M9 2h6"/>',
        'report-cards' => '<rect x="4" y="3" width="16" height="18" rx="1"/><path d="M8 8h8M8 12h5M8 16h3M15 15l1.5 1.5L19 14"/>',
        'offline-marks' => '<path d="M14 3H6a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8z"/><path d="M14 3v5h5M8.5 13h7M8.5 17h4"/>',
        'class-tests' => '<path d="M9 3h6v3H9z"/><path d="M15 4.5h3a1 1 0 0 1 1 1V20a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V5.5a1 1 0 0 1 1-1h3"/><path d="M8.5 12l2 2 4-4M8.5 17.5h7"/>',
        'results'  => '<path d="M5 20V10M12 20V4M19 20v-7"/>',
        'notebook' => '<path d="M5 4h11a3 3 0 0 1 3 3v13H8a3 3 0 0 1-3-3z"/><path d="M5 17a3 3 0 0 1 3-3h11"/>',
        'progress' => '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
        'badges'   => '<circle cx="12" cy="9" r="6"/><path d="M8.5 14L7 22l5-3 5 3-1.5-8"/>',
        'timetable' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4M8 14h3M8 17h6"/>',
        'classes' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4M8 14h3M8 17h6"/>',
        'homework' => '<path d="M9 4h6a1 1 0 0 1 1 1v1H8V5a1 1 0 0 1 1-1z"/><path d="M8 5H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><path d="M8.5 13.5l2.5 2.5 4.5-5"/>',
        'lectures' => '<rect x="2" y="5" width="15" height="14" rx="2"/><path d="M17 10l5-3v10l-5-3z"/>',
        'notes'    => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/>',
        'dpp'      => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        'worksheets' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h4"/><path d="M15 16l1.5 1.5L19 15"/>',
        'syllabus' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20V3H6.5A2.5 2.5 0 0 0 4 5.5z"/><path d="M4 19.5A2.5 2.5 0 0 0 6.5 22H20v-5"/><path d="M9 7h7M9 11h5"/>',
        'reference' => '<path d="M2 4h6a4 4 0 0 1 4 4v13a3 3 0 0 0-3-3H2z"/><path d="M22 4h-6a4 4 0 0 0-4 4v13a3 3 0 0 1 3-3h7z"/>',
        'inbox'    => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/><path d="M8 14h.01M12 14h.01M16 14h.01M8 17h.01M12 17h.01"/>',
        'messages' => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.4A8 8 0 1 1 21 12z"/><path d="M8 11h8M8 14h5"/>',
        'ai-teacher' => '<path d="M12 3l1.8 4.6L18.5 9l-4.7 1.4L12 15l-1.8-4.6L5.5 9l4.7-1.4z"/><path d="M18 15l.8 2.2L21 18l-2.2.8L18 21l-.8-2.2L15 18l2.2-.8z"/>',
        'doubts'   => '<path d="M20 15a2 2 0 0 1-2 2H8l-4 4V5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2z"/><path d="M10 8.5a2 2 0 1 1 2.8 1.8c-.5.2-.8.7-.8 1.2M12 14h.01"/>',
        'plans'    => '<path d="M12 3l9 5-9 5-9-5z"/><path d="M3 13l9 5 9-5"/>',
        'surveys'  => '<path d="M9 3h6v3H9z"/><path d="M15 4.5h3a1 1 0 0 1 1 1V20a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V5.5a1 1 0 0 1 1-1h3"/><path d="M8.5 11h1M12 11h3.5M8.5 15h1M12 15h3.5"/>',
        'tickets'  => '<path d="M3 7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v3a2 2 0 0 0 0 4v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-3a2 2 0 0 0 0-4z"/><path d="M14 5v2M14 11v2M14 17v2"/>',
        'fees'     => '<rect x="2" y="6" width="20" height="13" rx="2"/><path d="M2 10h20M6 15h4"/>',
        'profile'  => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'signin'   => '<path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3"/>',
        'signout'  => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'edit'     => '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M13.5 6.5l4 4"/>',
        'fold'     => '<path d="M15 6l-6 6 6 6"/>',
        'menu'     => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'close'    => '<path d="M6 6l12 12M18 6L6 18"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($icons[$k] ?? '') . '</svg>';
}

/**
 * The student menu (2.10.0): every page this person may open, in groups by
 * what it is for, with what waits there, and the phone tab bar. Worked out
 * once a request. The dashboard's Quick access and Still to do read this same
 * list, so a page is never offered there that the menu leaves out.
 *
 * Each item is [key, label, href, waiting]: waiting is a count, or true for a
 * dot. A group whose value is 'exams' is the full mock tests, one link an exam.
 *
 * @return array{groups: array<string, array|string>, tabs: list<array>, exams: list<array>, inbox: ?int}
 */
function student_menu(): array
{
    static $menu = null;
    if ($menu !== null) {
        return $menu;
    }
    $me = $_SESSION['student'] ?? [];
    $id = Student::id();

    // Each exam's full mock tests, as their own group: a badge in the
    // exam's colour, how many papers it lists, and a dot while one is live.
    // A student's own exams come first; the others fold under "Other exams" (2.10.6),
    // so a JEE student is not shown NEET and BITSAT papers as their own.
    $own = Exams::mine($id === null ? null : (int)$id);
    $offeredExams = Exams::offered();
    $order = $own ? array_merge($own, array_values(array_diff($offeredExams, $own))) : $offeredExams;
    $exams = [];
    foreach ($order as $exam) {
        $papers = Exams::mockPapers($exam);
        $exams[] = [
            'other' => $own && !in_array($exam, $own, true),
            'key'   => 'exam:' . $exam,
            'label' => Exams::label($exam),
            'badge' => Exams::badge($exam),
            'x'     => Exams::key($exam),
            'href'  => url('student/select.php?mode=mock&exam=' . urlencode($exam)),
            'count' => count($papers),
            'live'  => (bool)array_filter($papers, [Exams::class, 'isLive']),
        ];
    }
    // The Mocks tab opens the student's own exam (Exams::forStudent()), never simply the first.
    $myExam = Exams::forStudent($id === null ? null : (int)$id);
    $mockHref = $myExam !== '' ? url('student/select.php?mode=mock&exam=' . urlencode($myExam)) : url('student/select.php?mode=mock');

    if ($id === null) {
        $groups = ['Learn' => [['practice', 'Practice', url('student/select.php?mode=practice')]], 'Full mock tests' => 'exams'];
        $tabs = [
            ['practice', 'Practice', url('student/select.php?mode=practice')],
            ['mock', 'Mocks', $mockHref],
        ];
        if (Student::loginMode() === Student::LOGIN_OPTIONAL) {
            $groups['Account'] = [['signin', 'Sign in', url('student/login.php')]];
            $tabs[] = ['signin', 'Sign in', url('student/login.php')];
        }
        return $menu = ['groups' => $groups, 'tabs' => $tabs, 'exams' => $exams, 'inbox' => null];
    }

    $sid = (int)$id;
    $inBatch = (bool)Batch::idsOf($sid);
    // What is new for an account (lib/Inbox.php, migration 072): worked out at most once a minute.
    $inbox = Inbox::ready() ? Inbox::badge('student', $sid, static fn() => Inbox::student($sid)) : null;

    $start = [['home', 'Home', url('student/home.php')]];
    if ($inbox !== null) {
        $start[] = ['inbox', 'Inbox', url('student/inbox.php'), $inbox];
    }

    // A feature switched off in the Control Panel leaves the menu (lib/Features.php).
    // Classes, homework, class tests and DPPs from a teacher are a batch's (migrations 048, 049, 052, 097).
    $classes = [];
    $classesOn = Features::on('timetable') && Timetable::ready() && $inBatch;
    if ($classesOn) {
        // Classes (2.9.0) holds every class by date; the week's timetable is one of its tabs.
        $classes[] = ['classes', 'Classes', url('student/classes.php')];
    }
    if (Features::on('homework') && Homework::ready() && $inBatch) {
        $classes[] = ['homework', 'Homework', url('student/homework.php'), Homework::dueCount($sid)];
    }
    if (Features::on('class_tests') && TeacherTest::ready() && $inBatch) {
        $classes[] = ['class-tests', 'Class tests', url('student/tests.php'), TeacherTest::openCount($sid)];
    }
    // DPPs a teacher set online (migration 097), and the student's own made by the AI (2.8.0):
    // the DPP page sits here, with the count to do, and leaves Study material.
    $teacherDpp = Features::on('dpp') && TeacherTest::ready() && TeacherTest::kindReady() && $inBatch;
    $onlineDpp = $teacherDpp || OwnDpp::offered($sid);
    if ($onlineDpp) {
        $classes[] = ['dpp', 'DPP', url('student/dpp.php'), $teacherDpp ? TeacherTest::openCount($sid, 'dpp') : 0];
    }
    // Recorded lectures (migration 057): only while switched on and one is open to them.
    if (Features::on('videos') && Lectures::ready() && Lectures::forStudent($sid)) {
        $classes[] = ['lectures', 'Lectures', url('student/lectures.php')];
    }
    // Holidays, exams and events (migration 073).
    if (Calendar::on()) {
        $classes[] = ['calendar', 'Calendar', url('student/calendar.php')];
    }
    // Marks of tests sat on paper (migration 058) and report cards (migration 060): only once one is published.
    if (Features::on('offline_tests') && OfflineTest::hasAny($sid)) {
        $classes[] = ['offline-marks', 'Test marks', url('student/marks.php')];
    }
    if (Features::on('report_cards') && ReportCard::ready() && ReportCard::forStudent($sid)) {
        $classes[] = ['report-cards', 'Report cards', url('student/report_cards.php')];
    }

    $practice = [['practice', 'Practice', url('student/select.php?mode=practice')]];
    if (DailySet::available()) {
        $today = DailySet::today($sid);
        $practice[] = ['daily', 'Daily revision', url('student/daily.php'), !$today || $today['status'] === 'in_progress'];
    }
    if (Features::on('group_tests')) {
        $practice[] = ['groups', 'Group tests', url('student/groups.php'), GroupTest::dueFor($sid)];
    }
    $practice[] = ['results', 'Results', url('student/results.php')];
    if (Features::on('notebook')) {
        $practice[] = ['notebook', 'Notebook', url('student/notebook.php')];
    }
    if (Features::on('progress')) {
        $practice[] = ['progress', 'Progress', url('student/progress.php')];
    }
    // Badges (migration 082): kept on an account.
    if (Badges::on()) {
        $practice[] = ['badges', 'Badges', url('student/badges.php')];
    }

    // Study material (migration 090): a page per kind, each only while it holds a file
    // for them; shown to those without access too, as the page says how to get it.
    $study = [];
    foreach (Notes::pageCounts() as $pk => $pn) {
        if ($pn > 0 && !($pk === 'dpp' && $onlineDpp)) {
            $study[] = [$pk, Notes::PAGES[$pk][0], Notes::pageUrl($pk)];
        }
    }

    $help = [];
    // The AI teacher's own page (migration 088): only to an account it is open to.
    if (AiTutor::canUse($sid)) {
        $help[] = ['ai-teacher', 'AI teacher', url('student/ai_teacher.php')];
    }
    if (Features::on('doubts')) {
        $help[] = ['doubts', 'Doubts', url('student/doubts.php')];
    }
    // Conversations with teachers and the office (migration 071).
    if (Chat::on()) {
        $help[] = ['messages', 'Messages', url('student/chat.php'), Chat::unreadCount(Chat::studentViewer($sid))];
    }
    // Tickets to the office and surveys open for their batches (migration 086).
    if (Ticket::on()) {
        $help[] = ['tickets', 'Tickets', url('student/tickets.php')];
    }
    if (Survey::on() && ($svOpen = Survey::forStudent($sid))) {
        $help[] = ['surveys', 'Surveys', url('student/surveys.php'), count(array_filter($svOpen, static fn($s) => !(int)$s['answered']))];
    }

    $account = [];
    // Institute fees (migration 055): only to a student with a fee account.
    if (Features::on('fees') && Fees::hasAny($sid)) {
        $account[] = ['fees', 'Fees', url('student/fees.php')];
    }
    if (($me['type'] ?? '') === Student::TYPE_USER && Plans::all(true)) {
        $account[] = ['plans', 'Plans', url('student/plans.php')];
    }
    $account[] = ['profile', 'Profile', url('student/profile.php')];

    // The first group has no heading: it is where every visit starts.
    $groups = array_filter([
        ''                => $start,
        'Classes & study' => $classes,
        'Practice & tests' => $practice,
        'Full mock tests' => 'exams',
        'Study material'  => $study,
        'Help'            => $help,
        'Account'         => $account,
    ], static fn($g) => $g !== []);

    // The phone tab bar: the five places a student goes most. A student with
    // classes gets Classes in it; the rest are in the drawer.
    $tabs = [
        ['home', 'Home', url('student/home.php')],
        ['practice', 'Practice', url('student/select.php?mode=practice')],
        ['mock', 'Mocks', $mockHref],
        ['results', 'Results', url('student/results.php')],
    ];
    if ($classesOn) {
        array_splice($tabs, 1, 0, [['classes', 'Classes', url('student/classes.php')]]);
    } elseif (Features::on('notebook')) {
        array_splice($tabs, 3, 0, [['notebook', 'Notebook', url('student/notebook.php')]]);
    }
    return $menu = ['groups' => $groups, 'tabs' => $tabs, 'exams' => $exams, 'inbox' => $inbox];
}

/**
 * @param string $active   a key of the menu (home | classes | practice | daily | groups | mock | notebook | notes
 *                         | dpp | worksheets | syllabus | reference | progress | doubts | results | plans | profile …)
 *                         or ''
 * @param array  $opts     'head' => extra markup for <head>,
 *                         'tabbar' => false to leave the phone tab bar off
 */
function student_shell_start(string $title, string $active = '', array $opts = []): void
{
    $me       = $_SESSION['student'] ?? [];
    $signedIn = Student::id() !== null;
    $svg      = 'student_icon';
    $menu     = student_menu();
    $groups   = $menu['groups'];
    $tabs     = $menu['tabs'];
    $exams    = $menu['exams'];
    $inboxCount = $menu['inbox'];

    $examLink = static function (array $x) use ($active): string {
        return '<a class="s-xlink x-' . e($x['x']) . '" href="' . e($x['href']) . '"' . ($x['key'] === $active ? ' aria-current="page"' : '')
            . ' title="' . e($x['label'] . ' full mock tests') . '">'
            . '<span class="s-xb x-' . e($x['x']) . '" aria-hidden="true">' . e($x['badge']) . '</span>'
            . '<span class="s-tx">' . e($x['label']) . '</span>'
            . ($x['live'] ? '<span class="s-live" title="A paper is live now"></span>' : '')
            . '<span class="s-num" aria-label="' . (int)$x['count'] . ' papers">' . (int)$x['count'] . '</span></a>';
    };

    // An exam page counts as "Mocks" in the phone tab bar.
    // A fourth item, when true, puts a dot beside the link: something waits there.
    $link = static function (array $it) use ($active, $svg): string {
        [$key, $label, $href] = $it;
        $here = $key === $active || ($key === 'mock' && str_starts_with($active, 'exam:'));
        return '<a href="' . e($href) . '"' . ($here ? ' aria-current="page"' : '') . ' title="' . e($label) . '">'
            . $svg($key) . '<span class="s-tx">' . e($label) . '</span>'
            . (!empty($it[3]) ? '<span class="s-live s-due" title="Waiting for you today"></span>' : '') . '</a>';
    };

    // A user's plan, at the foot of the menu: what it is and how long is left.
    $planCard = null;
    if ($signedIn && ($me['type'] ?? '') === Student::TYPE_USER && ($myPlan = Plans::active((int)Student::id()))) {
        $ends = strtotime((string)$myPlan['ends_at']);
        $starts = strtotime((string)($myPlan['starts_at'] ?? '')) ?: $ends - 28 * 86400;
        $daysLeft = max(0, (int)ceil(($ends - time()) / 86400));
        $planCard = [
            'name' => (string)$myPlan['plan_name'],
            'left' => $daysLeft,
            'pct'  => (int)round(100 * max(0, $ends - time()) / max(1, $ends - $starts)),
        ];
    }

    $tabbar = ($opts['tabbar'] ?? true) !== false;
    $GLOBALS['__student_shell'] = ['tabbar' => $tabbar, 'items' => $tabs, 'link' => $link];
    $brandHref = $signedIn ? url('student/home.php') : url('student/select.php');
    $brand = '<a class="s-brand" href="' . e($brandHref) . '">'
        . (brand_logo_url()
            ? '<img src="' . e(brand_logo_url()) . '" alt="">'
            : '<span class="s-brand-mark" aria-hidden="true">' . e(brand_short()) . '</span>')
        . '<span class="s-tx">' . e(brand_name()) . '<small>Test portal</small></span></a>';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-ui.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/site.css')) ?>">
    <?= theme_head() ?>
    <script>try{if(localStorage.getItem('pn-s-side')==='mini')document.documentElement.classList.add('s-mini');}catch(e){}</script>
    <script defer src="<?= e(asset_url('assets/js/inputs.js')) ?>"></script>
    <script defer src="<?= e(asset_url('assets/js/student-shell.js')) ?>"></script>
    <?= $opts['head'] ?? '' ?>
    <?php if ($signedIn && Ai::forStudent(Student::id())): ?>
        <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
        <meta name="ai-endpoint" content="<?= e(url('student/ai.php')) ?>">
        <script defer src="<?= e(asset_url('assets/js/student-ai.js')) ?>"></script>
    <?php endif; ?>
</head>
<body class="s-page s-themed<?= $tabbar ? '' : ' no-tabbar' ?>">
<aside class="s-sidebar" id="s-sidebar" aria-label="Student menu">
    <div class="s-side-head">
        <?= $brand ?>
        <button type="button" class="s-icon-btn s-side-fold" data-side-fold aria-label="Fold the menu" title="Fold the menu"><?= $svg('fold') ?></button>
        <button type="button" class="s-icon-btn s-side-close" data-drawer-close aria-label="Close the menu"><?= $svg('close') ?></button>
    </div>
    <nav class="s-side-nav">
        <?php foreach ($groups as $label => $items):
            if ($items === 'exams' && !$exams) continue; ?>
            <div class="s-side-group">
                <?php if ($label !== ''): ?><div class="s-side-label"><?= e($label) ?></div><?php endif; ?>
                <?php if ($items === 'exams'): ?>
                    <?php $others = array_filter($exams, static fn(array $x): bool => $x['other']);
                    foreach ($exams as $x) if (!$x['other']) echo $examLink($x);
                    if ($others):
                        $otherOpen = in_array($active, array_column($others, 'key'), true); ?>
                        <details class="s-side-more"<?= $otherOpen ? ' open' : '' ?>>
                            <summary title="Other exams"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg><span class="s-tx">Other exams</span><span class="s-num"><?= count($others) ?></span></summary>
                            <?php foreach ($others as $x) echo $examLink($x); ?>
                        </details>
                    <?php endif; ?>
                <?php else: ?>
                    <?php foreach ($items as $it) echo $link($it); ?>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </nav>
    <div class="s-side-foot">
        <?php if ($planCard): ?>
            <a class="s-plan" href="<?= e(url('student/plans.php')) ?>" title="<?= e($planCard['name'] . ': ' . $planCard['left'] . ' days left') ?>">
                <span class="s-tx s-plan-tx"><b><?= e($planCard['name']) ?></b><span><?= $planCard['left'] ?> day<?= $planCard['left'] === 1 ? '' : 's' ?> left</span>
                    <span class="s-plan-bar" aria-hidden="true"><i style="width: <?= $planCard['pct'] ?>%"></i></span></span>
                <span class="s-plan-go"><?= $planCard['left'] <= 3 ? 'Renew now' : 'Renew' ?></span>
            </a>
        <?php endif; ?>
        <?php if (!empty($me['name'])): ?>
            <?php if ($signedIn): ?>
                <a class="s-side-user" href="<?= e(url('student/profile.php')) ?>" title="Profile">
                    <img src="<?= e(avatar_url()) ?>" alt="">
                    <span class="s-tx"><b><?= e($me['name']) ?></b><span><?= Student::showsRoll($me) ? 'Roll ' . e($me['roll_no']) : ($planCard ? 'Plan: ' . e($planCard['name']) : 'Free account') ?></span></span>
                </a>
            <?php else: ?>
                <div class="s-side-user">
                    <img src="<?= e(avatar_url()) ?>" alt="">
                    <span class="s-tx"><b><?= e($me['name']) ?></b><span>Guest</span></span>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <div class="s-side-actions">
            <?= theme_switch() ?>
            <?php if ($signedIn): ?>
                <form method="post" action="<?= e(url('student/logout.php')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="s-btn quiet sm" title="Sign out"><?= $svg('signout') ?><span class="s-tx">Sign out</span></button>
                </form>
            <?php elseif (!empty($me['name'])): ?>
                <a class="s-btn quiet sm" href="<?= e(url('student/info.php')) ?>" title="Change details"><?= $svg('edit') ?><span class="s-tx">Change details</span></a>
            <?php endif; ?>
        </div>
    </div>
</aside>
<div class="s-scrim" data-drawer-close></div>
<header class="s-topbar">
    <div class="s-topbar-in">
        <?= $brand ?>
        <div class="s-top-right">
            <?php if ($inboxCount !== null): ?>
                <a class="s-icon-btn s-bell" href="<?= e(url('student/inbox.php')) ?>" aria-label="Inbox<?= $inboxCount ? ', ' . (int)$inboxCount . ' new' : '' ?>"><?= $svg('inbox') ?><?php if ($inboxCount): ?><span class="s-bell-n" aria-hidden="true"><?= $inboxCount > 9 ? '9+' : (int)$inboxCount ?></span><?php endif; ?></a>
            <?php endif; ?>
            <?= theme_button() ?>
            <button type="button" class="s-icon-btn" data-drawer-open aria-controls="s-sidebar" aria-expanded="false" aria-label="Open the menu"><?= $svg('menu') ?></button>
        </div>
    </div>
</header>
    <?php
    foreach (flash_take() as $f) {
        echo '<div class="s-main" style="padding-bottom:0"><div class="notice-flash">' . e($f['text']) . '</div></div>';
    }
}

function student_shell_end(): void
{
    $s = $GLOBALS['__student_shell'] ?? ['tabbar' => false];
    echo site_footer();
    if ($s['tabbar']): ?>
<nav class="s-tabbar" aria-label="Student menu">
    <?php foreach ($s['items'] as $it) echo ($s['link'])($it); ?>
</nav>
    <?php endif; ?>
</body>
</html>
    <?php
}
