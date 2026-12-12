<?php

/**
 * Homework (Phase 2.2, migration 048): a teacher sets work for one of their
 * batches, its students hand it in (a photo or a PDF, or a written answer:
 * decision F19 as recommended), and a teacher of the batch checks it. The
 * only reader and writer of homework and homework_submissions.
 *
 * Who may do what is decided here and nowhere else:
 * - a teacher sets work only for a batch they are on duty in
 *   (Teacher::hasBatch()), and changes or deletes only their own;
 * - any teacher of the batch may check (a substitute, a second subject);
 * - a student sees and hands in only the work of a batch they are in now
 *   (Batch::idsOf()), and only until it is checked;
 * - an admin sees every batch's work, kept to their branches.
 *
 * Files live in uploads/homework/ (deny-all); every read comes through a
 * page that asked one of the checks below first. A handed-in file is the
 * student's personal data: in their download, deleted when they erase.
 *
 * Since migration 067 work may be for chosen students of the batch
 * (homework_students; no row: the whole batch). Who it is for is
 * assignedSql() and nowhere else: the student's list, the roster, the
 * counts and the emails all use it.
 */

declare(strict_types=1);

final class Homework
{
    public const DIR = 'homework';
    /** Files a student may hand in at once. */
    public const MAX_FILES = 3;
    /** Bytes per file, or the server's limit if lower. */
    public const MAX_BYTES = 10 * 1024 * 1024;
    /** What a student may hand in: photos and PDFs (F19). */
    public const SUBMIT_TYPES = ['pdf', 'jpg', 'png', 'webp'];
    /** What a teacher's sheet may be: those, or a Word file. */
    public const SHEET_TYPES = ['pdf', 'jpg', 'png', 'webp', 'docx'];

    public const STATUS = ['submitted' => 'Handed in', 'checked' => 'Checked', 'redo' => 'Do again'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'homework_submissions'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ---- setting work (teacher) -------------------------------------------------------

    /**
     * Set work for one of the teacher's batches. $in: batch_id, subject_id,
     * title, instructions, due (Y-m-d\TH:i), allow_late, max_marks.
     */
    public static function create(array $staff, array $in, ?array $sheet): int
    {
        $tid = (int)$staff['id'];
        $batchId = (int)($in['batch_id'] ?? 0);
        if (!Teacher::hasBatch($tid, $batchId)) {
            throw new InvalidArgumentException('Choose one of your batches.');
        }
        $row = self::fields($tid, $batchId, $in);
        if ($sheet && ($sheet['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $f = self::store($sheet, self::SHEET_TYPES, 'homework');
            $row += ['file_path' => $f['path'], 'file_name' => $f['name'], 'file_ext' => $f['ext']];
        }
        $row += ['batch_id' => $batchId, 'created_by_id' => $tid, 'is_active' => 1];
        $picked = self::checkStudents($batchId, $in['student_ids'] ?? []);
        $id = Db::insert('homework', $row);
        self::setStudents($id, $picked);
        StaffAudit::log('homework.set', $row['title'] . ' (homework #' . $id . ')', $picked ? ['students' => count($picked)] : [], $staff);
        try {
            $hw = self::find($id);
            if ($hw && strtotime((string)$hw['due_at']) > time()) {
                Notify::homeworkNew($hw, self::recipients($hw));
            }
        } catch (Throwable $e) {
            error_log('Homework email failed: ' . $e->getMessage());
        }
        return $id;
    }

    /** Change the teacher's own work: wording, due time, late rule, marks, who it is for. The sheet stays. */
    public static function update(int $tid, int $id, array $in): void
    {
        $hw = self::own($tid, $id);
        $fields = self::fields($tid, (int)$hw['batch_id'], $in);
        if (array_key_exists('student_ids', $in)) {
            $picked = self::checkStudents((int)$hw['batch_id'], $in['student_ids']);
            self::setStudents($id, $picked);
        }
        Db::update('homework', $fields, 'id = ?', [$id]);
        StaffAudit::log('homework.change', $fields['title'] . ' (homework #' . $id . ')');
    }

    // ---- who it is for (migration 067) ------------------------------------------------

    private static ?bool $assignReady = null;

    public static function assignReady(): bool
    {
        if (self::$assignReady === null) {
            try {
                self::$assignReady = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'homework_students'");
            } catch (PDOException $e) {
                self::$assignReady = false;
            }
        }
        return self::$assignReady;
    }

    /**
     * SQL true when work $h (an alias) is for the student $sid (an SQL
     * expression: '?' or a column): no chosen students, or they are one.
     */
    public static function assignedSql(string $h, string $sid): string
    {
        if (!self::assignReady()) {
            return '1=1';
        }
        $h = preg_replace('/[^a-z0-9_]/i', '', $h);
        return "(NOT EXISTS (SELECT 1 FROM homework_students ha WHERE ha.homework_id = $h.id)
                 OR EXISTS (SELECT 1 FROM homework_students ha WHERE ha.homework_id = $h.id AND ha.student_id = $sid))";
    }

    /** The chosen students of a piece of work; empty: the whole batch. */
    public static function studentIds(int $id): array
    {
        return self::assignReady() ? array_map('intval', array_column(Db::all('SELECT student_id FROM homework_students WHERE homework_id = ?', [$id]), 'student_id')) : [];
    }

    /** @param mixed $ids @return list<int> chosen students, each in the batch now */
    private static function checkStudents(int $batchId, $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)$ids))));
        if (!$ids) {
            return [];
        }
        if (!self::assignReady()) {
            throw new InvalidArgumentException('Choosing students needs the database update (migration 067).');
        }
        $members = array_map('intval', array_column(Batch::members($batchId), 'id'));
        if (array_diff($ids, $members)) {
            throw new InvalidArgumentException('Choose only students of that batch.');
        }
        return $ids;
    }

    /** @param list<int> $ids */
    private static function setStudents(int $id, array $ids): void
    {
        if (!self::assignReady()) {
            return;
        }
        Db::run('DELETE FROM homework_students WHERE homework_id = ?', [$id]);
        foreach ($ids as $sid) {
            Db::insert('homework_students', ['homework_id' => $id, 'student_id' => $sid]);
        }
    }

    /** Students the work is for, with an email: for the emails. */
    public static function recipients(array $hw): array
    {
        return Db::all("SELECT s.id, s.name, s.email FROM students s
                         WHERE s.is_active = 1 AND s.deleted_at IS NULL AND s.email IS NOT NULL AND s.email <> ''
                           AND " . Batch::memberSql('s') . ' AND ' . str_replace('h.id', '?', self::assignedSql('h', 's.id')),
            array_merge([(int)$hw['batch_id']], self::assignReady() ? [(int)$hw['id'], (int)$hw['id']] : []));
    }

    /**
     * Work due within the next day: each student it is for who has handed
     * nothing in is reminded once (Notify kind homework_due).
     *
     * @return int emails queued
     */
    public static function queueDueReminders(?int $now = null): int
    {
        $now ??= time();
        if (!self::ready() || !Features::on('homework')) {
            return 0;
        }
        $n = 0;
        foreach (Db::all('SELECT h.*, b.name AS batch_name, sj.name AS subject_name FROM homework h JOIN batches b ON b.id = h.batch_id
                           LEFT JOIN subjects sj ON sj.id = h.subject_id
                          WHERE h.is_active = 1 AND b.is_active = 1 AND h.due_at > ? AND h.due_at <= ?',
                     [date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now + 86400)]) as $hw) {
            $done = array_flip(array_map('intval', array_column(Db::all('SELECT student_id FROM homework_submissions WHERE homework_id = ?', [(int)$hw['id']]), 'student_id')));
            $left = array_values(array_filter(self::recipients($hw), static fn($r) => !isset($done[(int)$r['id']])));
            $n += Notify::homeworkDue($hw, $left);
        }
        return $n;
    }

    /** Close (no more handing in) or open again. */
    public static function setOpen(int $tid, int $id, bool $open): void
    {
        self::own($tid, $id);
        Db::update('homework', ['is_active' => $open ? 1 : 0], 'id = ?', [$id]);
    }

    /** Delete the teacher's own work, with every file handed in for it. */
    public static function delete(int $tid, int $id): void
    {
        $hw = self::own($tid, $id);
        foreach (Db::all('SELECT files FROM homework_submissions WHERE homework_id = ?', [$id]) as $s) {
            foreach (self::files($s['files']) as $f) {
                self::remove($f['path']);
            }
        }
        self::remove($hw['file_path']);
        Db::run('DELETE FROM homework WHERE id = ?', [$id]);
        StaffAudit::log('homework.delete', $hw['title'] . ' (' . $hw['batch_name'] . ')');
    }

    /** @return array<string, mixed> the columns a form sets */
    private static function fields(int $tid, int $batchId, array $in): array
    {
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 160) {
            throw new InvalidArgumentException('Give the homework a title of up to 160 characters.');
        }
        $due = DateTime::createFromFormat('Y-m-d\TH:i', (string)($in['due'] ?? ''));
        if (!$due) {
            throw new InvalidArgumentException('Choose the day and time it is due.');
        }
        $subject = (int)($in['subject_id'] ?? 0);
        if ($subject > 0) {
            $mine = Teacher::subjects($tid, $batchId);
            if (($mine !== null && !in_array($subject, $mine, true)) || !Db::value('SELECT 1 FROM subjects WHERE id = ?', [$subject])) {
                throw new InvalidArgumentException('Choose a subject you teach in that batch.');
            }
        }
        $marks = trim((string)($in['max_marks'] ?? ''));
        if ($marks !== '' && (!is_numeric($marks) || (float)$marks <= 0 || (float)$marks > 1000)) {
            throw new InvalidArgumentException('Marks out of: a number from 1 to 1000, or leave it empty.');
        }
        return [
            'title' => $title,
            'instructions' => mb_substr(trim((string)($in['instructions'] ?? '')), 0, 5000) ?: null,
            'subject_id' => $subject > 0 ? $subject : null,
            'due_at' => $due->format('Y-m-d H:i:00'),
            'allow_late' => empty($in['allow_late']) ? 0 : 1,
            'max_marks' => $marks === '' ? null : round((float)$marks, 2),
        ];
    }

    /** The teacher's own work, still in one of their batches. */
    private static function own(int $tid, int $id): array
    {
        $hw = self::find($id);
        if (!$hw || (int)$hw['created_by_id'] !== $tid || !Teacher::hasBatch($tid, (int)$hw['batch_id'])) {
            throw new InvalidArgumentException('That homework is not yours to change.');
        }
        return $hw;
    }

    // ---- reading (staff) -----------------------------------------------------------------

    public static function find(int $id): ?array
    {
        return Db::one(
            'SELECT h.*, b.name AS batch_name, b.branch_id, sj.name AS subject_name, au.display_name AS teacher_name
               FROM homework h JOIN batches b ON b.id = h.batch_id
               LEFT JOIN subjects sj ON sj.id = h.subject_id
               LEFT JOIN admin_users au ON au.id = h.created_by_id
              WHERE h.id = ?', [$id]) ?: null;
    }

    /** Work in one of the teacher's batches (any teacher of it may check), else null. */
    public static function forTeacher(int $tid, int $id): ?array
    {
        $hw = self::find($id);
        return $hw && Teacher::hasBatch($tid, (int)$hw['batch_id']) ? $hw : null;
    }

    /** Work an admin may open: any, or their branches' when kept to some. */
    public static function forAdmin(int $id): ?array
    {
        $hw = self::find($id);
        return $hw && Branch::allows($hw['branch_id'] !== null ? (int)$hw['branch_id'] : null) ? $hw : null;
    }

    private const COUNTS = '(SELECT COUNT(*) FROM student_batches sb JOIN students s ON s.id = sb.student_id
                               WHERE sb.batch_id = h.batch_id AND sb.left_at IS NULL AND s.deleted_at IS NULL
                                 AND {ASSIGNED}) AS students,
                            (SELECT COUNT(*) FROM homework_submissions x WHERE x.homework_id = h.id) AS handed_in,
                            (SELECT COUNT(*) FROM homework_submissions x WHERE x.homework_id = h.id AND x.status = \'submitted\') AS to_check';

    /** Every piece of work in the teacher's batches, newest due first. */
    public static function listForTeacher(int $tid, int $limit = 200): array
    {
        $ids = Teacher::batchIds($tid);
        if (!$ids) {
            return [];
        }
        return Db::all(
            'SELECT h.*, b.name AS batch_name, sj.name AS subject_name, au.display_name AS teacher_name, ' . self::counts() . '
               FROM homework h JOIN batches b ON b.id = h.batch_id
               LEFT JOIN subjects sj ON sj.id = h.subject_id
               LEFT JOIN admin_users au ON au.id = h.created_by_id
              WHERE h.batch_id IN (' . implode(',', $ids) . ')
              ORDER BY h.due_at DESC, h.id DESC LIMIT ' . max(1, $limit));
    }

    /** Every batch's work, for the admin (kept to their branches). */
    public static function listForAdmin(int $batchId = 0, int $limit = 300): array
    {
        $params = [];
        $where = '1=1' . Branch::andIn('b');
        if ($batchId > 0) {
            $where .= ' AND h.batch_id = ?';
            $params[] = $batchId;
        }
        return Db::all(
            'SELECT h.*, b.name AS batch_name, sj.name AS subject_name, au.display_name AS teacher_name, ' . self::counts() . "
               FROM homework h JOIN batches b ON b.id = h.batch_id
               LEFT JOIN subjects sj ON sj.id = h.subject_id
               LEFT JOIN admin_users au ON au.id = h.created_by_id
              WHERE $where
              ORDER BY h.due_at DESC, h.id DESC LIMIT " . max(1, $limit), $params);
    }

    /** The counts' SQL, with how many students the work is for. */
    private static function counts(): string
    {
        $chosen = self::assignReady() ? '(SELECT COUNT(*) FROM homework_students hc WHERE hc.homework_id = h.id) > 0' : '0';
        return str_replace('{ASSIGNED}', self::assignedSql('h', 's.id'), self::COUNTS) . ", $chosen AS chosen";
    }

    /**
     * The batch's students now that the work is for, each with what they
     * handed in (or nothing). Name and roll number only (decision F8).
     */
    public static function roster(array $hw): array
    {
        $rows = Db::all(
            'SELECT s.id AS student_id, s.name, s.roll_no, x.id, x.body, x.files, x.submitted_at, x.is_late,
                    x.status, x.marks, x.feedback, x.checked_at, au.display_name AS checked_by
               FROM student_batches sb
               JOIN students s ON s.id = sb.student_id AND s.deleted_at IS NULL
               LEFT JOIN homework_submissions x ON x.homework_id = ? AND x.student_id = s.id
               LEFT JOIN admin_users au ON au.id = x.checked_by_id
              WHERE sb.batch_id = ? AND sb.left_at IS NULL AND ' . str_replace('h.id', '?', self::assignedSql('h', 's.id')) . '
              ORDER BY (x.status = \'submitted\') DESC, s.name, s.roll_no',
            array_merge([(int)$hw['id'], (int)$hw['batch_id']], self::assignReady() ? [(int)$hw['id'], (int)$hw['id']] : []));
        foreach ($rows as &$r) {
            $r['files'] = self::files($r['files']);
        }
        return $rows;
    }

    /**
     * Check a piece of work handed in: marks and a word (checked), or send
     * it back to do again (redo). The student sees both.
     */
    public static function check(int $staffId, array $hw, int $submissionId, string $status, string $marks, string $feedback): void
    {
        if (!in_array($status, ['checked', 'redo'], true)) {
            throw new InvalidArgumentException('Choose checked or do again.');
        }
        $sub = Db::one('SELECT x.*, h.max_marks FROM homework_submissions x JOIN homework h ON h.id = x.homework_id WHERE x.id = ? AND x.homework_id = ?', [$submissionId, (int)$hw['id']]);
        if (!$sub) {
            throw new InvalidArgumentException('That work is no longer there.');
        }
        $marks = trim($marks);
        $value = null;
        if ($marks !== '') {
            if (!is_numeric($marks) || (float)$marks < 0 || ($sub['max_marks'] !== null && (float)$marks > (float)$sub['max_marks'])) {
                throw new InvalidArgumentException($sub['max_marks'] !== null
                    ? 'Marks: a number from 0 to ' . self::num((float)$sub['max_marks']) . '.'
                    : 'Marks: a number from 0.');
            }
            $value = round((float)$marks, 2);
        }
        $feedback = mb_substr(trim($feedback), 0, 3000);
        if ($status === 'redo' && $feedback === '') {
            throw new InvalidArgumentException('Say what to do again: the student reads it.');
        }
        Db::update('homework_submissions', [
            'status' => $status, 'marks' => $status === 'checked' ? $value : null, 'feedback' => $feedback ?: null,
            'checked_by_id' => $staffId, 'checked_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$submissionId]);
        // A first check is ordinary work; changing marks already given is kept on record.
        if ($sub['status'] === 'checked' && ($sub['marks'] === null ? null : (float)$sub['marks']) !== ($status === 'checked' ? $value : null)) {
            StaffAudit::log('homework.remark', $hw['title'] . ' (submission #' . $submissionId . ')',
                ['from' => $sub['marks'], 'to' => $status === 'checked' ? $value : 'do again']);
        }
    }

    /** A submission (with its homework's batch) by id, for the file pages. */
    public static function submission(int $id): ?array
    {
        $s = Db::one('SELECT x.*, h.batch_id, b.branch_id FROM homework_submissions x JOIN homework h ON h.id = x.homework_id
                       JOIN batches b ON b.id = h.batch_id WHERE x.id = ?', [$id]);
        if (!$s) {
            return null;
        }
        $s['files'] = self::files($s['files']);
        return $s;
    }

    /** Work handed in and not yet checked, in the teacher's batches: for the bell. */
    public static function waitingForTeacher(int $tid, int $limit = 10): array
    {
        $ids = Teacher::batchIds($tid);
        if (!$ids || !self::ready()) {
            return [];
        }
        return Db::all(
            "SELECT x.id, x.homework_id, x.submitted_at, h.title, s.name AS student_name
               FROM homework_submissions x JOIN homework h ON h.id = x.homework_id
               JOIN students s ON s.id = x.student_id
              WHERE h.batch_id IN (" . implode(',', $ids) . ") AND x.status = 'submitted'
              ORDER BY x.submitted_at DESC LIMIT " . max(1, $limit));
    }

    /** How many hand-ins wait to be checked in the teacher's batches: for their dashboard. */
    public static function waitingCount(int $tid): int
    {
        $ids = Teacher::batchIds($tid);
        if (!$ids || !self::ready()) {
            return 0;
        }
        return (int)Db::value(
            "SELECT COUNT(*) FROM homework_submissions x JOIN homework h ON h.id = x.homework_id
              WHERE h.batch_id IN (" . implode(',', $ids) . ") AND x.status = 'submitted'");
    }

    /** The pieces of work with hand-ins waiting, each with how many (the dashboard goes straight to one). */
    public static function waitingWork(int $tid): array
    {
        $ids = Teacher::batchIds($tid);
        if (!$ids || !self::ready()) {
            return [];
        }
        return Db::all(
            "SELECT h.id, COUNT(*) AS n FROM homework_submissions x JOIN homework h ON h.id = x.homework_id
              WHERE h.batch_id IN (" . implode(',', $ids) . ") AND x.status = 'submitted' GROUP BY h.id ORDER BY h.id");
    }

    // ---- the student's side ---------------------------------------------------------------

    /** The work of the student's batches, each with their own submission; open work first. */
    public static function forStudent(int $sid): array
    {
        $ids = Batch::idsOf($sid);
        if (!$ids || !self::ready()) {
            return [];
        }
        $rows = Db::all(
            'SELECT h.id, h.title, h.instructions, h.file_name, h.file_ext, h.due_at, h.allow_late, h.max_marks, h.is_active, h.created_at,
                    b.name AS batch_name, sj.name AS subject_name,
                    x.id AS sub_id, x.body, x.files, x.submitted_at, x.is_late, x.status, x.marks, x.feedback, x.checked_at
               FROM homework h JOIN batches b ON b.id = h.batch_id
               LEFT JOIN subjects sj ON sj.id = h.subject_id
               LEFT JOIN homework_submissions x ON x.homework_id = h.id AND x.student_id = ?
              WHERE h.batch_id IN (' . implode(',', $ids) . ') AND ' . self::assignedSql('h', '?') . '
              ORDER BY h.due_at DESC, h.id DESC LIMIT 200', self::assignReady() ? [$sid, $sid] : [$sid]);
        foreach ($rows as &$r) {
            $r['files'] = self::files($r['files']);
            $r['can_submit'] = self::canSubmit($r) === null;
        }
        return $rows;
    }

    /**
     * Many students' work not handed in (the at-risk list, lib/AtRisk.php):
     * student id => pieces of a batch they are in now, set for them, due
     * since $from and already past, that they were in the batch for and
     * handed nothing in.
     *
     * @param list<int> $ids
     * @return array<int, int>
     */
    public static function missedCounts(array $ids, string $from): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || !self::ready()) {
            return [];
        }
        $out = [];
        foreach (Db::all('SELECT sb.student_id, COUNT(DISTINCT h.id) AS n
                            FROM student_batches sb
                            JOIN homework h ON h.batch_id = sb.batch_id
                           WHERE sb.student_id IN (' . implode(',', $ids) . ') AND sb.left_at IS NULL
                             AND h.due_at >= ? AND h.due_at < NOW() AND sb.joined_at <= h.due_at
                             AND ' . self::assignedSql('h', 'sb.student_id') . '
                             AND NOT EXISTS (SELECT 1 FROM homework_submissions x WHERE x.homework_id = h.id AND x.student_id = sb.student_id)
                           GROUP BY sb.student_id', [$from]) as $r) {
            $out[(int)$r['student_id']] = (int)$r['n'];
        }
        return $out;
    }

    /** How many pieces of work wait for the student (not handed in, or sent back), for the menu. */
    public static function dueCount(int $sid): int
    {
        $n = 0;
        foreach (self::forStudent($sid) as $r) {
            if ($r['can_submit'] && ($r['status'] === null || $r['status'] === 'redo')) {
                $n++;
            }
        }
        return $n;
    }

    /** Work of one of the student's batches, with their submission; else null. */
    public static function forStudentOne(int $sid, int $id): ?array
    {
        foreach (self::forStudent($sid) as $r) {
            if ((int)$r['id'] === $id) {
                return $r;
            }
        }
        return null;
    }

    /** Why this student cannot hand in now, or null when they may. */
    public static function canSubmit(array $r): ?string
    {
        if ((int)$r['is_active'] !== 1) {
            return 'Your teacher has closed this homework.';
        }
        if (($r['status'] ?? null) === 'checked') {
            return 'Already checked.';
        }
        if (strtotime((string)$r['due_at']) < time() && (int)$r['allow_late'] !== 1) {
            return 'The time to hand this in is over.';
        }
        return null;
    }

    /**
     * Hand in (or hand in again, until checked): a written answer, files, or
     * both. New files replace the old ones; with none sent the old stay.
     *
     * @param list<array> $files PHP upload arrays
     */
    public static function submit(int $sid, int $id, string $body, array $files): void
    {
        $hw = self::forStudentOne($sid, $id);
        if (!$hw) {
            throw new InvalidArgumentException('That homework is not for your batch.');
        }
        $why = self::canSubmit($hw);
        if ($why !== null) {
            throw new InvalidArgumentException($why);
        }
        $files = array_values(array_filter($files, static fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
        if (count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException('At most ' . self::MAX_FILES . ' files at once. Put several pages in one PDF.');
        }
        $body = mb_substr(trim($body), 0, 5000);
        if ($body === '' && !$files && !$hw['files']) {
            throw new InvalidArgumentException('Write your answer or add a photo or PDF of your work.');
        }
        $stored = [];
        try {
            foreach ($files as $f) {
                $stored[] = self::store($f, self::SUBMIT_TYPES, 'work');
            }
        } catch (Throwable $e) {
            foreach ($stored as $s) {
                self::remove($s['path']);
            }
            throw $e;
        }
        $keep = $stored ?: $hw['files'];
        $row = ['body' => $body ?: null, 'files' => $keep ? json_encode($keep, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'submitted_at' => date('Y-m-d H:i:s'), 'is_late' => strtotime((string)$hw['due_at']) < time() ? 1 : 0,
            'status' => 'submitted', 'marks' => null, 'checked_by_id' => null, 'checked_at' => null];
        if ($hw['sub_id']) {
            // A redo keeps the teacher's word until it is checked again.
            Db::update('homework_submissions', $row, 'id = ?', [(int)$hw['sub_id']]);
            if ($stored) {
                foreach ($hw['files'] as $old) {
                    self::remove($old['path']);
                }
            }
        } else {
            Db::insert('homework_submissions', $row + ['homework_id' => $id, 'student_id' => $sid]);
        }
    }

    /** For the student's data download: their work, without any staff name. */
    public static function export(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = Db::all('SELECT h.title, h.due_at, x.body, x.files, x.submitted_at, x.is_late, x.status, x.marks, x.feedback, x.checked_at
                           FROM homework_submissions x JOIN homework h ON h.id = x.homework_id WHERE x.student_id = ? ORDER BY x.submitted_at', [$sid]);
        foreach ($rows as &$r) {
            $r['files'] = array_column(self::files($r['files']), 'name');
        }
        return $rows;
    }

    /** Erasing an account: every file and row the student handed in. */
    public static function erase(int $sid): void
    {
        if (!self::ready()) {
            return;
        }
        foreach (Db::all('SELECT files FROM homework_submissions WHERE student_id = ?', [$sid]) as $s) {
            foreach (self::files($s['files']) as $f) {
                self::remove($f['path']);
            }
        }
        Db::run('DELETE FROM homework_submissions WHERE student_id = ?', [$sid]);
    }

    // ---- files ------------------------------------------------------------------------------

    /** @return list<array{path:string,name:string,ext:string}> */
    public static function files(?string $json): array
    {
        $list = $json ? json_decode($json, true) : [];
        return is_array($list) ? array_values(array_filter($list, static fn($f) => is_array($f) && isset($f['path'], $f['name'], $f['ext']))) : [];
    }

    public static function maxBytes(): int
    {
        return min(self::MAX_BYTES, Notes::maxBytes());
    }

    /** Send one of our files; the caller has checked who is asking. */
    public static function send(string $stored, string $name, string $ext, bool $inline, string $dir = self::DIR): void
    {
        $path = self::path($stored, $dir);
        if ($path === null || !is_file($path)) {
            http_response_code(404);
            exit('This file is missing.');
        }
        $mime = Notes::TYPES[$ext][1] ?? 'application/octet-stream';
        $inline = $inline && in_array($ext, self::SUBMIT_TYPES, true);
        $ascii = (string)preg_replace('/[^A-Za-z0-9 ._()-]+/', '_', $name);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string)filesize($path));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        if ($ext !== 'pdf') {
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        }
        readfile($path);
        exit;
    }

    /** "1.5" or "4" */
    public static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    /**
     * Keep an uploaded file under uploads/$dir with our own name, its type
     * from the content (rule 8). lib/Doubts.php keeps its pictures this way.
     *
     * @return array{path:string,name:string,ext:string}
     */
    public static function store(array $file, array $types, string $fallback, string $dir = self::DIR): array
    {
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException('A file is larger than ' . Notes::size(self::maxBytes()) . '.');
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('A file did not upload. Try again.');
        }
        $bytes = (int)filesize($file['tmp_name']);
        if ($bytes <= 0) {
            throw new InvalidArgumentException('A file is empty.');
        }
        if ($bytes > self::maxBytes()) {
            throw new InvalidArgumentException('A file is ' . Notes::size($bytes) . '; the most is ' . Notes::size(self::maxBytes()) . '.');
        }
        // The type from the content, never the name (rule 8).
        $ext = Notes::detect($file['tmp_name']);
        if ($ext === null || !in_array($ext, $types, true)) {
            throw new InvalidArgumentException(in_array('docx', $types, true)
                ? 'The sheet must be a PDF, a Word (.docx) file or a JPG, PNG or WEBP picture.'
                : 'Hand in a photo (JPG, PNG or WEBP) or a PDF.');
        }
        $sub = preg_replace('/[^a-z_]/', '', $dir);
        $dir = UPLOAD_DIR . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot write to the uploads folder.');
        }
        $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $ok = is_uploaded_file($file['tmp_name'])
            ? move_uploaded_file($file['tmp_name'], "$dir/$name")
            : (PHP_SAPI === 'cli' && copy($file['tmp_name'], "$dir/$name")); // tests only
        if (!$ok) {
            throw new RuntimeException('Saving the file failed.');
        }
        $base = (string)preg_replace('/[^\p{L}\p{N} ._()-]+/u', '', pathinfo((string)($file['name'] ?? ''), PATHINFO_FILENAME));
        $base = trim(mb_substr($base, 0, 100)) ?: $fallback;
        return ['path' => 'uploads/' . $sub . '/' . $name, 'name' => $base . '.' . $ext, 'ext' => $ext];
    }

    /** The full path of one of our files, or null for anything else. */
    private static function path(?string $stored, string $dir = self::DIR): ?string
    {
        if (!$stored || str_contains($stored, '..') || !str_starts_with($stored, 'uploads/' . $dir . '/')) {
            return null;
        }
        return APP_ROOT . '/' . $stored;
    }

    /**
     * Copy one of our own stored files into another of our folders under a
     * new name of ours (an admission's photo becoming the student's). The
     * type is read from the content again; the original is left in place.
     *
     * @return array{path:string, name:string, ext:string}
     */
    public static function adopt(string $stored, string $fromDir, array $types, string $toDir, string $name): array
    {
        $src = self::path($stored, $fromDir);
        if ($src === null || !is_file($src)) {
            throw new InvalidArgumentException('A file is missing.');
        }
        $ext = Notes::detect($src);
        if ($ext === null || !in_array($ext, $types, true)) {
            throw new InvalidArgumentException('A file is not of a kind that can be kept here.');
        }
        $sub = preg_replace('/[^a-z_]/', '', $toDir);
        $dir = UPLOAD_DIR . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot write to the uploads folder.');
        }
        $file = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!copy($src, "$dir/$file")) {
            throw new RuntimeException('Saving the file failed.');
        }
        return ['path' => 'uploads/' . $sub . '/' . $file, 'name' => pathinfo($name, PATHINFO_FILENAME) . '.' . $ext, 'ext' => $ext];
    }

    public static function remove(?string $stored, string $dir = self::DIR): void
    {
        $path = self::path($stored, $dir);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    /** PHP's files[] array as one upload array per file. */
    public static function uploads(?array $field): array
    {
        if (!$field || !isset($field['name'])) {
            return [];
        }
        if (!is_array($field['name'])) {
            return [$field];
        }
        $out = [];
        foreach (array_keys($field['name']) as $i) {
            $out[] = ['name' => $field['name'][$i], 'type' => $field['type'][$i] ?? '', 'tmp_name' => $field['tmp_name'][$i],
                'error' => $field['error'][$i], 'size' => $field['size'][$i] ?? 0];
        }
        return $out;
    }
}
