<?php

/**
 * Dashboard (redesigned in 1.96.0): what is happening today, what is
 * waiting for someone, and how the students are doing.
 *
 * Written for a teacher running an institute, not for a developer (owner's
 * request): plain words, a few clear figures, and every card a way to the
 * page that deals with it. Nothing here is the only place a figure lives.
 *
 * Every part asks the same two questions its page asks: is the feature on
 * (Features::on), and may this person open the page (StaffAccess). An admin
 * kept to branches sees their own students' papers, classes and fees only.
 */

declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_ADMIN);

// Nothing else closes a paper the student walked away from: it stays
// "in progress" with no score until they happen to come back. There
// is no scheduler on this host, so the people who read results are the
// ones who trigger the tidy-up.
Attempt::expireStale();

$may         = static fn(string $page): bool => StaffAccess::allowsPage($page);
$seeAttempts = $may('admin/attempts.php');
$seeReports  = $may('admin/reports.php');
$seeBank     = $may('qbank/questions.php');
$seePatterns = $may('admin/pattern_edit.php');
$seeImports  = $may('qbank/bulk_upload.php');
$seeChapters = $may('qbank/chapters.php');
$seeStudents = $may('admin/students.php');
$seeFees     = Features::on('fees') && Fees::ready() && $may('admin/fees.php');

$plural = static fn(int $n, string $one, ?string $many = null): string =>
    number_format($n) . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));

// A kept admin's papers are their own branches' students' (a guest's paper has no student, so it is left out).
$mine = Branch::andStudentIn('a.student_id');
$todayDate = date('Y-m-d');

// A part whose table an older copy lacks must never take the dashboard down.
$safely = static function (callable $f, $fallback = null) {
    try {
        return $f();
    } catch (Throwable $e) {
        error_log('Dashboard: ' . $e->getMessage());
        return $fallback;
    }
};

// ---- activity ----------------------------------------------------------------------------------

$activity = Db::one(
    "SELECT COALESCE(SUM(a.started_at >= CURDATE()), 0)                           AS today,
            COALESCE(SUM(a.started_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)), 0) AS week,
            COALESCE(SUM(a.started_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
                AND a.started_at < DATE_SUB(CURDATE(), INTERVAL 6 DAY)), 0)       AS prev_week,
            COALESCE(SUM(a.status = 'in_progress'
                AND (a.deadline_at IS NULL OR a.deadline_at > NOW())), 0)         AS sitting_now
       FROM quiz_attempts a
      WHERE (a.started_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY) OR a.status = 'in_progress')" . $mine
) ?? [];
$today      = (int)($activity['today'] ?? 0);
$week       = (int)($activity['week'] ?? 0);
$prevWeek   = (int)($activity['prev_week'] ?? 0);
$sittingNow = (int)($activity['sitting_now'] ?? 0);

// Finished papers in the last thirty days: every "how are they doing" figure below describes this one set.
$closed30 = "a.status <> 'in_progress' AND a.started_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)" . $mine;
$month = Db::one(
    "SELECT COUNT(*) AS finished,
            COUNT(DISTINCT LOWER(TRIM(a.student_name)), COALESCE(a.phone, '')) AS students,
            AVG(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS avg_pct
       FROM quiz_attempts a WHERE $closed30"
) ?? [];

// One bar per day for a fortnight, days with nothing included: a gap has to mean "no tests", not "no row".
$perDay = [];
for ($i = 13; $i >= 0; $i--) {
    $perDay[date('Y-m-d', strtotime("-$i days"))] = 0;
}
foreach (Db::all("SELECT DATE(a.started_at) AS d, COUNT(*) AS n FROM quiz_attempts a
                   WHERE a.started_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)" . $mine . ' GROUP BY DATE(a.started_at)') as $row) {
    if (isset($perDay[$row['d']])) {
        $perDay[$row['d']] = (int)$row['n'];
    }
}

// How students scored: four plain bands a teacher reads at a glance.
$bands = Db::one(
    "SELECT COALESCE(SUM(p >= 75), 0) AS b4, COALESCE(SUM(p >= 50 AND p < 75), 0) AS b3,
            COALESCE(SUM(p >= 25 AND p < 50), 0) AS b2, COALESCE(SUM(p < 25), 0) AS b1
       FROM (SELECT a.score / a.max_score * 100 AS p FROM quiz_attempts a WHERE $closed30 AND a.max_score > 0) t"
) ?? [];
$bandRows = [
    ['75% or more', (int)($bands['b4'] ?? 0)],
    ['50% to 75%', (int)($bands['b3'] ?? 0)],
    ['25% to 50%', (int)($bands['b2'] ?? 0)],
    ['Below 25%', (int)($bands['b1'] ?? 0)],
];
$bandTotal = array_sum(array_column($bandRows, 1));

$mix = Db::one(
    "SELECT COALESCE(SUM(aa.result = 'correct'), 0)     AS correct,
            COALESCE(SUM(aa.result = 'partial'), 0)     AS partial,
            COALESCE(SUM(aa.result = 'wrong'), 0)       AS wrong,
            COALESCE(SUM(aa.result = 'unattempted'), 0) AS blank
       FROM quiz_attempts a JOIN attempt_answers aa ON aa.attempt_id = a.id
      WHERE $closed30"
) ?? [];
$mixTotal = array_sum(array_map('intval', $mix));

$weakChapters = Db::all(
    "SELECT c.name, MAX(sj.name) AS subject_name, SUM(aa.result <> 'unattempted') AS answered, SUM(aa.result = 'correct') AS correct
       FROM quiz_attempts a
       JOIN attempt_answers aa ON aa.attempt_id = a.id
       JOIN questions q        ON q.id = aa.question_id
       JOIN chapters c         ON c.id = q.chapter_id
       LEFT JOIN subjects sj   ON sj.id = c.subject_id
      WHERE $closed30
      GROUP BY c.id, c.name
     HAVING answered >= 5
      ORDER BY (SUM(aa.result = 'correct') / SUM(aa.result <> 'unattempted')) ASC
      LIMIT 5"
);

// The week's best: students with an account, a whole paper each (never the daily set's ten questions).
$topStudents = !$seeReports ? [] : Db::all(
    "SELECT a.student_id, MAX(a.student_name) AS name, COUNT(*) AS tests, AVG(a.score / a.max_score * 100) AS pct
       FROM quiz_attempts a
      WHERE a.status <> 'in_progress' AND a.max_score > 0 AND a.mode <> 'daily' AND a.student_id IS NOT NULL
        AND a.started_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)" . $mine . '
      GROUP BY a.student_id
      ORDER BY pct DESC, tests DESC
      LIMIT 5'
);

// ---- the bank -----------------------------------------------------------------------------------

$bank = Db::one(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(is_active = 1), 0) AS live,
            COALESCE(SUM(is_active = 0), 0) AS hidden,
            COALESCE(SUM(question_type = 'single'), 0)    AS t_single,
            COALESCE(SUM(question_type = 'multiple'), 0)  AS t_multiple,
            COALESCE(SUM(question_type = 'numerical'), 0) AS t_numerical,
            COALESCE(SUM(question_type = 'passage'), 0)   AS t_passage,
            COALESCE(SUM(difficulty = 'easy'), 0)   AS d_easy,
            COALESCE(SUM(difficulty = 'medium'), 0) AS d_medium,
            COALESCE(SUM(difficulty = 'hard'), 0)   AS d_hard
       FROM questions WHERE " . Question::bankSql()
) ?? [];
$bankTotal    = (int)($bank['total'] ?? 0);
// By subject, once there is more than one (1.97.0).
$bySubject = $seeBank && Subject::many() ? array_values(array_filter(Subject::all(), static fn($sb) => (int)$sb['is_active'] === 1)) : [];
$chapterCount = (int)Db::value('SELECT COUNT(*) FROM chapters');

$recentImports = !$seeImports ? [] : Db::all(
    'SELECT b.filename, b.imported_count, b.created_at, c.name AS chapter_name
       FROM import_batches b
       LEFT JOIN chapters c ON c.id = b.chapter_id
      WHERE b.imported_count > 0
      ORDER BY b.created_at DESC
      LIMIT 4'
);

// ---- today ----------------------------------------------------------------------------------------

$classesToday = null;
if (Features::on('timetable') && Timetable::ready() && $may('admin/timetable.php')) {
    $classesToday = $safely(static function () use ($todayDate): array {
        $batchIds = array_map('intval', array_column(Db::all('SELECT b.id FROM batches b WHERE b.is_active = 1' . Branch::andIn('b')), 'id'));
        return Timetable::classes($batchIds, $todayDate, $todayDate);
    }, []);
}

// Teachers in today, and away on approved leave, among those this admin may see.
$staffToday = null;
if (Features::on('attendance') && Attendance::ready() && $may('admin/attendance.php')) {
    $staffToday = $safely(static function () use ($todayDate): ?array {
        $ids = array_map(static fn($t) => (int)$t['id'], Attendance::teachers());
        if (!$ids) {
            return null;
        }
        $away = 0;
        if (Features::on('leave') && Leave::ready()) {
            foreach (Leave::list('approved', 200) as $l) {
                $away += in_array((int)$l['staff_id'], $ids, true) && $l['starts_on'] <= $todayDate && $l['ends_on'] >= $todayDate ? 1 : 0;
            }
        }
        return ['all' => count($ids), 'in' => Attendance::inToday($ids), 'away' => $away];
    });
}

$scheduled = !$seePatterns ? [] : Db::all(
    "SELECT id, name, opens_at, closes_at
       FROM exam_patterns
      WHERE is_active = 1
        AND ((opens_at IS NOT NULL AND opens_at > NOW() AND opens_at < DATE_ADD(NOW(), INTERVAL 7 DAY))
          OR (closes_at IS NOT NULL AND closes_at > NOW() AND closes_at < DATE_ADD(NOW(), INTERVAL 7 DAY)))
      ORDER BY COALESCE(IF(opens_at > NOW(), opens_at, NULL), closes_at)
      LIMIT 4"
);

// ---- what is waiting for somebody -------------------------------------------------------------------
//
// Work: one chip per kind of waiting work, each to the page that clears it, only while the
// feature is on, the person may open that page, and something waits; its colour is its kind's
// (the k- classes in admin-dashboard.css). Urgent: things that can lock people out or lose data,
// shown in red above everything.

$work = [];
$chip = static function (bool $on, string $page, callable $count, string $one, string $many, string $icon, string $kind) use (&$work, $may, $safely): void {
    if (!$on || !$may($page)) {
        return;
    }
    $n = (int)$safely($count, 0);
    if ($n > 0) {
        $work[] = ['n' => $n, 'label' => $n === 1 ? $one : $many, 'link' => url($page), 'icon' => $icon, 'kind' => $kind];
    }
};
$viewer = static fn(): array => Chat::staffViewer(Auth::user());
$chip(Features::on('doubts'), 'admin/doubts.php', static fn() => Db::value("SELECT COUNT(*) FROM doubts WHERE status = 'open'" . Branch::andStudentIn('student_id')),
    'doubt to answer', 'doubts to answer', 'help', 'pink');
$chip(Features::on('tickets') && Ticket::ready(), 'admin/tickets.php', static fn() => Ticket::waitingCount(), 'ticket waiting', 'tickets waiting', 'ticket', 'pink');
$chip(Features::on('chat'), 'admin/chat.php', static fn() => Chat::unreadCount($viewer()) + count(Chat::officeWaiting($viewer())), 'message to read', 'messages to read', 'chat', 'pink');
$chip(Features::on('contact'), 'admin/messages.php', static fn() => ContactMessage::waiting(), 'website message', 'website messages', 'mail', 'pink');
$chip(Features::on('crm') && Enquiry::ready(), 'admin/enquiries.php', static fn() => Enquiry::dueCount(), 'enquiry to call back', 'enquiries to call back', 'phone', 'blue');
$chip(Features::on('admission') && Admission::ready(), 'admin/admission.php', static fn() => Admission::waitingCount(), 'admission form', 'admission forms', 'form', 'blue');
$chip(Features::on('leave') && Leave::ready(), 'admin/leave.php', static fn() => Leave::pendingCount(), 'leave request', 'leave requests', 'leave', 'teal');
$chip(Features::on('timetable') && ClassChange::ready(), 'admin/timetable.php', static fn() => ClassChange::pendingCount(), 'class change asked for', 'class changes asked for', 'clock', 'teal');
$chip(Features::on('attendance') && Attendance::ready(), 'admin/attendance.php', static fn() => Attendance::pendingCount(), 'attendance correction', 'attendance corrections', 'check', 'teal');
$chip(KeyChallenge::ready(), 'admin/challenges.php', static fn() => KeyChallenge::waitingCount(), 'answer key challenged', 'answer keys challenged', 'flag', 'violet');
// Active batches nobody teaches (2.6.0): the chip opens the Batches list on that filter.
// Only where the institute has teachers at all: a test-series copy with none is not nagged.
if ($may('admin/batches.php') && Batch::teachersReady() && Batch::teacherOptions() && ($noTeacher = (int)$safely(static fn() => Batch::withoutTeacherCount(), 0)) > 0) {
    $work[] = ['n' => $noTeacher, 'label' => $noTeacher === 1 ? 'batch without a teacher' : 'batches without a teacher',
        'link' => url('admin/batches.php?show=noteacher'), 'icon' => 'school', 'kind' => 'teal'];
}
$chip(true, 'qbank/question_reports.php', static fn() => Db::value("SELECT COUNT(DISTINCT question_id) FROM question_reports WHERE status = 'open'"),
    'question reported by students', 'questions reported by students', 'flag', 'orange');
$chip(Features::on('notes'), 'qbank/notes_review.php', static fn() => Notes::pendingCount(), 'study file to approve', 'study files to approve', 'file', 'indigo');
$chip(Features::on('videos') && Lectures::ready(), 'admin/lectures.php', static fn() => (int)(Lectures::pendingCount()['n'] ?? 0), 'lecture to approve', 'lectures to approve', 'play', 'violet');

$urgent = [];
// The schema file ships a password, and that file is in the repository, so the password is public knowledge.
$adminHash = (string)Db::value("SELECT password_hash FROM admin_users WHERE username = 'admin' AND is_active = 1");
// Only the super admin may change that account (rule 5), so only they are told.
if (Auth::realRole() === ROLE_SUPER && $adminHash && (password_verify('123456', $adminHash) || password_verify('changeme', $adminHash))) {
    $urgent[] = ['The admin account still has the default password. Change it now.', url('super/admins.php')];
}
if (get_setting('maintenance_mode') === '1') {
    $urgent[] = ['Maintenance mode is on. Students cannot open the app.', Auth::isSuper() ? url('super/app.php#maintenance') : null];
}
// Backups are the super admin's, so only they are told.
if (Auth::isSuper()) {
    $lastBackup = get_setting('last_backup_at');
    if (!$lastBackup) {
        $urgent[] = ['The database has never been backed up from here.', url('super/backup.php')];
    } elseif (strtotime($lastBackup) < strtotime('-14 days')) {
        $urgent[] = ['The last database backup was on ' . date('d M Y', strtotime($lastBackup)) . '.', url('super/backup.php')];
    }
}

// The bank: work to fix, then small things worth knowing, folded away.
$fixes = [];
$problemCount = $seeBank ? (int)$safely(static fn() => Question::problemCount(), 0) : 0;
if ($problemCount > 0) {
    $fixes[] = [$plural($problemCount, 'question') . ' with a problem (a missing figure, a repeat, a broken answer or maths that does not show).', url('qbank/questions.php?problem=1')];
}
// A mock paper that asks for more than the bank holds is dealt short. Counted here so it is found on a quiet day, not by a student.
$liveCategories = array_column(Db::all('SELECT DISTINCT category FROM chapters WHERE is_visible = 1'), 'category');
foreach ($seePatterns ? Db::all("SELECT id, name FROM exam_patterns WHERE is_active = 1 AND mode = 'mock'") : [] as $p) {
    // A paper uploaded from a file has its own fixed questions, never dealt short.
    if ($safely(static fn() => MockPaper::paper((int)$p['id'])) !== null) {
        continue;
    }
    $want = (int)Db::value('SELECT COALESCE(SUM(question_count), 0) FROM exam_sections WHERE pattern_id = ?', [(int)$p['id']]);
    $best = 0;
    foreach ($liveCategories as $cat) {
        $best = max($best, Attempt::countAvailable((int)$p['id'], null, (string)$cat));
    }
    if ($want > 0 && $best < $want) {
        $fixes[] = [$p['name'] . ' can only be given ' . $best . ' of its ' . $want . ' questions.', url('admin/pattern_edit.php?id=' . (int)$p['id'])];
    }
}
$small = [];
$hidden = (int)($bank['hidden'] ?? 0);
if ($hidden > 0 && $seeBank) {
    $small[] = [$plural($hidden, 'question') . ' hidden from students.', url('qbank/questions.php?visible=0')];
}
$hiddenChapters = $seeChapters ? (int)Db::value('SELECT COUNT(*) FROM chapters WHERE is_visible = 0') : 0;
if ($hiddenChapters > 0) {
    $small[] = [$plural($hiddenChapters, 'chapter') . ' hidden from students.', url('qbank/chapters.php')];
}
$emptyChapters = $seeChapters ? (int)Db::value('SELECT COUNT(c.id) FROM chapters c LEFT JOIN questions q ON c.id = q.chapter_id AND ' . Question::bankSql('q') . ' WHERE q.id IS NULL') : 0;
if ($emptyChapters > 0) {
    $small[] = [$plural($emptyChapters, 'chapter') . ' with no questions yet.', url('qbank/chapters.php')];
}
$inBin = $may('qbank/trash.php') ? (int)Db::value('SELECT COUNT(*) FROM questions_trash') : 0;
if ($inBin > 0) {
    $small[] = [$plural($inBin, 'question') . ' in the recycle bin.', url('qbank/trash.php')];
}

// ---- recent activity: from the tables that hold each event, newest first ------------------------------

$feed = [];
if ($seeAttempts) {
    foreach (Db::all("SELECT a.id, a.student_name, a.mode, a.score, a.max_score, a.status, a.submitted_at, a.started_at, a.chapter_ids, a.group_test_id,
                             c.name AS chapter_name, p.name AS pattern_name
                        FROM quiz_attempts a
                        LEFT JOIN chapters c ON c.id = a.chapter_id
                        LEFT JOIN exam_patterns p ON p.id = a.pattern_id
                       WHERE a.status <> 'in_progress'" . $mine . '
                       ORDER BY COALESCE(a.submitted_at, a.started_at) DESC LIMIT 6') as $a) {
        $test = match ($a['mode']) {
            'daily' => 'the daily revision',
            'group' => Attempt::title($a),
            'practice' => $a['chapter_name'] ? Attempt::chapterLabel($a['chapter_name'], $a['chapter_ids']) . ' practice' : 'a practice test',
            default => (string)($a['pattern_name'] ?: 'a test'),
        };
        $score = (float)$a['max_score'] > 0 ? ' and scored ' . round((float)$a['score'] / (float)$a['max_score'] * 100) . '%' : '';
        $feed[] = ['at' => (string)($a['submitted_at'] ?: $a['started_at']), 'icon' => 'check',
            'text' => $a['student_name'] . ' finished ' . $test . $score . '.', 'link' => url('admin/attempt_view.php?id=' . (int)$a['id'])];
    }
}
if ($seeStudents) {
    $safely(static function () use (&$feed): void {
        foreach (Db::all('SELECT s.id, s.name, s.created_at FROM students s WHERE s.deleted_at IS NULL AND ' . Student::typeSql(Student::TYPE_STUDENT, 's')
            . ' AND s.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)' . Branch::andIn('s') . ' ORDER BY s.created_at DESC LIMIT 4') as $s) {
            $feed[] = ['at' => (string)$s['created_at'], 'icon' => 'user', 'text' => $s['name'] . ' joined as a student.', 'link' => url('admin/student_edit.php?id=' . (int)$s['id'])];
        }
    });
}
if (Branch::scope() === null && $may('admin/users.php')) {
    $safely(static function () use (&$feed): void {
        foreach (Db::all('SELECT s.name, s.created_at FROM students s WHERE s.deleted_at IS NULL AND ' . Student::typeSql(Student::TYPE_USER, 's')
            . ' AND s.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) ORDER BY s.created_at DESC LIMIT 4') as $s) {
            $feed[] = ['at' => (string)$s['created_at'], 'icon' => 'user', 'text' => $s['name'] . ' made an account.', 'link' => url('admin/users.php')];
        }
    });
}
if ($seeFees) {
    $safely(static function () use (&$feed, $todayDate): void {
        foreach (array_slice(array_reverse(Fees::received(date('Y-m-d', strtotime('-14 days')), $todayDate)), 0, 4) as $p) {
            if ((int)$p['amount_paise'] > 0) {
                $feed[] = ['at' => (string)($p['created_at'] ?? ($p['paid_on'] . ' 12:00:00')), 'icon' => 'rupee',
                    'text' => $p['student_name'] . ' paid ' . Fees::money((int)$p['amount_paise']) . ' towards ' . $p['title'] . '.', 'link' => url('admin/fees.php')];
            }
        }
    });
}
if (Features::on('doubts') && $may('admin/doubts.php')) {
    $safely(static function () use (&$feed): void {
        foreach (Db::all('SELECT d.created_at, s.name FROM doubts d LEFT JOIN students s ON s.id = d.student_id
                           WHERE d.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)' . Branch::andStudentIn('d.student_id') . ' ORDER BY d.created_at DESC LIMIT 4') as $d) {
            $feed[] = ['at' => (string)$d['created_at'], 'icon' => 'help', 'text' => ((string)$d['name'] ?: 'A student') . ' asked a doubt.', 'link' => url('admin/doubts.php')];
        }
    });
}
usort($feed, static fn(array $x, array $y): int => strcmp($y['at'], $x['at']));
$feed = array_slice($feed, 0, 8);

// ---- the figures at the top ----------------------------------------------------------------------------

// Week on week, in words. No colour: more tests is not "good" and fewer is not "bad".
$diff = $week - $prevWeek;
$trend = match (true) {
    $prevWeek === 0 && $week === 0 => 'none last week either',
    $prevWeek === 0 => 'none the week before',
    $diff === 0 => 'same as last week',
    $diff > 0 => $plural($diff, 'more') . ' than last week',
    default => $plural(-$diff, 'fewer', 'fewer') . ' than last week',
};
$tiles = [];
// Each tile: label, figure, small line, link, icon, kind (its colour).
$tiles[] = ['Tests this week', number_format($week), $trend, $seeAttempts ? url('admin/attempts.php') : null, 'check', 'violet'];
if ($seeReports) {
    $tiles[] = ['Average score', ($month['avg_pct'] ?? null) !== null ? round((float)$month['avg_pct']) . '%' : '—',
        'in ' . $plural((int)($month['finished'] ?? 0), 'test') . ', last 30 days', url('admin/reports.php'), 'target', 'pink'];
    $tiles[] = ['Active students', number_format((int)($month['students'] ?? 0)), 'took a test in 30 days', url('admin/reports.php'), 'users', 'blue'];
}
if ($seeStudents) {
    $type = Student::typeSql(Student::TYPE_STUDENT, 's');
    $active = (int)Db::value("SELECT COUNT(*) FROM students s WHERE s.deleted_at IS NULL AND s.is_active = 1 AND $type" . Branch::andIn('s'));
    $joined = (int)Db::value("SELECT COUNT(*) FROM students s WHERE s.deleted_at IS NULL AND $type AND s.created_at >= ?" . Branch::andIn('s'), [date('Y-m-01') . ' 00:00:00']);
    $tiles[] = ['Enrolled students', number_format($active), $joined > 0 ? $plural($joined, 'new', 'new') . ' this month' : 'no one new this month', url('admin/students.php'), 'school', 'teal'];
}
if ($seeFees) {
    $tiles[] = ['Fees received', Fees::money(Fees::receivedTotals(date('Y-m-01'), $todayDate)), 'this month', url('admin/fees.php'), 'rupee', 'indigo'];
}
if ($seeBank) {
    $tiles[] = ['Questions', number_format((int)($bank['live'] ?? 0)), 'in ' . $plural($chapterCount, 'chapter'), url('qbank/questions.php'), 'book', 'orange'];
}

// ---- quick actions: the commonest jobs, only those this person may do ----------------------------------

$actions = [];
if ($may('qbank/question_edit.php')) {
    $actions[] = ['New question', url('qbank/question_edit.php'), 'plus', 'orange'];
}
if ($seeImports) {
    $actions[] = ['Upload questions', url('qbank/bulk_upload.php'), 'upload', 'pink'];
}
if ($seePatterns) {
    $actions[] = ['New mock paper', url('admin/pattern_edit.php?mode=mock'), 'paper', 'violet'];
}
if ($seeStudents) {
    $actions[] = ['Add a student', url('admin/student_edit.php'), 'user', 'blue'];
}
if (Features::on('bulk') && $may('admin/bulk.php')) {
    $actions[] = ['Send a message', url('admin/bulk.php'), 'mail', 'teal'];
}
if ($seeReports) {
    $actions[] = ['Reports', url('admin/reports.php'), 'chart', 'indigo'];
}
// An admin who may teach (2.7.0) is shown the way in: the Teacher panel once on a batch, else a batch to join (2.10.5).
if (Auth::realRole() === ROLE_ADMIN && Teaching::mayTeach()) {
    if (Teaching::allowed()) {
        array_unshift($actions, ['Teacher panel', url('teacher/index.php'), 'school', 'teal']);
    } elseif ($may('admin/batches.php')) {
        $actions[] = ['Teach a batch', url('admin/batches.php?teach=1'), 'school', 'teal'];
    }
}

$hour  = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

// Chart geometry: the plot is 560 by 150 inside the viewBox, with room for the scale and the dates.
$peak  = max(1, max($perDay));
$top   = max(4, (int)(ceil($peak / 4) * 4));
$plotX = 34;
$plotY = 10;
$plotW = 560;
$plotH = 150;
$slot  = $plotW / count($perDay);
$barW  = min(26, $slot - 10);

$pageTitle = 'Dashboard';
$area   = AREA_ADMIN;
$navKey = 'dashboard';
$uiShadcn = true;
require __DIR__ . '/../includes/header.php';

$paths = [
    'check'  => '<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
    'target' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>',
    'users'  => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18.5 20a6.5 6.5 0 0 0-3-5.5"/>',
    'school' => '<path d="M2 9l10-5 10 5-10 5z"/><path d="M6 11v5c3 2 9 2 12 0v-5"/>',
    'rupee'  => '<path d="M6 4h12M6 9h12M14 4c3 0 4 2.5 4 5s-2 5-6 5H6l8 7"/>',
    'book'   => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20V3H6.5A2.5 2.5 0 0 0 4 5.5z"/><path d="M4 19.5V21h16"/>',
    'plus'   => '<path d="M12 5v14M5 12h14"/>',
    'upload' => '<path d="M12 15V3M7 8l5-5 5 5"/><path d="M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/>',
    'paper'  => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/>',
    'user'   => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'mail'   => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
    'chart'  => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    'help'   => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6V14M12 17.5v.01"/>',
    'ticket' => '<path d="M3 9a3 3 0 0 0 0 6v3h18v-3a3 3 0 0 1 0-6V6H3z"/><path d="M13 6v12" stroke-dasharray="2 2"/>',
    'chat'   => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/>',
    'phone'  => '<path d="M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 5a2 2 0 0 1 2-2z"/>',
    'form'   => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h3"/>',
    'leave'  => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18M9 15l2 2 4-4"/>',
    'clock'  => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'flag'   => '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>',
    'file'   => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/>',
    'play'   => '<circle cx="12" cy="12" r="9"/><path d="M10 8.5v7l6-3.5z"/>',
    'alert'  => '<path d="M12 3l10 18H2z"/><path d="M12 10v4M12 17.5v.01"/>',
    'arrow'  => '<path d="M5 12h14M13 6l6 6-6 6"/>',
    'cal'    => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/>',
    'ok'     => '<path d="M20 6L9 17l-5-5"/>',
];
$icon = static fn(string $k, int $s = 16): string =>
    '<svg width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$k] ?? '') . '</svg>';
$arrow = $icon('arrow', 14);
$nowHm = date('H:i');
?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/admin-dashboard.css')) ?>">

<section class="ad-hero">
  <div class="ad-hero-text">
    <h1><?= e($greet) ?>, <?= e(Auth::user()['name'] ?? 'there') ?></h1>
    <p>
      <?= e(date('l, j F Y')) ?>
      <span class="ad-live<?= $sittingNow > 0 ? ' is-on' : '' ?>">
        <?php if ($sittingNow > 0): ?>
          <i aria-hidden="true"></i><?= e($plural($sittingNow, 'student')) ?> taking a test right now
        <?php elseif ($today > 0): ?>
          <?= e($plural($today, 'test')) ?> started today
        <?php else: ?>
          No tests started yet today
        <?php endif; ?>
      </span>
    </p>
  </div>
  <?php if ($actions): ?>
    <nav class="ad-actions" aria-label="Quick actions">
      <?php foreach ($actions as [$label, $href, $ic, $kind]): ?>
        <a class="ad-action k-<?= e($kind) ?>" href="<?= e($href) ?>"><span class="ad-action-ico"><?= $icon($ic, 18) ?></span><?= e($label) ?></a>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>
</section>

<?php if ($urgent): ?>
  <div class="ad-urgent" role="alert">
    <span class="ad-urgent-ico"><?= $icon('alert', 18) ?></span>
    <ul>
      <?php foreach ($urgent as [$text, $link]): ?>
        <li><?= $link ? '<a href="' . e($link) . '">' . e($text) . '</a>' : e($text) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<?php // One row of tiles on a computer whatever their number: three a row when there are more than four and less room. ?>
<div class="ad-tiles<?= count($tiles) > 4 ? ' is-many' : '' ?>" style="--n: <?= count($tiles) ?>;">
  <?php foreach ($tiles as [$label, $value, $sub, $link, $ic, $kind]): ?>
    <?= $link ? '<a class="ad-tile k-' . e($kind) . '" href="' . e($link) . '">' : '<div class="ad-tile k-' . e($kind) . '">' ?>
      <span class="ad-tile-head"><span class="ad-tile-ico"><?= $icon($ic, 16) ?></span><span class="ad-tile-label"><?= e($label) ?></span></span>
      <span class="ad-tile-value"><?= e($value) ?></span>
      <span class="ad-tile-sub"><?= e($sub) ?></span>
    <?= $link ? '</a>' : '</div>' ?>
  <?php endforeach; ?>
</div>

<div class="ad-row ad-row-2">
  <section class="ui-card">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Today</h2><p class="ui-card-desc"><?= e(date('l, j F')) ?></p></div>
      <?php if ($classesToday !== null): ?><a href="<?= e(url('admin/timetable.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm">Timetable <?= $arrow ?></a><?php endif; ?>
    </div>
    <div class="ui-card-content ad-today">
      <?php if ($classesToday !== null): ?>
        <h3 class="ad-sub">Classes</h3>
        <?php if (!$classesToday): ?>
          <p class="ad-empty">No classes today.</p>
        <?php else: ?>
          <ul class="ad-classes">
            <?php foreach (array_slice($classesToday, 0, 6) as $c):
                [$state, $stateLabel] = match (true) {
                    $c['status'] === 'done' => ['ok', 'Taught'],
                    $c['status'] === 'cancelled' => ['off', !empty($c['holiday']) ? 'Holiday' : 'Cancelled'],
                    $c['starts_at'] <= $nowHm && $c['ends_at'] > $nowHm => ['now', 'On now'],
                    $c['ends_at'] <= $nowHm => ['late', 'Not marked'],
                    default => ['later', 'Later'],
                }; ?>
              <li>
                <span class="ad-class-time"><?= e(Timetable::time($c['starts_at'])) ?></span>
                <span class="ad-class-what">
                  <strong><?= e(($c['subject_name'] ?: 'Class') . ' · ' . $c['batch_name']) ?></strong>
                  <span><?= e(($c['cover_name'] ?? null) ? $c['cover_name'] . ' (substitute)' : ($c['teacher_name'] ?: 'Any teacher of the batch')) ?><?= $c['room'] ? ' · ' . (stripos((string)$c['room'], 'room') === 0 ? '' : 'Room ') . e((string)$c['room']) : '' ?></span>
                </span>
                <span class="ad-state is-<?= e($state) ?>"><?= $state === 'now' ? '<i aria-hidden="true"></i>' : '' ?><?= e($stateLabel) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
          <?php if (count($classesToday) > 6): ?><p class="ad-more"><a href="<?= e(url('admin/timetable.php')) ?>">and <?= count($classesToday) - 6 ?> more</a></p><?php endif; ?>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($staffToday !== null): ?>
        <h3 class="ad-sub">Teachers</h3>
        <p class="ad-line">
          <a href="<?= e(url('admin/attendance.php')) ?>"><strong><?= (int)$staffToday['in'] ?> of <?= (int)$staffToday['all'] ?></strong> have punched in</a><?php if ($staffToday['away'] > 0): ?> · <?= e($plural((int)$staffToday['away'], 'teacher')) ?> on leave<?php endif; ?>
        </p>
      <?php endif; ?>

      <?php if ($seePatterns): ?>
        <h3 class="ad-sub">Tests this week</h3>
        <?php if (!$scheduled): ?>
          <p class="ad-empty">No test opens or closes in the next 7 days.</p>
        <?php else: ?>
          <ul class="ad-tests">
            <?php foreach ($scheduled as $p):
                $opens = !empty($p['opens_at']) && strtotime((string)$p['opens_at']) > time(); ?>
              <li>
                <span class="ad-tests-ico"><?= $icon('cal', 16) ?></span>
                <a href="<?= e(url('admin/pattern_edit.php?id=' . (int)$p['id'])) ?>"><?= e($p['name']) ?></a>
                <span class="ad-tests-when"><?= $opens ? 'Opens' : 'Closes' ?> <?= e(fmt_datetime($opens ? $p['opens_at'] : $p['closes_at'])) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($classesToday === null && $staffToday === null && !$seePatterns): ?>
        <p class="ad-empty">Nothing to show for today.</p>
      <?php endif; ?>
    </div>
  </section>

  <section class="ui-card">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Waiting for you</h2><p class="ui-card-desc">Press one to open it.</p></div>
    </div>
    <div class="ui-card-content">
      <?php if (!$work && !$fixes): ?>
        <div class="ad-clear"><span class="ad-clear-ico"><?= $icon('ok', 18) ?></span>All caught up. Nothing is waiting.</div>
      <?php endif; ?>
      <?php if ($work): ?>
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
      <?php if ($fixes): ?>
        <h3 class="ad-sub">To fix in the question bank</h3>
        <ul class="ad-fixes">
          <?php foreach ($fixes as [$text, $link]): ?>
            <li><span class="ad-fix-dot" aria-hidden="true">!</span><a href="<?= e($link) ?>"><?= e($text) ?></a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($small): ?>
        <details class="ad-small">
          <summary>Small things to know (<?= count($small) ?>)</summary>
          <ul>
            <?php foreach ($small as [$text, $link]): ?>
              <li><a href="<?= e($link) ?>"><?= e($text) ?></a></li>
            <?php endforeach; ?>
          </ul>
        </details>
      <?php endif; ?>
    </div>
  </section>
</div>

<div class="ad-row ad-row-2">
  <section class="ui-card">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Tests started</h2><p class="ui-card-desc">Each day of the last two weeks. Point at a bar to see its number.</p></div>
      <?php if ($seeAttempts): ?><a href="<?= e(url('admin/attempts.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm">All tests <?= $arrow ?></a><?php endif; ?>
    </div>
    <div class="ui-card-content">
      <?php if (array_sum($perDay) === 0): ?>
        <p class="ad-empty">No tests in the last two weeks.</p>
      <?php else: ?>
        <svg class="dash-chart" viewBox="0 0 <?= $plotX + $plotW + 6 ?> <?= $plotY + $plotH + 26 ?>" role="img"
             aria-label="Tests started on each of the last 14 days. The busiest day had <?= (int)$peak ?>.">
          <?php for ($g = 0; $g <= 4; $g++):
              $gy = $plotY + $plotH - ($plotH * $g / 4); ?>
            <line class="dash-grid-line" x1="<?= $plotX ?>" x2="<?= $plotX + $plotW ?>" y1="<?= round($gy, 1) ?>" y2="<?= round($gy, 1) ?>"></line>
            <text class="dash-axis" x="<?= $plotX - 8 ?>" y="<?= round($gy + 4, 1) ?>" text-anchor="end"><?= (int)($top * $g / 4) ?></text>
          <?php endfor; ?>
          <?php $i = 0;
          foreach ($perDay as $day => $n):
              $cx   = $plotX + $slot * $i + $slot / 2;
              $h    = $plotH * $n / $top;
              $x    = $cx - $barW / 2;
              $y    = $plotY + $plotH - $h;
              $r    = min(4, $h / 2);
              $base = $plotY + $plotH;
              $tip  = date('D j M', strtotime($day)) . ': ' . $n . ' test' . ($n === 1 ? '' : 's'); ?>
            <g class="dash-col" data-tip="<?= e($tip) ?>">
              <?php // The whole column is the hover target: a day with one test is a sliver a pointer cannot find. ?>
              <rect class="dash-hit" x="<?= round($cx - $slot / 2, 1) ?>" y="<?= $plotY ?>" width="<?= round($slot, 1) ?>" height="<?= $plotH ?>"></rect>
              <?php if ($n > 0): ?>
                <path class="dash-bar" d="M<?= round($x, 1) ?>,<?= $base ?> V<?= round($y + $r, 1) ?> Q<?= round($x, 1) ?>,<?= round($y, 1) ?> <?= round($x + $r, 1) ?>,<?= round($y, 1) ?> H<?= round($x + $barW - $r, 1) ?> Q<?= round($x + $barW, 1) ?>,<?= round($y, 1) ?> <?= round($x + $barW, 1) ?>,<?= round($y + $r, 1) ?> V<?= $base ?> Z"></path>
              <?php endif; ?>
              <title><?= e($tip) ?></title>
              <?php if ($i % 2 === 1 || $i === 13): ?>
                <text class="dash-axis" x="<?= round($cx, 1) ?>" y="<?= $base + 18 ?>" text-anchor="middle"><?= e($i === 13 ? 'Today' : date('j M', strtotime($day))) ?></text>
              <?php endif; ?>
            </g>
          <?php $i++;
          endforeach; ?>
        </svg>
        <details class="dash-table-view">
          <summary>Show these numbers as a table</summary>
          <table class="table">
            <thead><tr><th>Day</th><th class="num">Tests started</th></tr></thead>
            <tbody>
              <?php foreach (array_reverse($perDay, true) as $day => $n): ?>
                <tr><td><?= e(date('D j M Y', strtotime($day))) ?></td><td class="num"><?= (int)$n ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </details>
      <?php endif; ?>
    </div>
  </section>

  <?php if ($seeReports): ?>
  <section class="ui-card">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">How students scored</h2><p class="ui-card-desc">Tests finished in the last 30 days.</p></div>
      <a href="<?= e(url('admin/reports.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm">Reports <?= $arrow ?></a>
    </div>
    <div class="ui-card-content">
      <?php if ($bandTotal === 0): ?>
        <p class="ad-empty">No finished tests in the last 30 days.</p>
      <?php else:
        $bandMax = max(1, max(array_column($bandRows, 1))); ?>
        <ul class="dash-bars ad-bands">
          <?php foreach ($bandRows as [$label, $n]): ?>
            <li data-tip="<?= e($label . ': ' . $plural($n, 'test')) ?>">
              <span class="dash-bars-name"><?= e($label) ?></span>
              <span class="dash-bars-track"><?php if ($n > 0): ?><span class="dash-bars-fill" style="width: <?= round($n / $bandMax * 100, 1) ?>%;"></span><?php endif; ?></span>
              <strong class="dash-bars-num"><?= e($plural($n, 'test')) ?></strong>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php if ($mixTotal > 0):
          $parts = array_values(array_filter([
              ['Right',        (int)$mix['correct'], 'ok',     '✓'],
              ['Partly right', (int)$mix['partial'], 'warn',   '½'],
              ['Wrong',        (int)$mix['wrong'],   'danger', '✕'],
              ['Left blank',   (int)$mix['blank'],   'blank',  '–'],
          ], static fn(array $p): bool => $p[1] > 0)); ?>
          <h3 class="ad-sub">Their answers</h3>
          <div class="dash-stack" role="img" aria-label="<?= e(implode(', ', array_map(static fn(array $p): string => $p[0] . ' ' . round($p[1] / $mixTotal * 100) . '%', $parts))) ?>">
            <?php foreach ($parts as [$label, $n, $kind]): ?>
              <span class="dash-seg dash-seg-<?= e($kind) ?>" style="flex-grow: <?= (int)$n ?>;" data-tip="<?= e($label . ': ' . number_format($n) . ' answers') ?>"></span>
            <?php endforeach; ?>
          </div>
          <ul class="dash-legend">
            <?php foreach ($parts as [$label, $n, $kind, $mark]): ?>
              <li><span class="dash-key dash-seg-<?= e($kind) ?>" aria-hidden="true"><?= e($mark) ?></span><span><?= e($label) ?></span><strong><?= round($n / $mixTotal * 100) ?>%</strong></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>
</div>

<div class="ad-row ad-row-2">
  <?php if ($seeReports): ?>
  <div class="ad-stack">
  <section class="ui-card">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Top students this week</h2><p class="ui-card-desc">Best average score in the last 7 days.</p></div>
    </div>
    <div class="ui-card-content">
      <?php if (!$topStudents): ?>
        <p class="ad-empty">No student with an account finished a test this week.</p>
      <?php else: ?>
        <ol class="ad-top">
          <?php foreach ($topStudents as $k => $s):
              $name = (string)$s['name']; ?>
            <li>
              <span class="ad-rank<?= $k === 0 ? ' is-first' : '' ?>"><?= $k + 1 ?></span>
              <span class="ad-top-who">
                <?php if ($seeStudents): ?><a href="<?= e(url('admin/student_edit.php?id=' . (int)$s['student_id'])) ?>"><?= e($name) ?></a><?php else: ?><?= e($name) ?><?php endif; ?>
                <span><?= e($plural((int)$s['tests'], 'test')) ?></span>
              </span>
              <strong class="ad-top-pct"><?= round((float)$s['pct']) ?>%</strong>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </div>
  </section>

  <section class="ui-card">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Chapters students find hard</h2><p class="ui-card-desc">Share of answers that were right, last 30 days.</p></div>
    </div>
    <div class="ui-card-content">
      <?php if (!$weakChapters): ?>
        <p class="ad-empty">Not enough answers yet. A chapter shows here once five of its questions have been answered.</p>
      <?php else: ?>
        <ul class="dash-bars">
          <?php foreach ($weakChapters as $row):
              $right = (int)round((int)$row['correct'] / max(1, (int)$row['answered']) * 100); ?>
            <li data-tip="<?= e($row['name'] . ': ' . (int)$row['correct'] . ' right of ' . (int)$row['answered'] . ' answered') ?>">
              <span class="dash-bars-name"><?= e((Subject::many() && !empty($row['subject_name']) ? $row['subject_name'] . ': ' : '') . $row['name']) ?></span>
              <span class="dash-bars-track"><span class="dash-bars-fill" style="width: <?= $right ?>%;"></span></span>
              <strong class="dash-bars-num"><?= $right ?>%</strong>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </section>
  </div>
  <?php endif; ?>

  <section class="ui-card">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Recent activity</h2><p class="ui-card-desc">The latest from students.</p></div>
    </div>
    <div class="ui-card-content">
      <?php if (!$feed): ?>
        <p class="ad-empty">Nothing yet. Tests, new students and payments show here as they happen.</p>
      <?php else: ?>
        <ul class="ad-feed">
          <?php foreach ($feed as $f): ?>
            <li>
              <span class="ad-feed-ico"><?= $icon($f['icon'], 15) ?></span>
              <span class="ad-feed-text"><a href="<?= e($f['link']) ?>"><?= e($f['text']) ?></a><span><?= e(Notices::ago($f['at'])) ?></span></span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </section>
</div>

<?php if ($seeBank || $recentImports): ?>
<div class="ad-row ad-row-2">
  <?php if ($seeBank): ?>
  <section class="ui-card">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Question bank</h2><p class="ui-card-desc"><?= number_format($bankTotal) ?> questions, by level and kind.</p></div>
      <a href="<?= e(url('qbank/questions.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm">Questions <?= $arrow ?></a>
    </div>
    <div class="ui-card-content">
      <?php if ($bankTotal === 0): ?>
        <p class="ad-empty">The bank is empty. Add a chapter, then upload questions.</p>
      <?php else:
        $levels = [['Easy', (int)$bank['d_easy'], 1], ['Medium', (int)$bank['d_medium'], 2], ['Hard', (int)$bank['d_hard'], 3]]; ?>
        <div class="dash-stack" role="img" aria-label="<?= e(implode(', ', array_map(static fn(array $l): string => $l[0] . ' ' . round($l[1] / $bankTotal * 100) . '%', $levels))) ?>">
          <?php foreach ($levels as [$label, $n, $step]):
              if ($n === 0) continue; ?>
            <span class="dash-seg dash-seq-<?= (int)$step ?>" style="flex-grow: <?= (int)$n ?>;" data-tip="<?= e($label . ': ' . number_format($n) . ' questions') ?>"></span>
          <?php endforeach; ?>
        </div>
        <ul class="dash-legend">
          <?php foreach ($levels as [$label, $n, $step]): ?>
            <li><span class="dash-key dash-seq-<?= (int)$step ?>" aria-hidden="true"></span><span><?= e($label) ?></span><strong><?= round($n / $bankTotal * 100) ?>%</strong><span class="cell-sub"><?= number_format($n) ?></span></li>
          <?php endforeach; ?>
        </ul>
        <?php if ($bySubject): ?>
          <h3 class="ad-sub">By subject</h3>
          <div class="dash-types">
            <?php foreach ($bySubject as $sb): ?>
              <a href="<?= e(url('qbank/questions.php?subject_id=' . (int)$sb['id'])) ?>"><strong><?= number_format((int)$sb['question_count']) ?></strong><span><?= e($sb['name']) ?></span></a>
            <?php endforeach; ?>
          </div>
          <h3 class="ad-sub">By kind</h3>
        <?php endif; ?>
        <div class="dash-types">
          <?php foreach (QUESTION_TYPES as $key => $label): ?>
            <a href="<?= e(url('qbank/questions.php?type=' . $key)) ?>"><strong><?= number_format((int)($bank['t_' . $key] ?? 0)) ?></strong><span><?= e($label) ?></span></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($seeImports): ?>
  <section class="ui-card">
    <div class="ui-card-header">
      <div><h2 class="ui-card-title">Latest uploads</h2><p class="ui-card-desc">Questions added from Word, Excel or a PDF.</p></div>
      <a href="<?= e(url('qbank/bulk_upload.php')) ?>" class="ui-btn ui-btn-ghost ui-btn-sm">Upload <?= $arrow ?></a>
    </div>
    <div class="ui-card-content">
      <?php if (!$recentImports): ?>
        <p class="ad-empty">Nothing has been uploaded yet.</p>
      <?php else: ?>
        <ul class="ad-imports">
          <?php foreach ($recentImports as $b): ?>
            <li>
              <span class="ad-imports-what">
                <strong><?= e($b['chapter_name'] ?: 'Chapter deleted') ?></strong>
                <span title="<?= e($b['filename']) ?>"><?= e($b['filename']) ?></span>
                <span><?= e(fmt_datetime($b['created_at'])) ?></span>
              </span>
              <span class="ui-badge ui-badge-secondary"><?= number_format((int)$b['imported_count']) ?> added</span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="dash-tip" id="dash-tip" hidden></div>
<script>
// One small tooltip for every mark on the page that carries data-tip: text only, beside the pointer, inside the window.
(function () {
    var tip = document.getElementById('dash-tip');
    if (!tip) return;
    function place(ev) {
        var pad = 12, x = ev.clientX + pad, y = ev.clientY + pad, w = tip.offsetWidth, h = tip.offsetHeight;
        if (x + w > window.innerWidth - 8) x = ev.clientX - w - pad;
        if (y + h > window.innerHeight - 8) y = ev.clientY - h - pad;
        tip.style.left = Math.max(8, x) + 'px';
        tip.style.top = Math.max(8, y) + 'px';
    }
    document.querySelectorAll('[data-tip]').forEach(function (el) {
        el.addEventListener('mouseenter', function (ev) { tip.textContent = el.getAttribute('data-tip'); tip.hidden = false; place(ev); });
        el.addEventListener('mousemove', place);
        el.addEventListener('mouseleave', function () { tip.hidden = true; });
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
