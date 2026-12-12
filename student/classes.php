<?php
/**
 * The student's Classes (2.9.0, owner's request): every class of their
 * batches with its date and details, in tabs. Today (the class on now or
 * next first), Coming (four weeks), Past (a month at a time), Cancelled
 * (a month either side); the week's timetable with attendance and syllabus
 * stays on student/timetable.php, a tab of the same bar. Classes come from
 * Timetable::forStudent() and are drawn by includes/class_card.php.
 * A class carries its teacher's notes when there are any (lib/ClassNotes.php,
 * migration 099); the Past tab can show only those ("With notes").
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/class_card.php';

Student::requireStudent();
Features::guard('timetable');
$sid = (int)Student::id();
if ($sid === 0) {
    flash('Classes are for students of a batch. Sign in to see yours.', 'error');
    redirect('student/select.php');
}

$tab = in_array($_GET['tab'] ?? '', ['coming', 'past', 'cancelled'], true) ? (string)$_GET['tab'] : 'today';
$now = time();
$today = date('Y-m-d', $now);
$batches = Batch::ofStudent($sid);
$manyBatches = count($batches) > 1;

// The month on the Past tab: this month or one before it.
$month = (string)($_GET['month'] ?? '');
if (!preg_match('/^\d{4}-\d{2}$/', $month) || $month > date('Y-m', $now)) {
    $month = date('Y-m', $now);
}

[$from, $to] = match ($tab) {
    'coming' => [date('Y-m-d', strtotime('+1 day', $now)), date('Y-m-d', strtotime('+28 days', $now))],
    'past' => [$month . '-01', min(date('Y-m-t', (int)strtotime($month . '-01')), $today)],
    'cancelled' => [date('Y-m-d', strtotime('-30 days', $now)), date('Y-m-d', strtotime('+30 days', $now))],
    default => [$today, $today],
};
$all = Timetable::ready() ? Timetable::forStudent($sid, $from, $to) : [];
if ($tab === 'past') {
    // Today's classes count as past once they have ended.
    $all = array_values(array_filter($all, static fn($c) => strtotime($c['date'] . ' ' . $c['ends_at']) <= $now));
    $all = array_reverse($all);
} elseif ($tab === 'cancelled') {
    $all = array_values(array_filter($all, static fn($c) => $c['status'] === 'cancelled'));
}

// Subjects among them, to filter by.
$subjects = [];
foreach ($all as $c) {
    if ($c['subject_id'] !== null) {
        $subjects[(int)$c['subject_id']] = (string)$c['subject_name'];
    }
}
asort($subjects);
$subject = (int)($_GET['subject'] ?? 0);
if (!isset($subjects[$subject])) {
    $subject = 0;
}
$classes = $subject ? array_values(array_filter($all, static fn($c) => (int)$c['subject_id'] === $subject)) : $all;
// The teachers' notes on these classes (migration 099).
$notesOn = ClassNotes::on();
$notes = $notesOn ? ClassNotes::forClasses($all) : [];
$withNotes = $tab === 'past' && $notesOn && !empty($_GET['notes']);
if ($withNotes) {
    $classes = array_values(array_filter($classes, static fn($c) => $c['session_id'] !== null && isset($notes[$c['session_id']])));
}

$marks = Features::on('attendance') && Attendance::ready() ? Attendance::studentMarks($sid, $from, $to) : [];
$todayAll = $tab === 'today' ? $all : (Timetable::ready() ? Timetable::forStudent($sid, $today, $today) : []);
$todayLeft = count(array_filter($todayAll, static fn($c) => in_array(Timetable::stage($c, $now), ['now', 'soon', 'later'], true)));
$focus = $tab === 'today' ? Timetable::nowOrNext($classes, $now) : null;
$next = $tab === 'today' && !$focus ? class_next_after_today($sid) : null;

$byDay = [];
foreach ($classes as $c) {
    $byDay[$c['date']][] = $c;
}
if ($tab === 'cancelled') {
    $coming = array_filter($byDay, static fn($d) => $d >= $today, ARRAY_FILTER_USE_KEY);
    $earlier = array_reverse(array_filter($byDay, static fn($d) => $d < $today, ARRAY_FILTER_USE_KEY), true);
}

$link = static function (array $q) use ($tab, $subject, $month, $withNotes): string {
    $q += ['tab' => $tab === 'today' ? null : $tab, 'subject' => $subject ?: null, 'month' => $tab === 'past' && $month !== date('Y-m') ? $month : null,
        'notes' => $withNotes ? 1 : null];
    $q = array_filter($q, static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return url('student/classes.php' . ($q ? '?' . http_build_query($q) : ''));
};
$cardOpts = ['marks' => $marks, 'batch' => $manyBatches, 'notes' => $notes];

$drawDays = static function (array $days) use ($today, $cardOpts): void {
    foreach ($days as $date => $list): ?>
        <?php $word = class_day_word($date); $full = date('l, j F', (int)strtotime($date)); ?>
        <section class="cl-daygroup<?= $date === $today ? ' is-today' : '' ?>" aria-label="<?= e($full) ?>">
            <h2 class="cl-dayhead"><?php if (in_array($word, ['Today', 'Tomorrow', 'Yesterday'], true)): ?><span><?= e($word) ?></span><small><?= e($full) ?></small><?php else: ?><span><?= e($full) ?></span><?php endif; ?></h2>
            <div class="cl-list">
                <?php foreach ($list as $c) { echo class_card($c, $cardOpts); } ?>
            </div>
        </section>
    <?php endforeach;
};

student_shell_start('Classes', 'classes', ['head' => '<link rel="stylesheet" href="' . e(asset_url('assets/css/student-classes.css')) . '">']);
?>
<main class="s-main cl-page">
    <div class="s-head">
        <h1>Classes</h1>
        <p>Every class of your <?= $manyBatches ? 'batches' : 'batch' ?>, with the time, teacher and room. A live class's link opens <?= Timetable::LIVE_BEFORE_MIN ?> minutes before it starts.</p>
    </div>

    <?= classes_tabs($tab, $todayLeft) ?>

    <?php if ($tab === 'past'):
        $prev = date('Y-m', strtotime($month . '-01 -1 month'));
        $nextMonth = date('Y-m', strtotime($month . '-01 +1 month')); ?>
        <div class="cl-month">
            <a class="s-btn quiet sm" href="<?= e($link(['month' => $prev, 'subject' => null])) ?>" aria-label="Earlier month">&larr;</a>
            <b><?= e(date('F Y', (int)strtotime($month . '-01'))) ?></b>
            <?php if ($month < date('Y-m', $now)): ?>
                <a class="s-btn quiet sm" href="<?= e($link(['month' => $nextMonth, 'subject' => null])) ?>" aria-label="Later month">&rarr;</a>
            <?php else: ?>
                <span class="s-btn quiet sm" aria-hidden="true" style="visibility: hidden;">&rarr;</span>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (count($subjects) > 1): ?>
        <nav class="cl-filter" aria-label="Subject">
            <a href="<?= e($link(['subject' => null])) ?>"<?= $subject === 0 ? ' aria-current="true"' : '' ?>>All subjects</a>
            <?php foreach ($subjects as $id => $name): ?>
                <a href="<?= e($link(['subject' => $id])) ?>"<?= $subject === $id ? ' aria-current="true"' : '' ?>><?= e($name) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <?php if ($tab === 'past' && $notesOn && ($withNotes || $notes)):
        $noted = count(array_filter($all, static fn($c) => $c['session_id'] !== null && isset($notes[$c['session_id']]))); ?>
        <nav class="cl-filter" aria-label="Notes">
            <a href="<?= e($link(['notes' => null])) ?>"<?= !$withNotes ? ' aria-current="true"' : '' ?>>Every class</a>
            <a href="<?= e($link(['notes' => 1])) ?>"<?= $withNotes ? ' aria-current="true"' : '' ?>>With notes (<?= $noted ?>)</a>
        </nav>
    <?php endif; ?>

    <?php if ($tab === 'today'): ?>
        <?php if ($focus):
            $stage = Timetable::stage($focus, $now);
            $mins = (int)ceil((strtotime($focus['date'] . ' ' . $focus['starts_at']) - $now) / 60); ?>
            <section class="cl-focus is-<?= e($stage) ?>" aria-label="<?= $stage === 'now' ? 'On now' : 'Next class' ?>">
                <div class="cl-focus-k"><?= $stage === 'now' ? 'On now' : ($mins <= 60 ? 'Next class in ' . $mins . ' min' : 'Next class at ' . e(Timetable::time($focus['starts_at']))) ?></div>
                <div class="cl-focus-t"><?= e((string)($focus['subject_name'] ?? 'Class')) ?></div>
                <div class="cl-focus-m"><?= e(implode(' · ', array_filter([class_times($focus), class_teacher($focus), !empty($focus['room']) ? 'Room ' . $focus['room'] : '', $manyBatches ? (string)$focus['batch_name'] : '']))) ?></div>
                <?php if (Timetable::liveOpen($focus, $now)): ?>
                    <a class="s-btn" href="<?= e((string)$focus['live_link']) ?>" target="_blank" rel="noopener noreferrer">Join live class</a>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if (!$classes): ?>
            <section class="s-card cl-empty">
                <b><?= $subject ? 'No class of this subject today.' : 'No class today.' ?></b>
                <?php if ($next): ?>
                    <p>Next class: <?= e(class_day_word($next['date'])) ?>, <?= e(Timetable::time($next['starts_at'])) ?>, <?= e((string)($next['subject_name'] ?? 'Class')) ?>.</p>
                    <a class="s-btn quiet sm" href="<?= e(url('student/classes.php?tab=coming')) ?>">See coming classes</a>
                <?php else: ?>
                    <p class="s-muted">Nothing is set for the next two weeks yet.</p>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <div class="cl-list">
                <?php foreach ($classes as $c) { echo class_card($c, $cardOpts); } ?>
            </div>
        <?php endif; ?>

    <?php elseif ($tab === 'cancelled'): ?>
        <?php if (!$classes): ?>
            <section class="s-card cl-empty"><b>No class cancelled</b><p class="s-muted">Nothing was called off in the last month, and nothing coming is.</p></section>
        <?php endif; ?>
        <?php if (!empty($coming)): ?><h2 class="cl-section">Coming</h2><?php $drawDays($coming); endif; ?>
        <?php if (!empty($earlier)): ?><h2 class="cl-section">Earlier</h2><?php $drawDays($earlier); endif; ?>

    <?php else: ?>
        <?php if (!$classes): ?>
            <section class="s-card cl-empty">
                <b><?= $tab === 'coming' ? 'No class set for the next four weeks' : ($withNotes ? 'No class with notes this month' : 'No class this month') ?></b>
                <p class="s-muted"><?= $tab === 'coming' ? 'When the institute sets the timetable, the classes show here.' : ($withNotes ? 'Your teachers\' notes show on a class once they add them. Try an earlier month.' : 'Try an earlier month.') ?></p>
            </section>
        <?php endif; ?>
        <?php $drawDays($byDay); ?>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
