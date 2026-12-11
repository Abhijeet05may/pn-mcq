<?php
/**
 * The student's timetable (lib/Timetable.php, Phase 2.3): the classes of
 * their batches week by week, a live class's link from a few minutes
 * before it starts, what was taught, a cancelled class with the teacher's
 * word, and how far each batch has got with its syllabus. Since 2.9.0 the
 * week is a tab of the Classes page (student/classes.php).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/class_card.php';

Student::requireStudent();
Features::guard('timetable');
$sid = (int)Student::id();
if ($sid === 0) {
    flash('The timetable is for students of a batch. Sign in to see yours.', 'error');
    redirect('student/select.php');
}

$monday = Timetable::monday((string)($_GET['week'] ?? ''));
$sunday = date('Y-m-d', strtotime($monday . ' +6 days'));
$classes = Timetable::forStudent($sid, $monday, $sunday);
$byDay = [];
foreach ($classes as $c) {
    $byDay[$c['date']][] = $c;
}
$today = date('Y-m-d');
$batches = Batch::ofStudent($sid);
$progress = [];
foreach ($batches as $b) {
    if ($s = Timetable::summary((int)$b['id'])) {
        $progress[] = ['name' => (string)$b['name'], 'subjects' => $s];
    }
}
$week = static fn(string $d): string => url('student/timetable.php?week=' . $d);
// Their own attendance, when it is taken (migration 050).
$attOn = Features::on('attendance') && Attendance::ready();
$marks = $attOn ? Attendance::studentMarks($sid, $monday, $sunday) : [];
$attendance = $attOn ? array_filter(Attendance::studentSummary($sid), static fn($a) => $a['marked'] > 0) : [];

ob_start(); ?>
<style>
    .tt-nav { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; justify-content: space-between; }
    .tt-nav div { display: flex; gap: 6px; }
    .tt-day { display: flex; flex-direction: column; gap: 8px; }
    .tt-day.is-today { border-color: var(--s-primary); }
    .tt-day h2 { font-size: 15px; margin: 0; display: flex; gap: 8px; align-items: center; }
    .tt-class { display: grid; grid-template-columns: 92px 1fr; gap: 10px; padding: 10px 0; border-top: 1px solid var(--s-line); }
    .tt-class:first-of-type { border-top: 0; }
    .tt-time { font-weight: 600; font-size: 14px; }
    .tt-time small { display: block; font-weight: 400; color: var(--s-ink-dim); }
    .tt-body { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
    .tt-body .s-btn { align-self: flex-start; margin-top: 4px; }
    .tt-class.is-cancelled .tt-time, .tt-class.is-cancelled b { text-decoration: line-through; color: var(--s-ink-dim); }
    .tt-bar { height: 8px; border-radius: 99px; background: var(--s-sunken); overflow: hidden; margin: 4px 0 10px; }
    .tt-bar span { display: block; height: 100%; background: var(--s-ok); }
</style>
<?php
student_shell_start('Classes: this week', 'classes', ['head' => ob_get_clean() . '<link rel="stylesheet" href="' . e(asset_url('assets/css/student-classes.css')) . '">']);
?>
<main class="s-main cl-page cl-week">
    <div class="s-head">
        <h1>Classes</h1>
        <p>The week's classes, your attendance and how much of the syllabus is covered. A live class's link opens <?= Timetable::LIVE_BEFORE_MIN ?> minutes before it starts.</p>
    </div>

    <?= classes_tabs('week') ?>

    <div class="tt-nav">
        <b>Week of <?= e(date('j M Y', (int)strtotime($monday))) ?></b>
        <div>
            <a class="s-btn quiet" href="<?= e($week(date('Y-m-d', strtotime($monday . ' -7 days')))) ?>" aria-label="Earlier week">←</a>
            <a class="s-btn quiet" href="<?= e(url('student/timetable.php')) ?>">This week</a>
            <a class="s-btn quiet" href="<?= e($week(date('Y-m-d', strtotime($monday . ' +7 days')))) ?>" aria-label="Later week">→</a>
        </div>
    </div>

    <?php if (!$classes): ?>
        <section class="s-card"><p class="s-muted">No classes this week.</p></section>
    <?php endif; ?>

    <?php foreach ($byDay as $date => $list): ?>
        <section class="s-card tt-day<?= $date === $today ? ' is-today' : '' ?>" aria-label="<?= e(date('l j F', (int)strtotime($date))) ?>">
            <h2><?= e(date('l, j M', (int)strtotime($date))) ?><?php if ($date === $today): ?> <span class="s-pill live">Today</span><?php endif; ?></h2>
            <?php foreach ($list as $c): ?>
                <div class="tt-class<?= $c['status'] === 'cancelled' ? ' is-cancelled' : '' ?>">
                    <div class="tt-time"><?= e(Timetable::time($c['starts_at'])) ?><small>to <?= e(Timetable::time($c['ends_at'])) ?></small></div>
                    <div class="tt-body">
                        <b><?= e((string)($c['subject_name'] ?? 'Class')) ?><?= $c['extra'] ? ' · extra class' : '' ?></b>
                        <span class="s-small"><?= e(implode(' · ', array_filter([count($batches) > 1 ? (string)$c['batch_name'] : '', ($c['cover_name'] ? $c['cover_name'] . ' (substitute)' : (string)($c['teacher_name'] ?? '')), (string)($c['room'] ?? '')]))) ?></span>
                        <?php if (!empty($c['holiday'])): ?>
                            <span class="s-pill" style="align-self: flex-start;">Holiday</span>
                        <?php elseif ($c['status'] === 'cancelled'): ?>
                            <span class="s-pill bad" style="align-self: flex-start;">Cancelled</span>
                        <?php elseif ($c['status'] === 'done'): ?>
                            <span class="s-small">Taught: <?= e(implode(' · ', array_filter([(string)($c['chapter_name'] ?? ''), (string)($c['topic'] ?? '')])) ?: 'yes') ?></span>
                        <?php endif; ?>
                        <?php if ($c['session_id'] && isset($marks[$c['session_id']])): $m = $marks[$c['session_id']]; ?>
                            <span class="s-pill <?= $m === 'absent' ? 'bad' : ($m === 'excused' ? '' : 'ok') ?>" style="align-self: flex-start;">You: <?= e(Attendance::STATUS[$m]) ?></span>
                        <?php endif; ?>
                        <?php if ($c['note']): ?><span class="s-small" style="white-space: pre-wrap;"><?= e((string)$c['note']) ?></span><?php endif; ?>
                        <?php if (Timetable::liveOpen($c)): ?>
                            <a class="s-btn" href="<?= e((string)$c['live_link']) ?>" target="_blank" rel="noopener noreferrer">Join live class</a>
                        <?php elseif ($c['live_link'] && $c['status'] === 'scheduled' && strtotime($c['date'] . ' ' . $c['ends_at']) > time()): ?>
                            <span class="s-small">Live class: the link opens <?= Timetable::LIVE_BEFORE_MIN ?> minutes before.</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>

    <?php if ($attendance): ?>
        <section class="s-card">
            <h2>My attendance</h2>
            <?php foreach ($attendance as $a): ?>
                <div style="display: flex; justify-content: space-between; font-size: 14px;"><span><?= e(count($attendance) > 1 ? $a['batch_name'] : 'Classes attended') ?></span><span class="s-small"><?= $a['attended'] ?> of <?= $a['marked'] ?> · <?= (int)$a['pct'] ?>%</span></div>
                <div class="tt-bar" role="img" aria-label="<?= e((int)$a['pct'] . '% attended') ?>"><span style="width: <?= (int)$a['pct'] ?>%;"></span></div>
            <?php endforeach; ?>
            <p class="s-small" style="margin: 0;">Present and late count as attended; excused classes are left out.</p>
        </section>
    <?php endif; ?>

    <?php if ($progress): ?>
        <section class="s-card">
            <h2>Syllabus covered</h2>
            <?php foreach ($progress as $p): ?>
                <?php if (count($progress) > 1): ?><div class="s-label"><?= e($p['name']) ?></div><?php endif; ?>
                <?php foreach ($p['subjects'] as $s): $pct = $s['total'] ? (int)round(100 * $s['done'] / $s['total']) : 0; ?>
                    <div style="display: flex; justify-content: space-between; font-size: 14px;"><span><?= e($s['subject']) ?></span><span class="s-small"><?= $s['done'] ?> of <?= $s['total'] ?> chapters</span></div>
                    <div class="tt-bar" role="img" aria-label="<?= e($s['subject'] . ': ' . $pct . '% done') ?>"><span style="width: <?= $pct ?>%;"></span></div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
