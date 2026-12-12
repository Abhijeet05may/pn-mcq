<?php
/**
 * An institute teacher's dashboard (migrations 043, 044; 2.1.0): today's
 * classes first, with their punch, live link, attendance and marking; what
 * waits for them; a few figures; then their students who need a look, their
 * batches and the newest papers. Reads only and keeps nothing. Each part shows
 * only while its feature is on and its page is open to them (Control access),
 * and a teacher never sees a student's mobile or email (F8).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);

$me = Auth::user();
$tid = (int)$me['id'];
$now = time();
$today = date('Y-m-d', $now);
$safely = static function (callable $f, $fallback = null) {
    try {
        return $f();
    } catch (PDOException|RuntimeException $e) {
        error_log('Teacher dashboard: ' . $e->getMessage());
        return $fallback;
    }
};
$plural = static fn(int $n, string $one, ?string $many = null): string => number_format($n) . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
$may = static fn(string $feature, string $page): bool => ($feature === '' || Features::on($feature)) && StaffAccess::allowsPage($page);

$batches = Batch::ofTeacher($tid);
$students = array_sum(array_map(static fn($b) => (int)$b['student_count'], $batches));
$fmtDate = static fn(?string $d): string => $d ? date('j M Y', (int)strtotime($d)) : '';
$canStudents = StaffAccess::allows('teach.students');
$canDetail = StaffAccess::allows('teach.attempts');
$recent = $canStudents ? Teacher::recentAttempts($tid, 5) : [];
// Students at risk (lib/AtRisk.php): the first few here, every one on teacher/at_risk.php.
$attention = $canStudents ? $safely(static fn() => AtRisk::forTeacher($tid), []) : [];

// ---- classes (lib/Timetable.php): one read from a week back to a week on ------------------------

$ttOn = $may('timetable', 'teacher/classes.php') && Timetable::ready();
$monday = Timetable::monday($today);
$sunday = date('Y-m-d', strtotime($monday . ' +6 days'));
$range = $ttOn ? $safely(static fn() => Timetable::forTeacher($tid, date('Y-m-d', strtotime('-7 days', $now)), date('Y-m-d', strtotime('+7 days', $now))), []) : [];
$classes = array_values(array_filter($range, static fn($c) => $c['date'] === $today));
$navTeacherToday = $classes;
$next = $ttOn ? Timetable::nowOrNext($classes, $now) : null;
$later = null;
foreach ($range as $c) {
    if (!$next && $c['date'] > $today && $c['status'] === 'scheduled') {
        $later = $c;
        break;
    }
}
$weekPlanned = $weekTaught = 0;
$unmarked = [];
foreach ($range as $c) {
    if ($c['date'] >= $monday && $c['date'] <= $sunday && $c['status'] !== 'cancelled') {
        $weekPlanned++;
        $weekTaught += $c['status'] === 'done' ? 1 : 0;
    }
    if ($c['date'] <= $today && Timetable::stage($c, $now) === 'over') {
        $unmarked[] = $c;
    }
}

// ---- punches (lib/Attendance.php) -------------------------------------------------------------------

$punchOn = $may('attendance', 'teacher/punch.php') && Attendance::ready();
$last = $punchOn ? Attendance::lastToday($tid) : null;
$punchedIn = $last && $last['kind'] === 'in';
$classPunch = $punchOn && $ttOn && Attendance::classReady();
$punches = $classPunch ? Attendance::classState($tid, array_filter(array_column($classes, 'session_id'))) : [];
$attendanceOn = $ttOn && $may('attendance', 'teacher/attendance.php') && Attendance::ready();
// Notes on a class for its students (migration 099): from the class's start, on the class's own row.
$notesOn = $ttOn && StaffAccess::allowsPage('teacher/classes.php') && ClassNotes::mayWrite();
$hours = $punchOn ? $safely(static fn() => Attendance::hours($tid, date('Y-m', $now)), null) : null;

// ---- waiting for you: one chip per kind of work, each to the page that clears it ---------------------

$work = [];
// $kind is the chip's colour (the k- classes in admin-dashboard.css): tests violet, classes teal,
// messages pink, parents blue, homework orange.
$chip = static function (string $feature, string $page, callable $count, string $one, string $many, string $icon, string $kind, ?callable $link = null) use (&$work, $may, $safely): void {
    if (!$may($feature, $page)) {
        return;
    }
    $n = (int)$safely($count, 0);
    if ($n > 0) {
        $work[] = ['n' => $n, 'label' => $n === 1 ? $one : $many, 'link' => url($link ? $link() : $page), 'icon' => $icon, 'kind' => $kind];
    }
};
// The one row's own page when there is just one, else the list.
$oneOr = static fn(array $rows, string $one, string $list): string => count($rows) === 1 ? $one . (int)$rows[0]['id'] : $list;

$chip('doubts', 'teacher/doubts.php', static fn() => Teacher::doubtCounts($tid)['open'], 'doubt to answer', 'doubts to answer', 'help', 'pink');
$hwWaiting = $may('homework', 'teacher/homework.php') ? $safely(static fn() => Homework::waitingWork($tid), []) : [];
$chip('homework', 'teacher/homework.php', static fn() => array_sum(array_map(static fn($h) => (int)$h['n'], $hwWaiting)), 'homework to check', 'homework to check', 'file', 'orange',
    static fn() => $oneOr($hwWaiting, 'teacher/homework_view.php?id=', 'teacher/homework.php'));
$toCheck = $may('class_tests', 'teacher/tests.php') ? $safely(static fn() => TeacherTest::toCheck($tid), []) : [];
$chip('class_tests', 'teacher/tests.php', static fn() => array_sum(array_map(static fn($t) => (int)$t['n'], $toCheck)),
    'written answer to check', 'written answers to check', 'pen', 'violet', static fn() => $oneOr($toCheck, 'teacher/test_check.php?id=', 'teacher/tests.php'));
$toPublish = $may('class_tests', 'teacher/tests.php') ? $safely(static fn() => TeacherTest::waitingToPublish($tid), []) : [];
$chip('class_tests', 'teacher/tests.php', static fn() => count($toPublish), 'class test result to publish', 'class test results to publish', 'flag', 'violet',
    static fn() => $oneOr($toPublish, 'teacher/test.php?id=', 'teacher/tests.php'));
$chip('class_tests', 'teacher/tests.php', static fn() => KeyChallenge::waitingCount($tid), 'answer key challenged', 'answer keys challenged', 'alert', 'violet');
$offline = $may('offline_tests', 'teacher/offline_tests.php') ? $safely(static fn() => OfflineTest::waitingToPublish($tid), []) : [];
$chip('offline_tests', 'teacher/offline_tests.php', static fn() => count($offline), 'offline test to publish', 'offline tests to publish', 'flag', 'violet',
    static fn() => $oneOr($offline, 'teacher/offline_test.php?id=', 'teacher/offline_tests.php'));
if ($ttOn) {
    $chip('timetable', 'teacher/classes.php', static fn() => count($unmarked), 'class not marked', 'classes not marked', 'cal', 'teal',
        static fn() => 'teacher/classes.php?week=' . Timetable::monday((string)($unmarked[0]['date'] ?? $today)));
}
$chip('chat', 'teacher/chat.php', static fn() => Chat::unreadCount(Chat::staffViewer($me)), 'unread message', 'unread messages', 'chat', 'pink');
$chip('ptm', 'teacher/ptm.php', static function () use ($tid, $today): int {
    $n = 0;
    foreach (Ptm::forTeacher($tid) as $d) {
        $n += $d['held_on'] === $today ? count($d['bookings']) : 0;
    }
    return $n;
}, 'parent to meet today', 'parents to meet today', 'user', 'blue');
// The admin's answers of the last three days to their leave and class requests.
$since = date('Y-m-d H:i:s', strtotime('-3 days', $now));
$answered = static fn(array $rows): int => count(array_filter($rows, static fn($r) => in_array($r['status'], ['approved', 'rejected'], true) && (string)($r['decided_at'] ?? '') >= $since));
$chip('leave', 'teacher/leave.php', static fn() => $answered(Leave::of($tid, 10)), 'leave request answered', 'leave requests answered', 'leave', 'teal');
$chip('timetable', 'teacher/classes.php', static fn() => $answered(ClassChange::of($tid, 10)), 'class request answered', 'class requests answered', 'cal', 'teal',
    static fn() => 'teacher/classes.php#requests');

// ---- figures ------------------------------------------------------------------------------------------

$tiles = [];
// Each tile: label, figure, small line, link, icon, kind (its colour).
$tiles[] = ['My students', number_format($students), 'in ' . $plural(count($batches), 'batch', 'batches'), null, 'users', 'blue'];
if ($ttOn) {
    $tiles[] = ['Classes this week', $weekTaught . ' of ' . $weekPlanned, 'taught so far', url('teacher/classes.php'), 'cal', 'teal'];
}
if ($hours) {
    $tiles[] = ['Teaching this month', Attendance::duration((int)$hours['class_minutes']), $plural((int)$hours['classes'], 'class', 'classes') . ' taught in ' . date('F', $now), url('teacher/hours.php'), 'clock', 'indigo'];
}

// Each batch keeps one colour, on its card and on its classes, so a class is matched to its batch at a glance.
$batchKind = static fn(int $id): string => ['blue', 'violet', 'teal', 'pink', 'indigo', 'orange'][$id % 6];

// ---- how a class reads -------------------------------------------------------------------------------

$stageLabel = static fn(string $stage, array $c): string => match ($stage) {
    'holiday' => 'Holiday',
    'cancelled' => 'Cancelled',
    'done' => 'Taught',
    'now' => 'On now',
    'soon' => 'In ' . max(1, (int)ceil((strtotime($c['date'] . ' ' . $c['starts_at']) - $now) / 60)) . ' min',
    'over' => 'Not marked',
    default => 'Later',
};
$untilStart = static function (array $c) use ($now): string {
    $m = max(1, (int)ceil((strtotime($c['date'] . ' ' . $c['starts_at']) - $now) / 60));
    return $m < 60 ? 'in ' . $m . ' min' : 'in ' . intdiv($m, 60) . ' h ' . ($m % 60) . ' min';
};
$room = static fn(?string $r): string => $r ? (stripos($r, 'room') === 0 ? $r : 'Room ' . $r) : '';
$hour = (int)date('G', $now);
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

$paths = [
    'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6.5 6.5 0 0 1 3.5 6"/>',
    'cal'   => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/>',
    'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'help'  => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6V14M12 17.5v.01"/>',
    'file'  => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/>',
    'pen'   => '<path d="M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
    'flag'  => '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>',
    'alert' => '<path d="M12 3l10 18H2z"/><path d="M12 10v4M12 17.5v.01"/>',
    'chat'  => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/>',
    'user'  => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'leave' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18M9 15l2 2 4-4"/>',
    'arrow' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
    'ok'    => '<path d="M20 6L9 17l-5-5"/>',
    'play'  => '<circle cx="12" cy="12" r="9"/><path d="M10 8.5v7l6-3.5z"/>',
    'pin'   => '<path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
];
$icon = static fn(string $k, int $s = 16): string =>
    '<svg width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$k] ?? '') . '</svg>';
$arrow = $icon('arrow', 14);
$epoch = static fn(array $c, string $col): int => (int)strtotime($c['date'] . ' ' . $c[$col]);

$pageTitle = 'Dashboard';
$area      = AREA_TEACHER;
$navKey    = 'teacher-home';
$uiShadcn  = true;
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/admin-dashboard.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('assets/css/teacher-dashboard.css')) ?>">

<section class="ad-hero">
  <div class="ad-hero-text">
    <h1><?= e($greet) ?>, <?= e((string)($me['name'] ?? 'there')) ?></h1>
    <p><?= e(date('l, j F Y', $now)) ?></p>
  </div>
  <?php if ($punchOn): ?>
    <form method="post" action="<?= e(url('teacher/punch.php')) ?>" class="td-punch" data-punch>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="punch"><input type="hidden" name="back" value="home">
      <input type="hidden" name="lat" value=""><input type="hidden" name="lng" value=""><input type="hidden" name="acc" value=""><input type="hidden" name="geo_error" value="">
      <span class="td-punch-state<?= $punchedIn ? ' is-in' : '' ?>">
        <?php if (!$last): ?>
          Not punched in yet
        <?php elseif ($punchedIn): ?>
          Punched in at <b><?= e(date('g:i a', strtotime((string)$last['punched_at']))) ?></b>
        <?php else: ?>
          Punched out at <b><?= e(date('g:i a', strtotime((string)$last['punched_at']))) ?></b>
        <?php endif; ?>
      </span>
      <button type="submit" name="kind" value="<?= $punchedIn ? 'out' : 'in' ?>" class="btn btn-sm<?= $punchedIn ? '' : ' btn-primary' ?>"><?= $punchedIn ? 'Punch out' : 'Punch in' ?></button>
      <span class="td-punch-note punch-status" aria-live="polite">Asks your phone for its location once. <a href="<?= e(url('teacher/punch.php')) ?>">More</a></span>
    </form>
  <?php endif; ?>
</section>

<?php if ($ttOn): ?>
  <section class="ui-card td-today" id="today" data-tt-now="<?= $now ?>">
    <div class="ui-card-header">
      <div>
        <h2 class="ui-card-title">Today's classes</h2>
        <p class="ui-card-desc"><?= e(date('l, j F', $now)) ?><?= $classes ? ' · ' . e($plural(count($classes), 'class', 'classes')) : '' ?></p>
      </div>
      <a href="<?= e(url('teacher/classes.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm">Whole week <?= $arrow ?></a>
    </div>
    <div class="ui-card-content">
      <?php if ($next):
          $nextOn = Timetable::stage($next, $now) === 'now';
          $what = static fn(array $c): string => implode(', ', array_filter([Timetable::time($c['starts_at']) . ' – ' . Timetable::time($c['ends_at']),
              (string)$c['batch_name'], (string)($c['subject_name'] ?? ''), $room($c['room'] ?? null)]));
          // Every class still to come today, so the line moves on to the next when one ends.
          $ahead = [];
          foreach ($classes as $c) {
              if (in_array(Timetable::stage($c, $now), ['now', 'soon', 'later'], true)) {
                  $ahead[] = ['s' => $epoch($c, 'starts_at'), 'e' => $epoch($c, 'ends_at'), 'w' => $what($c)];
              }
          } ?>
        <div class="td-next<?= $nextOn ? ' is-now' : '' ?>" data-tt-next data-tt-list="<?= e((string)json_encode($ahead)) ?>">
          <span class="td-next-ico"><?= $icon('clock', 18) ?></span>
          <span>
            <strong data-tt-next-lead><?= $nextOn ? 'On now' : 'Next class ' . e($untilStart($next)) ?></strong>
            <span class="td-next-what" data-tt-next-what><?= e($what($next)) ?></span>
          </span>
        </div>
      <?php endif; ?>

      <?php if (!$classes): ?>
        <p class="ad-empty">No class today.<?php if ($later): ?> Next: <b><?= e(date('l j M', strtotime($later['date']))) ?>, <?= e(Timetable::time($later['starts_at'])) ?></b>, <?= e((string)$later['batch_name']) ?><?= !empty($later['subject_name']) ? ', ' . e((string)$later['subject_name']) : '' ?>.<?php endif; ?></p>
      <?php else: ?>
        <?php if (!$next): ?><p class="ad-empty td-done-line">No more classes today.<?php if ($later): ?> Next: <b><?= e(date('l j M', strtotime($later['date']))) ?>, <?= e(Timetable::time($later['starts_at'])) ?></b>, <?= e((string)$later['batch_name']) ?>.<?php endif; ?></p><?php endif; ?>
        <ul class="td-classes">
          <?php foreach ($classes as $c):
              $stage = Timetable::stage($c, $now);
              $live = in_array($stage, ['later', 'soon', 'now', 'over'], true);
              $st = $c['session_id'] ? ($punches[(int)$c['session_id']] ?? []) : [];
              $covering = ($c['cover_id'] ?? null) !== null && (int)$c['cover_id'] === $tid;
              $isNext = $next && $next['key'] === $c['key']; ?>
            <li class="td-class is-<?= e($stage) ?><?= $isNext ? ' is-next' : '' ?> k-<?= e($batchKind((int)$c['batch_id'])) ?>" id="c-<?= e($c['key']) ?>">
              <span class="td-time"><?= e(Timetable::time($c['starts_at'])) ?><small><?= e(Timetable::time($c['ends_at'])) ?></small></span>
              <span class="td-what">
                <strong><?= e(implode(' · ', array_filter([(string)($c['subject_name'] ?? ''), (string)$c['batch_name']]))) ?><?php if ($covering): ?> <span class="td-tag">Substitute</span><?php endif; ?><?php if ($c['extra']): ?> <span class="td-tag">Extra class</span><?php endif; ?></strong>
                <span><?= e(implode(' · ', array_filter([$room($c['room'] ?? null), $covering ? 'Covering for ' . ($c['teacher_name'] ?? 'a teacher on leave') : '']))) ?></span>
                <?php if ($c['status'] === 'cancelled' && $c['note']): ?><span><?= e((string)$c['note']) ?></span><?php endif; ?>
                <?php if ($c['status'] === 'done' && ($c['chapter_name'] || $c['topic'])): ?><span><?= e(implode(' · ', array_filter([(string)($c['chapter_name'] ?? ''), (string)($c['topic'] ?? '')]))) ?></span><?php endif; ?>
              </span>
              <span class="ad-state td-state is-<?= e($stage) ?>"<?= $live ? ' data-tt-start="' . $epoch($c, 'starts_at') . '" data-tt-end="' . $epoch($c, 'ends_at') . '"' : '' ?>><?= $stage === 'now' ? '<i aria-hidden="true"></i>' : '' ?><span><?= e($stageLabel($stage, $c)) ?></span></span>
              <?php if ($c['status'] !== 'cancelled'): ?>
                <span class="td-actions">
                  <?php if ($classPunch && $c['date'] === $today):
                      $kind = empty($st['in']) ? 'in' : (empty($st['out']) ? 'out' : '');
                      $why = $kind !== '' ? Attendance::whyNotClassPunch($tid, $c, $kind, $now) : 'done'; ?>
                    <?php if (!empty($st['in'])): ?>
                      <span class="td-hint">Started <?= e(date('g:i a', strtotime((string)$st['in']))) ?><?= !empty($st['out']) ? ', ended ' . e(date('g:i a', strtotime((string)$st['out']))) : '' ?></span>
                    <?php endif; ?>
                    <?php if ($kind !== '' && $why === null): ?>
                      <form method="post" action="<?= e(url('teacher/punch.php')) ?>" class="inline-form" data-punch>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="class"><input type="hidden" name="key" value="<?= e($c['key']) ?>"><input type="hidden" name="back" value="home">
                        <input type="hidden" name="lat" value=""><input type="hidden" name="lng" value=""><input type="hidden" name="acc" value=""><input type="hidden" name="geo_error" value="">
                        <button type="submit" name="kind" value="<?= $kind ?>" class="btn btn-sm<?= $kind === 'in' ? ' btn-primary' : '' ?>"><?= $kind === 'in' ? 'Start class' : 'End class' ?></button>
                        <span class="td-hint punch-status" aria-live="polite"></span>
                      </form>
                    <?php elseif ($kind === 'in' && $now < $epoch($c, 'starts_at') - Attendance::CLASS_BEFORE_MIN * 60): ?>
                      <span class="td-hint">Start from <?= e(date('g:i a', $epoch($c, 'starts_at') - Attendance::CLASS_BEFORE_MIN * 60)) ?></span>
                    <?php endif; ?>
                  <?php endif; ?>
                  <?php if (Timetable::liveOpen($c, $now)): ?>
                    <a class="btn btn-sm" href="<?= e((string)$c['live_link']) ?>" target="_blank" rel="noopener noreferrer"><?= $icon('play', 14) ?> Live class</a>
                  <?php endif; ?>
                  <?php if ($attendanceOn && in_array($stage, ['now', 'over', 'done'], true)): ?>
                    <a class="btn btn-sm" href="<?= e(url('teacher/attendance.php?key=' . rawurlencode($c['key']))) ?>">Attendance</a>
                  <?php endif; ?>
                  <?php if (in_array($stage, ['now', 'over'], true)): ?>
                    <a class="btn btn-sm" href="<?= e(url('teacher/classes.php?week=' . $monday . '&mark=' . rawurlencode($c['key']))) ?>#c-<?= e($c['key']) ?>">Mark taught</a>
                  <?php endif; ?>
                  <?php if ($notesOn && in_array($stage, ['now', 'over', 'done'], true) && ClassNotes::whyNot($tid, $c) === null): ?>
                    <a class="btn btn-sm" href="<?= e(url('teacher/classes.php?week=' . $monday . '&notes=' . rawurlencode($c['key']))) ?>#c-<?= e($c['key']) ?>">Notes for students</a>
                  <?php endif; ?>
                </span>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </section>
<?php endif; ?>

<div class="ad-tiles td-tiles" style="--n: <?= count($tiles) ?>;">
  <?php foreach ($tiles as [$label, $value, $sub, $link, $ic, $kind]): ?>
    <?= $link ? '<a class="ad-tile k-' . e($kind) . '" href="' . e($link) . '">' : '<div class="ad-tile k-' . e($kind) . '">' ?>
      <span class="ad-tile-head"><span class="ad-tile-ico"><?= $icon($ic, 16) ?></span><span class="ad-tile-label"><?= e($label) ?></span></span>
      <span class="ad-tile-value"><?= e($value) ?></span>
      <span class="ad-tile-sub"><?= e($sub) ?></span>
    <?= $link ? '</a>' : '</div>' ?>
  <?php endforeach; ?>
</div>

<section class="ui-card td-block">
  <div class="ui-card-header">
    <div><h2 class="ui-card-title">Waiting for you</h2><p class="ui-card-desc">Press one to open it.</p></div>
  </div>
  <div class="ui-card-content">
    <?php if (!$work): ?>
      <div class="ad-clear"><span class="ad-clear-ico"><?= $icon('ok', 18) ?></span>All caught up. Nothing is waiting.</div>
    <?php else: ?>
      <div class="ad-work">
        <?php foreach ($work as $w): ?>
          <a class="ad-chip k-<?= e($w['kind']) ?>" href="<?= e($w['link']) ?>">
            <span class="ad-chip-ico"><?= $icon($w['icon'], 16) ?></span>
            <strong><?= number_format($w['n']) ?></strong>
            <span><?= e($w['label']) ?></span>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php if ($attention): ?>
  <section class="ui-card td-block">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Needs a look</h2><p class="ui-card-desc"><?= e($plural(count($attention), 'of your students', 'of your students')) ?>: attendance, marks, no test lately or homework</p></div>
      <a href="<?= e(url('teacher/at_risk.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm">See all <?= $arrow ?></a>
    </div>
    <div class="ui-card-content">
      <ul class="td-list">
        <?php foreach (array_slice($attention, 0, 6) as $at): ?>
          <li>
            <span class="td-who"><a href="<?= e(url('teacher/student.php?id=' . (int)$at['id'])) ?>"><?= e((string)$at['name']) ?></a><span>Roll <?= e((string)$at['roll_no']) ?></span></span>
            <span class="td-why"><?= e(implode('; ', $at['reasons'])) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>
<?php endif; ?>

<section class="ui-card td-block">
  <div class="ui-card-header">
    <div><h2 class="ui-card-title">My batches</h2><p class="ui-card-desc"><?= e($plural(count($batches), 'batch', 'batches')) ?><?= $canStudents && $batches ? ' · press one to see its students' : '' ?></p></div>
  </div>
  <div class="ui-card-content">
    <?php if (!$batches): ?>
      <p class="ad-empty">No batch yet. The admin puts you on your batches; once they do, they show here.</p>
    <?php else: ?>
      <div class="td-batches">
        <?php foreach ($batches as $b):
            $tag = $canStudents ? 'a' : 'div';
            $dates = implode(' – ', array_filter([$fmtDate($b['starts_on'] ?? null), $fmtDate($b['ends_on'] ?? null)])); ?>
          <<?= $tag ?> class="td-batch k-<?= e($batchKind((int)$b['id'])) ?>"<?= $canStudents ? ' href="' . e(url('teacher/batch.php?id=' . (int)$b['id'])) . '"' : '' ?>>
            <span class="td-batch-name"><?= e((string)$b['name']) ?><?php if (!empty($b['category'])): ?><span class="td-tag"><?= e(Course::label((string)$b['category'])) ?></span><?php endif; ?></span>
            <span class="td-batch-sub"><?= e(implode(' · ', array_filter([(string)$b['subjects'], (string)($b['session_label'] ?? ''), $b['is_active'] ? '' : 'switched off']))) ?></span>
            <?php if ($dates !== ''): ?><span class="td-batch-sub"><?= e($dates) ?></span><?php endif; ?>
            <span class="td-batch-count"><b><?= (int)$b['student_count'] ?></b> <?= (int)$b['student_count'] === 1 ? 'student' : 'students' ?></span>
          </<?= $tag ?>>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php if ($recent): ?>
  <section class="ui-card td-block">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Latest papers from your students</h2></div>
      <a href="<?= e(url('teacher/papers.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm">See all <?= $arrow ?></a>
    </div>
    <div class="ui-card-content">
      <ul class="td-list">
        <?php foreach ($recent as $a): ?>
          <li>
            <span class="td-who"><a href="<?= e(url('teacher/student.php?id=' . (int)$a['student_id'])) ?>"><?= e((string)$a['sname']) ?></a><span>Roll <?= e((string)$a['roll_no']) ?></span></span>
            <span class="td-why"><?php if ($canDetail): ?><a href="<?= e(url('teacher/attempt.php?id=' . (int)$a['id'])) ?>"><?= e((string)$a['title']) ?></a><?php else: ?><?= e((string)$a['title']) ?><?php endif; ?><span><?= e(fmt_datetime((string)($a['submitted_at'] ?: $a['started_at']))) ?></span></span>
            <span class="td-score"><?= e((string)(float)$a['score']) ?> / <?= e((string)(float)$a['max_score']) ?><?= $a['pct'] !== null ? '<small>' . e((string)$a['pct']) . '%</small>' : '' ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>
<?php endif; ?>

<?php if ($punchOn): ?><script src="<?= e(asset_url('assets/js/punch.js')) ?>" defer></script><?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
