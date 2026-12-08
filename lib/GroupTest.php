<?php

/**
 * Group tests (migration 030): one paper sat together at a set time.
 *
 * A student makes one, chooses the chapters and the time, and shares its
 * link; friends with an account join through it. Staff make one for chosen
 * institute students, check its questions first, and send it; each student
 * gets the link by email. Guests never take part: the reminders and the
 * standings need an account.
 *
 * The paper is picked when the test is made (group_test_questions), so it
 * is the same for everyone and staff can check it. No student sees a
 * question before starts_at: the pages show the title, the time and who is
 * in it, and Attempt::startGroup() is refused until then. Each member gets
 * the questions in their own order, and every paper ends at ends_at.
 *
 * Who may do what is decided here and nowhere else: may() for staff and
 * students, startBlock() before a paper starts.
 */

declare(strict_types=1);

final class GroupTest
{
    /** The most members of a test a student made (staff tests have no limit). */
    public const MAX_MEMBERS = 50;
    /** A student's test starts at least this long after it is made, so both reminders can go. */
    public const MIN_LEAD_MIN = 20;
    public const MAX_AHEAD_DAYS = 30;
    /** Paper lengths a student chooses from (within their practice limit). */
    public const COUNTS = [10, 20, 30, 45];
    public const LEVELS = ['mixed' => 'Mixed', 'easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'];
    /** Minutes before the start that a reminder goes out. */
    public const REMIND_AT = [30, 15];

    private const CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    // ---- reading ---------------------------------------------------------------------------

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM group_tests WHERE id = ?', [$id]);
    }

    public static function byCode(string $code): ?array
    {
        $code = strtolower(trim($code));
        return preg_match('/^[a-z0-9]{6,16}$/', $code) ? Db::one('SELECT * FROM group_tests WHERE code = ?', [$code]) : null;
    }

    /** The page a member opens: the link that is shared. */
    public static function path(array $g): string
    {
        return 'student/group.php?c=' . $g['code'];
    }

    /** draft | cancelled | waiting | live | over */
    public static function state(array $g, ?int $now = null): string
    {
        $now ??= time();
        if ($g['status'] === 'draft' || $g['status'] === 'cancelled') {
            return (string)$g['status'];
        }
        if ($now < strtotime((string)$g['starts_at'])) {
            return 'waiting';
        }
        return $now < strtotime((string)$g['ends_at']) ? 'live' : 'over';
    }

    /** Over, and the last answers in: the standings can be shown. */
    public static function finished(array $g): bool
    {
        return self::state($g) === 'over' && time() >= strtotime((string)$g['ends_at']) + Attempt::GRACE_SECONDS;
    }

    /** One member's row, or null. */
    public static function member(array $g, int $studentId): ?array
    {
        return Db::one('SELECT * FROM group_test_members WHERE group_test_id = ? AND student_id = ?', [(int)$g['id'], $studentId]);
    }

    /** Members with their names and, once they start, their papers. */
    /**
     * Whether the signed-in staff member may open this test. An admin kept
     * to some branches (lib/Branch.php): the staff tests they made, and the
     * students' own tests made by one of their students.
     */
    public static function staffMayOpen(array $g): bool
    {
        if (!Branch::limited()) {
            return true;
        }
        if ($g['made_by'] === 'staff') {
            return (int)($g['staff_id'] ?? 0) === (int)(Auth::user()['id'] ?? 0);
        }
        return Branch::allowsStudent((int)($g['owner_student_id'] ?? 0));
    }

    /** The staff list's limit to match staffMayOpen(): "" or " AND ..." on group_tests (alias). */
    public static function staffListSql(string $alias = 'g'): string
    {
        if (!Branch::limited()) {
            return '';
        }
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        return " AND (($a.made_by = 'staff' AND $a.staff_id = " . (int)(Auth::user()['id'] ?? 0) . ") OR ($a.made_by = 'student'" . Branch::andStudentIn("$a.owner_student_id") . '))';
    }

    public static function members(array $g): array
    {
        return Db::all(
            "SELECT m.*, s.name, s.email, s.roll_no, s.signup_source, s.account_type,
                    a.status AS attempt_status, a.score, a.max_score, a.correct_count, a.wrong_count, a.partial_count,
                    a.attempted_count, a.total_questions, a.started_at, a.submitted_at, a.deadline_at
               FROM group_test_members m
               JOIN students s ON s.id = m.student_id AND s.deleted_at IS NULL
               LEFT JOIN quiz_attempts a ON a.id = m.attempt_id
              WHERE m.group_test_id = ?
              ORDER BY FIELD(m.role, 'owner', 'invited', 'joined'), m.added_at, s.name",
            [(int)$g['id']]
        );
    }

    public static function memberCount(array $g): int
    {
        return (int)Db::value('SELECT COUNT(*) FROM group_test_members WHERE group_test_id = ?', [(int)$g['id']]);
    }

    /** The paper in order, as [question_id, section_id] pairs. */
    public static function paper(array $g): array
    {
        return array_map(
            static fn(array $r): array => ['question_id' => (int)$r['question_id'], 'section_id' => (int)$r['section_id']],
            Db::all('SELECT question_id, section_id FROM group_test_questions WHERE group_test_id = ? ORDER BY q_order', [(int)$g['id']])
        );
    }

    /** The pattern's sections, each with the number of questions this paper has in it. */
    public static function sections(array $g): array
    {
        $counts = [];
        foreach (self::paper($g) as $p) {
            $counts[$p['section_id']] = ($counts[$p['section_id']] ?? 0) + 1;
        }
        $out = [];
        foreach (Pattern::sections((int)$g['pattern_id']) as $s) {
            if (!empty($counts[(int)$s['id']])) {
                $out[] = ['question_count' => $counts[(int)$s['id']]] + $s;
            }
        }
        return $out;
    }

    /** "Electrostatics, Optics + 3 more", or "Every chapter". */
    public static function chapterLabel(array $g): string
    {
        $ids = Attempt::chapterList((string)($g['chapter_ids'] ?? ''));
        if (!$ids) {
            return 'Every chapter';
        }
        $names = array_column(Db::all('SELECT name FROM chapters WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY sort_order, name', $ids), 'name');
        return count($names) > 2 ? $names[0] . ', ' . $names[1] . ' + ' . (count($names) - 2) . ' more' : implode(', ', $names);
    }

    /** "Aarav S.": how one member is shown to the others. */
    public static function shortName(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $first = $parts[0] ?? 'Student';
        return count($parts) > 1 ? $first . ' ' . mb_strtoupper(mb_substr(end($parts), 0, 1)) . '.' : $first;
    }

    /**
     * A student's group tests: made, joined or invited to, newest first.
     * Drafts are staff-only and never listed here.
     */
    public static function forStudent(int $studentId, int $limit = 50): array
    {
        return Db::all(
            "SELECT g.*, m.role, m.attempt_id,
                    (SELECT COUNT(*) FROM group_test_members x WHERE x.group_test_id = g.id) AS members,
                    a.status AS attempt_status, a.score, a.max_score
               FROM group_test_members m
               JOIN group_tests g ON g.id = m.group_test_id AND g.status <> 'draft'
               LEFT JOIN quiz_attempts a ON a.id = m.attempt_id
              WHERE m.student_id = ?
              ORDER BY (g.ends_at > NOW()) DESC,
                       CASE WHEN g.ends_at > NOW() THEN g.starts_at END ASC,
                       g.starts_at DESC
              LIMIT " . max(1, $limit),
            [$studentId]
        );
    }

    /** Something waiting: a test of theirs live now, or starting within the hour. */
    public static function dueFor(int $studentId): bool
    {
        return (bool)Db::value(
            "SELECT 1 FROM group_test_members m JOIN group_tests g ON g.id = m.group_test_id
              WHERE m.student_id = ? AND g.status = 'scheduled'
                AND g.starts_at <= NOW() + INTERVAL 60 MINUTE AND g.ends_at > NOW()
                AND (m.attempt_id IS NULL OR EXISTS (SELECT 1 FROM quiz_attempts a WHERE a.id = m.attempt_id AND a.status = 'in_progress'))
              LIMIT 1",
            [$studentId]
        );
    }

    // ---- making one --------------------------------------------------------------------------

    /** Group tests a student made today (cancelled ones count). */
    public static function madeToday(int $studentId): int
    {
        return (int)Db::value('SELECT COUNT(*) FROM group_tests WHERE owner_student_id = ? AND created_at >= CURDATE()', [$studentId]);
    }

    /** Why this student may not make one now, or null. */
    public static function makeBlock(?array $who = null): ?string
    {
        $who ??= $_SESSION['student'] ?? [];
        $id = (int)($who['id'] ?? 0);
        if ($id <= 0) {
            return 'Group tests are for students with an account.';
        }
        $limit = Access::value('group_tests', $who);
        if ($limit !== null && self::madeToday($id) >= $limit) {
            return $limit === 0
                ? Access::why('Making group tests is', $who)
                : 'You have made today\'s ' . $limit . ' group test' . ($limit === 1 ? '' : 's') . '. You can still join your friends\' tests.';
        }
        return null;
    }

    /** The chapters an exam offers for a group test: [id => name]. */
    /** The same chapters with their subject, in subject order, for the lists that put them under it (1.98.0). */
    public static function chapterRows(string $exam): array
    {
        $params = [];
        return Db::all('SELECT c.id, c.name, c.subject_id, s.name AS subject_name FROM chapters c LEFT JOIN subjects s ON s.id = c.subject_id
                         WHERE c.is_visible = 1 AND ' . ExamBank::sqlIn($exam, 'c.category', $params)
            . ' AND EXISTS (SELECT 1 FROM questions q WHERE q.chapter_id = c.id AND q.is_active = 1)
                ORDER BY COALESCE(s.sort_order, 9999), s.name, c.sort_order, c.name', $params);
    }

    public static function chapters(string $exam): array
    {
        $params = [];
        $rows = Db::all('SELECT c.id, c.name FROM chapters c WHERE c.is_visible = 1 AND ' . ExamBank::sqlIn($exam, 'c.category', $params)
            . ' AND EXISTS (SELECT 1 FROM questions q WHERE q.chapter_id = c.id AND q.is_active = 1) ORDER BY c.sort_order, c.name', $params);
        return array_column($rows, 'name', 'id');
    }

    /**
     * Make a group test from a form. A student's ($owner) is scheduled at
     * once; staff's ($staffId) starts as a draft until it is sent.
     *
     * @return array the new group_tests row
     * @throws RuntimeException with a message for the person
     */
    public static function create(array $in, ?int $owner, ?int $staffId = null): array
    {
        $isStaff = $staffId !== null;
        if (!$isStaff) {
            $block = self::makeBlock(['id' => $owner]);
            if ($block !== null) {
                throw new RuntimeException($block);
            }
        }
        $d = self::clean($in, $isStaff, $owner);

        // The paper is picked now: the same for every member, and it can be checked.
        $pattern = Pattern::resolvePracticePattern($d['category']) ?? Pattern::byCode(Pattern::PRACTICE_CODE);
        if (!$pattern) {
            throw new RuntimeException('Practice is not set up yet, so a group test cannot be made.');
        }
        $picked = Attempt::pickPaper((int)$pattern['id'], $d['chapters'], $d['category'], $d['level'] === 'mixed' ? 'mixed' : $d['level'], $d['count']);
        if (!$picked) {
            throw new RuntimeException('There are no questions for that choice yet. Choose other chapters or another level.');
        }
        $minutes = $d['minutes'] ?? Attempt::minutesFor($pattern, Pattern::sections((int)$pattern['id']), count($picked));
        $starts = $d['starts'];

        Db::begin();
        try {
            $id = Db::insert('group_tests', [
                'code'             => self::newCode(),
                'title'            => $d['title'],
                'made_by'          => $isStaff ? 'staff' : 'student',
                'owner_student_id' => $isStaff ? null : $owner,
                'staff_id'         => $staffId,
                'category'         => $d['category'],
                'pattern_id'       => (int)$pattern['id'],
                'chapter_ids'      => $d['chapters'] ? implode(',', $d['chapters']) : null,
                'level'            => $d['level'],
                'question_count'   => count($picked),
                'starts_at'        => date('Y-m-d H:i:s', $starts),
                'duration_min'     => $minutes,
                'ends_at'          => date('Y-m-d H:i:s', $starts + $minutes * 60),
                'status'           => $isStaff ? 'draft' : 'scheduled',
            ]);
            foreach ($picked as $i => $p) {
                Db::insert('group_test_questions', ['group_test_id' => $id, 'question_id' => $p['question_id'], 'section_id' => $p['section_id'], 'q_order' => $i]);
            }
            if (!$isStaff) {
                Db::insert('group_test_members', ['group_test_id' => $id, 'student_id' => $owner, 'role' => 'owner']);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        return self::find($id);
    }

    /**
     * The form, checked. Chapters must be visible ones the exam offers;
     * none ticked is every chapter.
     */
    private static function clean(array $in, bool $isStaff, ?int $owner): array
    {
        $title = trim(preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')) ?? '');
        if (mb_strlen($title) < 3 || mb_strlen($title) > 120) {
            throw new RuntimeException('Give the test a name of 3 to 120 characters.');
        }
        $category = (string)($in['category'] ?? '');
        if (!in_array($category, Exams::offered(), true)) {
            throw new RuntimeException('Choose an exam.');
        }
        $offered = self::chapters($category);
        $chapters = array_values(array_filter(Attempt::chapterList($in['chapters'] ?? []), static fn(int $id): bool => isset($offered[$id])));
        $level = (string)($in['level'] ?? 'mixed');
        if (!isset(self::LEVELS[$level])) {
            throw new RuntimeException('Choose a level.');
        }
        $count = (int)($in['count'] ?? 0);
        if ($isStaff) {
            if ($count < 5 || $count > 90) {
                throw new RuntimeException('A paper has 5 to 90 questions.');
            }
        } else {
            $max = Access::value('max_questions', ['id' => $owner]);
            if (!in_array($count, self::COUNTS, true) || ($max !== null && $count > max(1, $max))) {
                throw new RuntimeException('Choose how many questions' . ($max !== null ? ' (up to ' . $max . ' on your account)' : '') . '.');
            }
        }
        $starts = self::parseTime((string)($in['starts'] ?? ''));
        $earliest = time() + ($isStaff ? 5 : self::MIN_LEAD_MIN) * 60;
        if ($starts === null) {
            throw new RuntimeException('Choose the date and time the test starts.');
        }
        if ($starts < $earliest - 60) {
            throw new RuntimeException($isStaff
                ? 'Choose a start at least 5 minutes from now.'
                : 'Choose a start at least ' . self::MIN_LEAD_MIN . ' minutes from now, so everyone gets the reminders.');
        }
        if ($starts > time() + self::MAX_AHEAD_DAYS * 86400) {
            throw new RuntimeException('Choose a start within the next ' . self::MAX_AHEAD_DAYS . ' days.');
        }
        $minutes = null;
        if ($isStaff && trim((string)($in['minutes'] ?? '')) !== '') {
            $minutes = (int)$in['minutes'];
            if ($minutes < 5 || $minutes > 240) {
                throw new RuntimeException('The time allowed is 5 to 240 minutes, or leave it empty to set it from the questions.');
            }
        }
        return ['title' => $title, 'category' => $category, 'chapters' => $chapters, 'level' => $level,
                'count' => $count, 'starts' => $starts, 'minutes' => $minutes];
    }

    /** A datetime-local value ("2026-11-20T18:30"), on the site's clock. */
    public static function parseTime(string $v): ?int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/', trim($v), $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return null;
        }
        $t = mktime((int)$m[4], (int)$m[5], 0, (int)$m[2], (int)$m[3], (int)$m[1]);
        return $t === false ? null : $t;
    }

    private static function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (Db::value('SELECT 1 FROM group_tests WHERE code = ?', [$code]));
        return $code;
    }

    // ---- members -------------------------------------------------------------------------------

    /** Why this student may not join, or null. */
    public static function joinBlock(array $g, int $studentId): ?string
    {
        if (self::member($g, $studentId)) {
            return null;
        }
        $state = self::state($g);
        if ($state === 'cancelled') {
            return 'This group test was cancelled.';
        }
        if ($state === 'draft' || $g['made_by'] === 'staff') {
            return 'This test is for the students the institute invited.';
        }
        if ($state === 'over') {
            return 'This group test has ended.';
        }
        if (self::memberCount($g) >= self::MAX_MEMBERS) {
            return 'This group is full (' . self::MAX_MEMBERS . ' students).';
        }
        return null;
    }

    /** @throws RuntimeException */
    public static function join(array $g, int $studentId): void
    {
        $why = self::joinBlock($g, $studentId);
        if ($why !== null) {
            throw new RuntimeException($why);
        }
        Db::run("INSERT IGNORE INTO group_test_members (group_test_id, student_id, role) VALUES (?, ?, 'joined')", [(int)$g['id'], $studentId]);
    }

    /** A member who joined through the link may leave before the start. */
    public static function leave(array $g, int $studentId): void
    {
        $m = self::member($g, $studentId);
        if (!$m || $m['role'] !== 'joined' || self::state($g) !== 'waiting') {
            throw new RuntimeException('You can leave only before the test starts.');
        }
        Db::run('DELETE FROM group_test_members WHERE group_test_id = ? AND student_id = ?', [(int)$g['id'], $studentId]);
    }

    /** The student who made it, or staff, may cancel it before it starts. */
    public static function cancel(array $g): void
    {
        if (!in_array(self::state($g), ['waiting', 'draft'], true)) {
            throw new RuntimeException('A test can be cancelled only before it starts.');
        }
        Db::update('group_tests', ['status' => 'cancelled'], 'id = ?', [(int)$g['id']]);
    }

    // ---- sitting it ----------------------------------------------------------------------------

    /**
     * Why this student may not start their paper now, or null. A member
     * whose paper is already running is sent back to it by the page.
     */
    public static function startBlock(array $g, ?int $studentId): ?string
    {
        if (!Features::on('group_tests')) {
            return 'Group tests are not available.';
        }
        if ($studentId === null) {
            return 'Group tests are for students with an account.';
        }
        $m = self::member($g, $studentId);
        if (!$m) {
            return 'Join this group test first.';
        }
        $state = self::state($g);
        if ($state === 'waiting') {
            return 'The test starts at ' . date('g:i a', strtotime((string)$g['starts_at'])) . ' on ' . date('j M', strtotime((string)$g['starts_at'])) . '. The questions open then.';
        }
        if ($state !== 'live') {
            return $state === 'over' ? 'This group test has ended.' : 'This group test is not open.';
        }
        if (!empty($m['attempt_id'])) {
            return 'You have already started this test.';
        }
        return Access::startBlock('group', [], (string)$g['category'], 'test', ['id' => $studentId]);
    }

    /** Start this member's paper, once. @return int attempt id */
    public static function start(array $g, array $student, ?string $ui): int
    {
        $sid = (int)($student['id'] ?? 0);
        $why = self::startBlock($g, $sid ?: null);
        if ($why !== null) {
            throw new RuntimeException($why);
        }
        $attemptId = Attempt::startGroup($student, $g, self::paper($g), $ui);
        // A second start racing this one finds the paper already claimed.
        $claimed = Db::run('UPDATE group_test_members SET attempt_id = ? WHERE group_test_id = ? AND student_id = ? AND attempt_id IS NULL',
            [$attemptId, (int)$g['id'], $sid])->rowCount();
        if ($claimed === 0) {
            Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$attemptId]);
            throw new RuntimeException('You have already started this test.');
        }
        return $attemptId;
    }

    /**
     * Who did how well, once the test is over: best score first, then the
     * quicker. Papers still open past the end are closed first.
     */
    public static function standings(array $g): array
    {
        foreach (Db::all("SELECT a.id FROM group_test_members m JOIN quiz_attempts a ON a.id = m.attempt_id
                           WHERE m.group_test_id = ? AND a.status = 'in_progress' AND a.deadline_at < NOW() - INTERVAL ? SECOND",
                     [(int)$g['id'], Attempt::GRACE_SECONDS]) as $r) {
            try {
                Attempt::submit((int)$r['id'], true);
            } catch (Throwable $e) {
                error_log('group test close, attempt ' . $r['id'] . ': ' . $e->getMessage());
            }
        }
        $rows = [];
        foreach (self::members($g) as $m) {
            $sat = !empty($m['attempt_id']) && $m['attempt_status'] !== null && $m['attempt_status'] !== 'in_progress';
            $taken = $sat ? max(0, min(strtotime((string)$m['submitted_at']), strtotime((string)$m['deadline_at'])) - strtotime((string)$m['started_at'])) : null;
            $rows[] = $m + ['sat' => $sat, 'taken' => $taken];
        }
        usort($rows, static function (array $a, array $b): int {
            if ($a['sat'] !== $b['sat']) {
                return $a['sat'] ? -1 : 1;
            }
            return [(float)$b['score'], (int)$a['taken']] <=> [(float)$a['score'], (int)$b['taken']];
        });
        $rank = 0;
        $prev = null;
        foreach ($rows as $i => &$r) {
            if ($r['sat']) {
                $key = (float)$r['score'];
                $rank = $prev === $key ? $rank : $i + 1;
                $prev = $key;
                $r['rank'] = $rank;
            } else {
                $r['rank'] = null;
            }
        }
        unset($r);
        return $rows;
    }

    // ---- staff ---------------------------------------------------------------------------------

    /** Institute students who may be invited, with their batch. */
    public static function invitable(?int $batchId = null, string $q = ''): array
    {
        // An admin kept to some branches invites only their own students (lib/Branch.php).
        $sql = 'SELECT s.id, s.name, s.roll_no, s.email, s.batch_id, b.name AS batch_name
                  FROM students s LEFT JOIN batches b ON b.id = s.batch_id
                 WHERE s.is_active = 1 AND s.deleted_at IS NULL AND ' . Student::typeSql(Student::TYPE_STUDENT, 's') . Branch::andIn('s');
        $params = [];
        if ($batchId) {
            $sql .= ' AND ' . Batch::memberSql('s');
            $params[] = $batchId;
        }
        if ($q !== '') {
            $sql .= ' AND (s.name LIKE ? OR s.roll_no LIKE ?)';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        }
        return Db::all($sql . ' ORDER BY s.name LIMIT 2000', $params);
    }

    /**
     * Staff set who is invited. Only institute students; anyone already
     * started is kept. New invitees of a sent test get the email.
     *
     * @param int[] $studentIds
     * @return int how many are invited now
     */
    public static function setInvited(array $g, array $studentIds): int
    {
        if (!in_array(self::state($g), ['draft', 'waiting'], true)) {
            throw new RuntimeException('Who is invited can be changed only before the test starts.');
        }
        $ok = $studentIds ? array_map('intval', array_column(Db::all(
            'SELECT s.id FROM students s WHERE s.id IN (' . implode(',', array_fill(0, count($studentIds), '?')) . ')
               AND s.is_active = 1 AND s.deleted_at IS NULL AND ' . Student::typeSql(Student::TYPE_STUDENT, 's') . Branch::andIn('s'),
            array_map('intval', $studentIds)), 'id')) : [];
        $now = array_map('intval', array_column(Db::all("SELECT student_id FROM group_test_members WHERE group_test_id = ? AND role = 'invited'", [(int)$g['id']]), 'student_id'));
        foreach (array_diff($now, $ok) as $gone) {
            Db::run("DELETE FROM group_test_members WHERE group_test_id = ? AND student_id = ? AND role = 'invited' AND attempt_id IS NULL", [(int)$g['id'], $gone]);
        }
        foreach (array_diff($ok, $now) as $new) {
            Db::run("INSERT IGNORE INTO group_test_members (group_test_id, student_id, role) VALUES (?, ?, 'invited')", [(int)$g['id'], $new]);
        }
        if ($g['status'] === 'scheduled') {
            self::queueInvites($g);
        }
        return (int)Db::value("SELECT COUNT(*) FROM group_test_members WHERE group_test_id = ? AND role = 'invited'", [(int)$g['id']]);
    }

    /** Staff change the name, time or length before the start; the invited hear of a new time. */
    public static function updateDetails(array $g, array $in): array
    {
        if (!in_array(self::state($g), ['draft', 'waiting'], true)) {
            throw new RuntimeException('A test can be changed only before it starts.');
        }
        $title = trim(preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')) ?? '');
        if (mb_strlen($title) < 3 || mb_strlen($title) > 120) {
            throw new RuntimeException('Give the test a name of 3 to 120 characters.');
        }
        $starts = self::parseTime((string)($in['starts'] ?? ''));
        if ($starts === null || $starts < time() + 4 * 60 || $starts > time() + self::MAX_AHEAD_DAYS * 86400) {
            throw new RuntimeException('Choose a start at least 5 minutes from now and within ' . self::MAX_AHEAD_DAYS . ' days.');
        }
        $minutes = (int)($in['minutes'] ?? 0);
        if ($minutes < 5 || $minutes > 240) {
            throw new RuntimeException('The time allowed is 5 to 240 minutes.');
        }
        Db::update('group_tests', ['title' => $title, 'starts_at' => date('Y-m-d H:i:s', $starts), 'duration_min' => $minutes,
            'ends_at' => date('Y-m-d H:i:s', $starts + $minutes * 60)], 'id = ?', [(int)$g['id']]);
        $g = self::find((int)$g['id']);
        if ($g['status'] === 'scheduled') {
            self::queueInvites($g);
        }
        return $g;
    }

    /** Send a staff draft: it is scheduled, and every invited student is emailed. */
    public static function send(array $g): int
    {
        if ($g['status'] !== 'draft') {
            throw new RuntimeException('This test has already been sent.');
        }
        if (strtotime((string)$g['starts_at']) <= time()) {
            throw new RuntimeException('Its start time has passed. Choose a new time first.');
        }
        if (!Db::value("SELECT 1 FROM group_test_members WHERE group_test_id = ? AND role = 'invited' LIMIT 1", [(int)$g['id']])) {
            throw new RuntimeException('Invite at least one student first.');
        }
        Db::update('group_tests', ['status' => 'scheduled'], 'id = ?', [(int)$g['id']]);
        return self::queueInvites(self::find((int)$g['id']));
    }

    /**
     * Swap one question for another of the same chapter, kind and level
     * (any level when the chapter has no other), before the start.
     * A passage question is not swapped: its passage-mates would be left.
     *
     * @return int the new question id
     */
    public static function swap(array $g, int $questionId): int
    {
        if (!in_array(self::state($g), ['draft', 'waiting'], true)) {
            throw new RuntimeException('Questions can be changed only before the test starts.');
        }
        $row = Db::one('SELECT gq.q_order, gq.section_id, q.chapter_id, q.question_type, q.difficulty, q.passage_id
                          FROM group_test_questions gq JOIN questions q ON q.id = gq.question_id
                         WHERE gq.group_test_id = ? AND gq.question_id = ?', [(int)$g['id'], $questionId]);
        if (!$row) {
            throw new RuntimeException('That question is not in this test.');
        }
        if ($row['question_type'] === 'passage') {
            throw new RuntimeException('A passage question cannot be swapped on its own.');
        }
        $find = static function (bool $sameLevel) use ($g, $row): ?int {
            $sql = 'SELECT q.id FROM questions q JOIN chapters c ON c.id = q.chapter_id
                     WHERE q.is_active = 1' . Question::verifiedSql('q') . ' AND c.is_visible = 1 AND q.chapter_id = ? AND q.question_type = ?
                       AND q.id NOT IN (SELECT question_id FROM group_test_questions WHERE group_test_id = ?)';
            $params = [(int)$row['chapter_id'], $row['question_type'], (int)$g['id']];
            if ($sameLevel) {
                $sql .= ' AND q.difficulty = ?';
                $params[] = $row['difficulty'];
            }
            $id = Db::value($sql . ' ORDER BY RAND() LIMIT 1', $params);
            return $id ? (int)$id : null;
        };
        $new = $find(true) ?? $find(false);
        if ($new === null) {
            throw new RuntimeException('This chapter has no other question of that kind to use.');
        }
        Db::run('UPDATE group_test_questions SET question_id = ? WHERE group_test_id = ? AND question_id = ?', [$new, (int)$g['id'], $questionId]);
        return $new;
    }

    /** Staff's full view of the paper, answers included. Never for a student page. */
    public static function paperForStaff(array $g): array
    {
        return Db::all(
            'SELECT gq.q_order, q.*, c.name AS chapter_name, s.name AS section_name
               FROM group_test_questions gq
               JOIN questions q ON q.id = gq.question_id
               LEFT JOIN chapters c ON c.id = q.chapter_id
               LEFT JOIN exam_sections s ON s.id = gq.section_id
              WHERE gq.group_test_id = ?
              ORDER BY gq.q_order',
            [(int)$g['id']]
        );
    }

    // ---- email ---------------------------------------------------------------------------------

    /** "Fri 20 Nov, 6:30 pm" */
    public static function when(string $datetime): string
    {
        return date('D j M, g:i a', strtotime($datetime));
    }

    /**
     * The invitation, to every invited student with an email who has not
     * had one for this time. A new time is new news (the ref carries it).
     */
    public static function queueInvites(array $g): int
    {
        if ($g['status'] !== 'scheduled' || !Notify::canLink()) {
            return 0;
        }
        $n = 0;
        $stamp = date('YmdHi', strtotime((string)$g['starts_at']));
        foreach (Db::all("SELECT s.name, s.email FROM group_test_members m JOIN students s ON s.id = m.student_id
                           WHERE m.group_test_id = ? AND m.role = 'invited' AND s.is_active = 1 AND s.deleted_at IS NULL
                             AND s.email IS NOT NULL AND s.email <> ''", [(int)$g['id']]) as $s) {
            if (Notify::queue((string)$s['email'], 'group_invite', 'Group test: ' . $g['title'] . ', ' . self::when((string)$g['starts_at']), [
                'Hello ' . $s['name'] . ',',
                'Your institute has set a group test for you: "' . $g['title'] . '".',
                'It starts at ' . self::when((string)$g['starts_at']) . ' and ends at ' . date('g:i a', strtotime((string)$g['ends_at'])) . ': '
                    . (int)$g['question_count'] . ' questions, ' . (int)$g['duration_min'] . ' minutes. Everyone gets the same questions, each in their own order.',
                'Open the link a minute early and sign in. The questions appear at the start time, not before. You will get a reminder 30 and 15 minutes before.',
            ], ['Open the test', Notify::siteUrl(self::path($g))], 'group:' . (int)$g['id'] . ':invite:' . $stamp)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Reminders for tests starting within half an hour: one at about 30
     * minutes and one at about 15, to every member with an email. Run by
     * cron/mail.php every five minutes; each reminder goes once.
     *
     * @return int emails queued
     */
    public static function queueReminders(): int
    {
        if (!Features::on('group_tests')) {
            return 0;
        }
        $n = 0;
        $groups = Db::all("SELECT * FROM group_tests WHERE status = 'scheduled' AND starts_at > NOW() AND starts_at <= NOW() + INTERVAL ? MINUTE",
            [max(self::REMIND_AT)]);
        foreach ($groups as $g) {
            $left = max(1, (int)ceil((strtotime((string)$g['starts_at']) - time()) / 60));
            // The latest reminder whose time has come: 15 once within 15 minutes, else 30.
            $at = max(self::REMIND_AT);
            foreach (self::REMIND_AT as $mark) {
                if ($left <= $mark) {
                    $at = min($at, $mark);
                }
            }
            $stamp = date('YmdHi', strtotime((string)$g['starts_at']));
            foreach (Db::all('SELECT s.name, s.email FROM group_test_members m JOIN students s ON s.id = m.student_id
                               WHERE m.group_test_id = ? AND s.is_active = 1 AND s.deleted_at IS NULL
                                 AND s.email IS NOT NULL AND s.email <> \'\'', [(int)$g['id']]) as $s) {
                if (Notify::queue((string)$s['email'], 'group_reminder', 'Starts in ' . $left . ' minutes: ' . $g['title'], [
                    'Hello ' . $s['name'] . ',',
                    'Your group test "' . $g['title'] . '" starts at ' . date('g:i a', strtotime((string)$g['starts_at'])) . ', in ' . $left . ' minutes.',
                    (int)$g['question_count'] . ' questions, ' . (int)$g['duration_min'] . ' minutes. It ends for everyone at '
                        . date('g:i a', strtotime((string)$g['ends_at'])) . ', so starting late leaves less time.',
                ], ['Open the test', Notify::siteUrl(self::path($g))], 'group:' . (int)$g['id'] . ':r' . $at . ':' . $stamp)) {
                    $n++;
                }
            }
        }
        return $n;
    }
}
