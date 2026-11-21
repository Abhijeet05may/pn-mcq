<?php

/**
 * Offline tests (Phase 4, migration 058): a test sat on paper in the
 * classroom, whose marks staff type in. The only reader and writer of
 * offline_tests and offline_marks.
 *
 * Who may do what is decided here and nowhere else (mayManage(), mayEdit()):
 * - a teacher makes a test only for a batch they are on duty in;
 * - any teacher on duty in the batch types marks and publishes (a second
 *   subject teacher, a substitute); only who made it, or an admin, changes
 *   its details or deletes it, and only before it is published;
 * - an admin manages any batch's tests, kept to their branches;
 * - a student and their parents see a test only once it is published, and
 *   only while results are shown to students at all.
 *
 * Marks are kept when an account is erased (as a class test's are); the
 * remark, which is words about the student, is not.
 */

declare(strict_types=1);

final class OfflineTest
{
    /** Students' rows a CSV may hold at once. */
    public const CSV_ROWS = 500;
    /** What a CSV cell says for a student who was absent. */
    public const ABSENT_WORDS = ['ab', 'abs', 'absent', 'a'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'offline_marks'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ---- who may -------------------------------------------------------------------------

    /** Type marks and publish: a teacher on duty in the batch, or an admin of its branch. */
    public static function mayManage(array $staff, array $t): bool
    {
        $role = (string)($staff['role'] ?? '');
        if ($role === ROLE_TEACHER) {
            return Teacher::hasBatch((int)$staff['id'], (int)$t['batch_id']);
        }
        return in_array($role, [ROLE_ADMIN, ROLE_SUPER], true)
            && Branch::allows($t['branch_id'] !== null ? (int)$t['branch_id'] : null);
    }

    /** Change the details or delete: who made it, or an admin; never once published. */
    public static function mayEdit(array $staff, array $t): bool
    {
        if (!self::mayManage($staff, $t) || $t['results_at'] !== null) {
            return false;
        }
        return (string)($staff['role'] ?? '') !== ROLE_TEACHER || (int)$t['created_by_id'] === (int)$staff['id'];
    }

    // ---- making a test --------------------------------------------------------------------

    /** $in: batch_id, subject_id, title, held_on (Y-m-d), max_marks, note. */
    public static function create(array $staff, array $in): int
    {
        $batchId = (int)($in['batch_id'] ?? 0);
        $batch = Batch::find($batchId);
        $role = (string)($staff['role'] ?? '');
        $ok = $batch && ($role === ROLE_TEACHER
            ? Teacher::hasBatch((int)$staff['id'], $batchId)
            : in_array($role, [ROLE_ADMIN, ROLE_SUPER], true) && Branch::allows($batch['branch_id'] !== null ? (int)$batch['branch_id'] : null));
        if (!$ok) {
            throw new InvalidArgumentException('Choose one of your batches.');
        }
        $row = self::fields($staff, $batchId, $in) + ['batch_id' => $batchId, 'created_by_id' => (int)$staff['id']];
        return Db::insert('offline_tests', $row);
    }

    public static function update(array $staff, int $id, array $in): void
    {
        $t = self::find($id);
        if (!$t || !self::mayEdit($staff, $t)) {
            throw new InvalidArgumentException('That test is not yours to change, or its results are out.');
        }
        $row = self::fields($staff, (int)$t['batch_id'], $in);
        $top = (float)Db::value('SELECT COALESCE(MAX(marks), 0) FROM offline_marks WHERE test_id = ?', [$id]);
        if ($top > (float)$row['max_marks']) {
            throw new InvalidArgumentException('A student already has ' . self::num($top) . ' marks; "out of" cannot be less.');
        }
        Db::update('offline_tests', $row, 'id = ?', [$id]);
    }

    public static function delete(array $staff, int $id): void
    {
        $t = self::find($id);
        if (!$t || !self::mayEdit($staff, $t)) {
            throw new InvalidArgumentException('That test is not yours to delete, or its results are out.');
        }
        Db::run('DELETE FROM offline_tests WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed> the columns a form sets */
    private static function fields(array $staff, int $batchId, array $in): array
    {
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 160) {
            throw new InvalidArgumentException('Give the test a title of up to 160 characters.');
        }
        $day = DateTime::createFromFormat('!Y-m-d', (string)($in['held_on'] ?? ''));
        if (!$day || $day->format('Y-m-d') !== (string)$in['held_on']) {
            throw new InvalidArgumentException('Choose the day the test was held.');
        }
        if ($day > new DateTime('tomorrow')) {
            throw new InvalidArgumentException('The day it was held cannot be in the future.');
        }
        $max = trim((string)($in['max_marks'] ?? ''));
        if (!is_numeric($max) || (float)$max <= 0 || (float)$max > 10000) {
            throw new InvalidArgumentException('Out of: a number from 1 to 10000.');
        }
        $subject = (int)($in['subject_id'] ?? 0);
        if ($subject > 0) {
            $mine = (string)($staff['role'] ?? '') === ROLE_TEACHER ? Teacher::subjects((int)$staff['id'], $batchId) : null;
            if (($mine !== null && !in_array($subject, $mine, true)) || !Db::value('SELECT 1 FROM subjects WHERE id = ?', [$subject])) {
                throw new InvalidArgumentException('Choose a subject you teach in that batch.');
            }
        }
        return [
            'title' => $title,
            'subject_id' => $subject > 0 ? $subject : null,
            'held_on' => $day->format('Y-m-d'),
            'max_marks' => round((float)$max, 2),
            'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 2000) ?: null,
        ];
    }

    // ---- reading (staff) -------------------------------------------------------------------

    public static function find(int $id): ?array
    {
        return Db::one(
            'SELECT t.*, b.name AS batch_name, b.branch_id, sj.name AS subject_name, au.display_name AS teacher_name, pb.display_name AS published_by
               FROM offline_tests t JOIN batches b ON b.id = t.batch_id
               LEFT JOIN subjects sj ON sj.id = t.subject_id
               LEFT JOIN admin_users au ON au.id = t.created_by_id
               LEFT JOIN admin_users pb ON pb.id = t.results_by
              WHERE t.id = ?', [$id]) ?: null;
    }

    /** A test this staff member may open, else null. */
    public static function forStaff(array $staff, int $id): ?array
    {
        $t = self::find($id);
        return $t && self::mayManage($staff, $t) ? $t : null;
    }

    private const COUNTS = '(SELECT COUNT(*) FROM student_batches sb JOIN students s ON s.id = sb.student_id
                               WHERE sb.batch_id = t.batch_id AND sb.left_at IS NULL AND s.deleted_at IS NULL) AS students,
                            (SELECT COUNT(*) FROM offline_marks m WHERE m.test_id = t.id) AS entered,
                            (SELECT AVG(m.marks) FROM offline_marks m WHERE m.test_id = t.id AND m.absent = 0) AS average';

    /** The tests of the teacher's batches, newest first. */
    public static function listForTeacher(int $tid, int $limit = 200): array
    {
        $ids = Teacher::batchIds($tid);
        if (!$ids) {
            return [];
        }
        return Db::all(
            'SELECT t.*, b.name AS batch_name, sj.name AS subject_name, au.display_name AS teacher_name, ' . self::COUNTS . '
               FROM offline_tests t JOIN batches b ON b.id = t.batch_id
               LEFT JOIN subjects sj ON sj.id = t.subject_id
               LEFT JOIN admin_users au ON au.id = t.created_by_id
              WHERE t.batch_id IN (' . implode(',', $ids) . ')
              ORDER BY t.held_on DESC, t.id DESC LIMIT ' . max(1, $limit));
    }

    /** Every batch's tests, for the admin (kept to their branches). */
    public static function listForAdmin(int $batchId = 0, int $limit = 300): array
    {
        $params = [];
        $where = '1=1' . Branch::andIn('b');
        if ($batchId > 0) {
            $where .= ' AND t.batch_id = ?';
            $params[] = $batchId;
        }
        return Db::all(
            'SELECT t.*, b.name AS batch_name, sj.name AS subject_name, au.display_name AS teacher_name, ' . self::COUNTS . "
               FROM offline_tests t JOIN batches b ON b.id = t.batch_id
               LEFT JOIN subjects sj ON sj.id = t.subject_id
               LEFT JOIN admin_users au ON au.id = t.created_by_id
              WHERE $where
              ORDER BY t.held_on DESC, t.id DESC LIMIT " . max(1, $limit), $params);
    }

    /**
     * The batch's students now, and anyone who left it but already has
     * marks, each with their marks (or nothing). Name and roll number only
     * (decision F8): a teacher sees no mobile or email.
     */
    public static function roster(array $t): array
    {
        return Db::all(
            'SELECT s.id AS student_id, s.name, s.roll_no, m.marks, m.absent, m.remark, m.entered_at, au.display_name AS entered_by,
                    (sb.student_id IS NULL) AS left_batch
               FROM students s
               LEFT JOIN student_batches sb ON sb.student_id = s.id AND sb.batch_id = ? AND sb.left_at IS NULL
               LEFT JOIN offline_marks m ON m.test_id = ? AND m.student_id = s.id
               LEFT JOIN admin_users au ON au.id = m.entered_by_id
              WHERE s.deleted_at IS NULL AND (sb.student_id IS NOT NULL OR m.id IS NOT NULL)
              ORDER BY s.name, s.roll_no',
            [(int)$t['batch_id'], (int)$t['id']]);
    }

    /** Entered, absent, average, highest and lowest of one test. */
    public static function stats(int $id): array
    {
        $r = Db::one('SELECT COUNT(*) AS entered, COALESCE(SUM(absent), 0) AS absent, AVG(CASE WHEN absent = 0 THEN marks END) AS average,
                             MAX(CASE WHEN absent = 0 THEN marks END) AS top, MIN(CASE WHEN absent = 0 THEN marks END) AS bottom
                        FROM offline_marks WHERE test_id = ?', [$id]);
        return ['entered' => (int)$r['entered'], 'absent' => (int)$r['absent'],
            'average' => $r['average'] !== null ? (float)$r['average'] : null,
            'top' => $r['top'] !== null ? (float)$r['top'] : null, 'bottom' => $r['bottom'] !== null ? (float)$r['bottom'] : null];
    }

    // ---- typing marks -----------------------------------------------------------------------

    /**
     * Save the marks typed on the page, for the students it showed.
     * $rows: student id => ['marks' => '', 'absent' => bool, 'remark' => ''].
     * A blank row (no marks, not absent, no remark) clears that student.
     * Returns how many students now have a row. Any bad value refuses the
     * whole save, so a half-typed sheet is never stored.
     */
    public static function saveMarks(array $staff, array $t, array $rows): int
    {
        if (!self::mayManage($staff, $t)) {
            throw new InvalidArgumentException('That test is not yours to mark.');
        }
        $allowed = array_map('intval', array_column(self::roster($t), 'student_id'));
        $max = (float)$t['max_marks'];
        $clean = [];
        foreach ($rows as $sid => $r) {
            $sid = (int)$sid;
            if (!in_array($sid, $allowed, true)) {
                throw new InvalidArgumentException('A student on the sheet is not in this batch.');
            }
            $clean[$sid] = self::cleanRow((array)$r, $max, $sid);
        }
        Db::begin();
        try {
            foreach ($clean as $sid => $r) {
                if ($r === null) {
                    Db::run('DELETE FROM offline_marks WHERE test_id = ? AND student_id = ?', [(int)$t['id'], $sid]);
                    continue;
                }
                Db::run('INSERT INTO offline_marks (test_id, student_id, marks, absent, remark, entered_by_id, entered_at) VALUES (?,?,?,?,?,?,NOW())
                         ON DUPLICATE KEY UPDATE entered_by_id = IF(marks <=> VALUES(marks) AND absent = VALUES(absent) AND remark <=> VALUES(remark), entered_by_id, VALUES(entered_by_id)),
                                                 entered_at = IF(marks <=> VALUES(marks) AND absent = VALUES(absent) AND remark <=> VALUES(remark), entered_at, NOW()),
                                                 marks = VALUES(marks), absent = VALUES(absent), remark = VALUES(remark)',
                    [(int)$t['id'], $sid, $r['marks'], $r['absent'], $r['remark'], (int)$staff['id']]);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        if ($t['results_at'] !== null) {
            StaffAudit::log('offline.change', (string)$t['title'] . ' (' . (string)$t['batch_name'] . ')', ['students' => count($clean)], $staff);
        }
        return (int)Db::value('SELECT COUNT(*) FROM offline_marks WHERE test_id = ?', [(int)$t['id']]);
    }

    /** One student's row checked, or null for "nothing". */
    private static function cleanRow(array $r, float $max, int $sid): ?array
    {
        $marks = trim(str_replace(',', '.', (string)($r['marks'] ?? '')));
        $absent = !empty($r['absent']);
        $remark = mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)($r['remark'] ?? ''))), 0, 500);
        if ($absent && $marks !== '') {
            throw new InvalidArgumentException('A student is marked absent and has marks too. Choose one.');
        }
        if ($marks !== '' && (!is_numeric($marks) || (float)$marks < 0 || (float)$marks > $max + 0.0001)) {
            throw new InvalidArgumentException('Marks must be numbers from 0 to ' . self::num($max) . '.');
        }
        if ($marks === '' && !$absent) {
            if ($remark !== '') {
                throw new InvalidArgumentException('A remark needs marks or "absent" beside it.');
            }
            return null;
        }
        return ['marks' => $marks === '' ? null : round((float)$marks, 2), 'absent' => $absent ? 1 : 0, 'remark' => $remark !== '' ? $remark : null];
    }

    /**
     * Marks from a CSV: roll number, marks (or AB for absent), and an
     * optional remark; a heading row is skipped. Students left out keep
     * what they have. Returns ['saved' => n, 'errors' => [...]]: nothing is
     * saved while any line is wrong.
     */
    public static function importCsv(array $staff, array $t, string $text): array
    {
        if (!self::mayManage($staff, $t)) {
            throw new InvalidArgumentException('That test is not yours to mark.');
        }
        $byRoll = [];
        foreach (self::roster($t) as $r) {
            $byRoll[mb_strtolower(trim((string)$r['roll_no']))] = (int)$r['student_id'];
        }
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $lines = preg_split('/\r\n|\r|\n/', trim((string)$text)) ?: [];
        if (count($lines) > self::CSV_ROWS + 1) {
            throw new InvalidArgumentException('At most ' . self::CSV_ROWS . ' students in one file.');
        }
        $rows = [];
        $errors = [];
        foreach ($lines as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = array_map('trim', str_getcsv($line, str_contains($line, "\t") && !str_contains($line, ',') ? "\t" : ','));
            $roll = mb_strtolower($cells[0] ?? '');
            $mark = $cells[1] ?? '';
            if ($n === 0 && !isset($byRoll[$roll]) && !is_numeric($mark) && !in_array(mb_strtolower($mark), self::ABSENT_WORDS, true)) {
                continue; // a heading
            }
            if (!isset($byRoll[$roll])) {
                $errors[] = 'Line ' . ($n + 1) . ': no student with roll number "' . ($cells[0] ?? '') . '" in this batch.';
                continue;
            }
            $absent = in_array(mb_strtolower($mark), self::ABSENT_WORDS, true);
            $row = ['marks' => $absent ? '' : $mark, 'absent' => $absent, 'remark' => $cells[2] ?? ''];
            try {
                self::cleanRow($row, (float)$t['max_marks'], $byRoll[$roll]);
            } catch (InvalidArgumentException $e) {
                $errors[] = 'Line ' . ($n + 1) . ': ' . $e->getMessage();
                continue;
            }
            if (isset($rows[$byRoll[$roll]])) {
                $errors[] = 'Line ' . ($n + 1) . ': roll number "' . ($cells[0] ?? '') . '" is in the file twice.';
                continue;
            }
            $rows[$byRoll[$roll]] = $row;
        }
        if (!$rows && !$errors) {
            $errors[] = 'The file has no marks.';
        }
        if ($errors) {
            return ['saved' => 0, 'errors' => array_slice($errors, 0, 20)];
        }
        self::saveMarks($staff, $t, $rows);
        return ['saved' => count($rows), 'errors' => []];
    }

    /** Publish: students and parents see their marks from now on. Once. */
    public static function publish(array $staff, int $id): int
    {
        $t = self::find($id);
        if (!$t || !self::mayManage($staff, $t)) {
            throw new InvalidArgumentException('That test is not yours to publish.');
        }
        $n = (int)Db::value('SELECT COUNT(*) FROM offline_marks WHERE test_id = ?', [$id]);
        if ($n === 0) {
            throw new InvalidArgumentException('Type some marks first.');
        }
        $claimed = Db::run('UPDATE offline_tests SET results_at = NOW(), results_by = ? WHERE id = ? AND results_at IS NULL', [(int)$staff['id'], $id])->rowCount();
        if (!$claimed) {
            throw new InvalidArgumentException('The results are already published.');
        }
        StaffAudit::log('offline.publish', (string)$t['title'] . ' (' . (string)$t['batch_name'] . ')', ['students' => $n], $staff);
        return $n;
    }

    /** Tests of the teacher's batches with marks typed and not yet published, for the bell. */
    public static function waitingToPublish(int $tid): array
    {
        $ids = Teacher::batchIds($tid);
        if (!$ids) {
            return [];
        }
        return Db::all('SELECT t.id, t.title, t.held_on FROM offline_tests t
                         WHERE t.batch_id IN (' . implode(',', $ids) . ') AND t.results_at IS NULL
                           AND EXISTS (SELECT 1 FROM offline_marks m WHERE m.test_id = t.id)
                         ORDER BY t.held_on LIMIT 20');
    }

    // ---- a student's own ----------------------------------------------------------------------

    /**
     * A student's published tests, newest first: marks, out of, rank among
     * those who sat it, the class average and the remark. $all (staff): the
     * unpublished ones too, marked as such.
     */
    public static function forStudent(int $sid, bool $all = false, int $limit = 100): array
    {
        if (!self::ready()) {
            return [];
        }
        if (!$all && get_setting('show_result_to_student') !== '1') {
            return [];
        }
        return Db::all(
            'SELECT t.id, t.batch_id, t.title, t.held_on, t.max_marks, t.results_at, b.name AS batch_name, sj.name AS subject_name,
                    m.marks, m.absent, m.remark,
                    (SELECT COUNT(*) FROM offline_marks x WHERE x.test_id = t.id AND x.absent = 0) AS sat,
                    (SELECT AVG(x.marks) FROM offline_marks x WHERE x.test_id = t.id AND x.absent = 0) AS average,
                    CASE WHEN m.absent = 0 THEN 1 + (SELECT COUNT(*) FROM offline_marks x WHERE x.test_id = t.id AND x.absent = 0 AND x.marks > m.marks) END AS rank_no
               FROM offline_marks m
               JOIN offline_tests t ON t.id = m.test_id
               JOIN batches b ON b.id = t.batch_id
               LEFT JOIN subjects sj ON sj.id = t.subject_id
              WHERE m.student_id = ?' . ($all ? '' : ' AND t.results_at IS NOT NULL') . '
              ORDER BY t.held_on DESC, t.id DESC LIMIT ' . max(1, $limit), [$sid]);
    }

    /** Whether the student has any published marks, for the menu. */
    public static function hasAny(int $sid): bool
    {
        return self::ready() && get_setting('show_result_to_student') === '1'
            && (bool)Db::value('SELECT 1 FROM offline_marks m JOIN offline_tests t ON t.id = m.test_id WHERE m.student_id = ? AND t.results_at IS NOT NULL LIMIT 1', [$sid]);
    }

    /** For the student's data download: their published marks, without who typed them. */
    public static function export(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        return array_map(static fn(array $r) => [
            'test' => $r['title'], 'subject' => $r['subject_name'], 'batch' => $r['batch_name'], 'held_on' => $r['held_on'],
            'marks' => $r['absent'] ? 'absent' : (float)$r['marks'], 'out_of' => (float)$r['max_marks'], 'remark' => $r['remark'],
        ], array_values(array_filter(self::forStudent($sid, true, 1000), static fn($r) => $r['results_at'] !== null)));
    }

    /** Erasing an account: the marks stay (ranks do not move), the remarks go. */
    public static function eraseStudent(int $sid): void
    {
        if (self::ready()) {
            Db::run('UPDATE offline_marks SET remark = NULL WHERE student_id = ?', [$sid]);
        }
    }

    /** 12.50 -> "12.5", 10.00 -> "10". */
    public static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
