<?php

/**
 * Batches and who is in them (migrations 008 and 042). The only writer of
 * `batches` and `student_batches`, and of students.batch_id since 042.
 *
 * A student may be in several batches (decision F21: a regular batch and
 * a crash course). student_batches holds every membership; leaving sets
 * left_at and keeps the row, so later attendance and fees still know who
 * was there. students.batch_id is the student's main batch: older code
 * reads it, and syncMain() keeps it pointing at one of their batches.
 *
 * Asking "is this student in that batch" goes through memberSql() or
 * idsOf(), never students.batch_id, or the second batch is forgotten.
 * Before migration 042 has run, both fall back to students.batch_id, so
 * code uploaded ahead of the migration keeps working.
 */

declare(strict_types=1);

final class Batch
{
    private static ?bool $ready = null;

    /** Whether migration 042 has run here. */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_batches'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ---- reading ---------------------------------------------------------------

    /** Every batch with its number of students now, active first, then by name. */
    public static function all(bool $activeOnly = false): array
    {
        $count = self::ready()
            ? '(SELECT COUNT(*) FROM student_batches sb JOIN students s ON s.id = sb.student_id WHERE sb.batch_id = b.id AND sb.left_at IS NULL AND s.deleted_at IS NULL)'
            : '(SELECT COUNT(*) FROM students s WHERE s.batch_id = b.id AND s.deleted_at IS NULL)';
        // An admin kept to some branches sees only theirs (lib/Branch.php).
        return Db::all("SELECT b.*, $count AS student_count FROM batches b WHERE 1=1"
            . ($activeOnly ? ' AND b.is_active = 1' : '') . Branch::andIn('b') . ' ORDER BY b.is_active DESC, b.name');
    }

    public static function find(int $id): ?array
    {
        return $id > 0 ? Db::one('SELECT * FROM batches WHERE id = ?', [$id]) : null;
    }

    /** id => name, for selects. */
    public static function options(bool $activeOnly = false): array
    {
        $out = [];
        foreach (Db::all('SELECT b.id, b.name FROM batches b WHERE 1=1' . ($activeOnly ? ' AND b.is_active = 1' : '') . Branch::andIn('b') . ' ORDER BY b.name') as $b) {
            $out[(int)$b['id']] = (string)$b['name'];
        }
        return $out;
    }

    /** The batches a student is in now, main batch first. */
    public static function ofStudent(int $studentId): array
    {
        if (!self::ready()) {
            return Db::all('SELECT b.* FROM students s JOIN batches b ON b.id = s.batch_id WHERE s.id = ?', [$studentId]);
        }
        return Db::all(
            'SELECT b.*, sb.joined_at FROM student_batches sb JOIN batches b ON b.id = sb.batch_id
               JOIN students s ON s.id = sb.student_id
              WHERE sb.student_id = ? AND sb.left_at IS NULL
              ORDER BY (b.id = s.batch_id) DESC, sb.joined_at, b.name',
            [$studentId]
        );
    }

    /** @return list<int> the ids of the batches a student is in now */
    public static function idsOf(int $studentId): array
    {
        return array_map('intval', array_column(self::ofStudent($studentId), 'id'));
    }

    /** "JEE 2027 Morning, Crash course": every batch a student is in, for a line of text. */
    public static function namesOf(int $studentId): string
    {
        return implode(', ', array_column(self::ofStudent($studentId), 'name'));
    }

    /** The students in a batch now, by name. */
    public static function members(int $batchId): array
    {
        if (!self::ready()) {
            return Db::all('SELECT s.id, s.roll_no, s.name, s.is_active, s.created_at AS joined_at, 1 AS is_main
                              FROM students s WHERE s.batch_id = ? AND s.deleted_at IS NULL ORDER BY s.name', [$batchId]);
        }
        return Db::all(
            'SELECT s.id, s.roll_no, s.name, s.is_active, sb.joined_at, (s.batch_id = sb.batch_id) AS is_main
               FROM student_batches sb JOIN students s ON s.id = sb.student_id
              WHERE sb.batch_id = ? AND sb.left_at IS NULL AND s.deleted_at IS NULL
              ORDER BY s.name, s.roll_no',
            [$batchId]
        );
    }

    /**
     * SQL true when the student row (by its alias) is in the batch given by
     * one "?" placeholder. Pass the batch id in the parameters.
     */
    public static function memberSql(string $alias = 's'): string
    {
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        return self::ready()
            ? "EXISTS (SELECT 1 FROM student_batches sb_m WHERE sb_m.student_id = $a.id AND sb_m.batch_id = ? AND sb_m.left_at IS NULL)"
            : "$a.batch_id = ?";
    }

    /** SQL true when the student is in any of $n batches given as "?" placeholders. */
    public static function memberOfAnySql(string $alias, int $n): string
    {
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        $in = implode(',', array_fill(0, max(1, $n), '?'));
        return self::ready()
            ? "EXISTS (SELECT 1 FROM student_batches sb_m WHERE sb_m.student_id = $a.id AND sb_m.batch_id IN ($in) AND sb_m.left_at IS NULL)"
            : "$a.batch_id IN ($in)";
    }

    /** SQL true when the student is in no batch at all. */
    public static function inNoneSql(string $alias = 's'): string
    {
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        return self::ready()
            ? "NOT EXISTS (SELECT 1 FROM student_batches sb_m WHERE sb_m.student_id = $a.id AND sb_m.left_at IS NULL)"
            : "$a.batch_id IS NULL";
    }

    // ---- writing a batch -------------------------------------------------------

    /**
     * Add ($id 0) or change a batch. Returns its id. Throws
     * InvalidArgumentException with words for the page.
     *
     * @param array{name?:string,category?:string,session_label?:string,starts_on?:string,ends_on?:string,description?:string,is_active?:mixed} $in
     */
    public static function save(array $in, int $id = 0): int
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')));
        if ($name === '' || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('Give the batch a name of up to 80 characters.');
        }
        $category = trim((string)($in['category'] ?? ''));
        if ($category !== '' && !Course::exists($category)) {
            throw new InvalidArgumentException('Choose a course from the list.');
        }
        $session = trim((string)preg_replace('/\s+/u', ' ', (string)($in['session_label'] ?? '')));
        if (mb_strlen($session) > 40) {
            throw new InvalidArgumentException('The session can be up to 40 characters, like 2026-27.');
        }
        $date = static function (string $field, string $label) use ($in): ?string {
            $v = trim((string)($in[$field] ?? ''));
            if ($v === '') {
                return null;
            }
            $d = DateTime::createFromFormat('!Y-m-d', $v);
            if (!$d || $d->format('Y-m-d') !== $v) {
                throw new InvalidArgumentException('The ' . $label . ' date does not look right.');
            }
            return $v;
        };
        $starts = $date('starts_on', 'start');
        $ends = $date('ends_on', 'end');
        if ($starts !== null && $ends !== null && $ends < $starts) {
            throw new InvalidArgumentException('The batch cannot end before it starts.');
        }
        $desc = trim((string)preg_replace('/\s+/u', ' ', (string)($in['description'] ?? '')));
        if (mb_strlen($desc) > 255) {
            throw new InvalidArgumentException('The note can be up to 255 characters.');
        }
        if (Db::value('SELECT id FROM batches WHERE name = ? AND id <> ?', [$name, $id])) {
            throw new InvalidArgumentException('There is already a batch called "' . $name . '".');
        }
        $row = ['name' => $name, 'is_active' => !empty($in['is_active']) ? 1 : 0];
        // The branch only when the form sent one (branches on), so switching branches off never wipes it.
        if (Branch::ready() && array_key_exists('branch_id', $in)) {
            $bid = (int)$in['branch_id'];
            if ($bid > 0 && !isset(Branch::options(null, false)[$bid])) {
                throw new InvalidArgumentException('Choose a branch from the list.');
            }
            if ($bid <= 0 && Branch::limited()) {
                throw new InvalidArgumentException('Choose the branch this batch meets at.');
            }
            $row['branch_id'] = $bid > 0 ? $bid : null;
        }
        if (self::ready()) {
            $row += [
                'category' => $category !== '' ? $category : null,
                'session_label' => $session !== '' ? $session : null,
                'starts_on' => $starts, 'ends_on' => $ends,
                'description' => $desc !== '' ? $desc : null,
            ];
        }
        if ($id > 0) {
            if (!self::find($id)) {
                throw new InvalidArgumentException('That batch no longer exists.');
            }
            Db::update('batches', $row, 'id = ?', [$id]);
            return $id;
        }
        return Db::insert('batches', $row);
    }

    /** Find a batch by name, making it when there is none (the CSV import). */
    public static function idForName(string $name, ?int $branchId = null): int
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        $row = Db::one('SELECT * FROM batches WHERE name = ?', [$name]);
        if ($row) {
            // A batch of another branch is not this admin's to fill (lib/Branch.php).
            if (!Branch::allows(isset($row['branch_id']) ? (int)$row['branch_id'] : null)) {
                throw new RuntimeException('Batch "' . $name . '" belongs to another branch.');
            }
            return (int)$row['id'];
        }
        $new = ['name' => mb_substr($name, 0, 80)];
        if ($branchId && Branch::ready()) {
            $new['branch_id'] = $branchId;
        }
        return Db::insert('batches', $new);
    }

    /**
     * Delete a batch. Its students are kept: memberships go with it, and a
     * student whose main batch it was gets another of theirs, or none.
     */
    public static function delete(int $id): void
    {
        $affected = array_map('intval', array_column(Db::all('SELECT id FROM students WHERE batch_id = ?', [$id]), 'id'));
        // Its classes go with it; their notes' files must not stay behind (migration 099).
        ClassNotes::forgetBatch($id);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
        foreach ($affected as $sid) {
            self::syncMain($sid);
        }
    }

    // ---- who is in it ----------------------------------------------------------

    /**
     * Put students in a batch (again, if they had left). Returns how many
     * were not in it before. Accounts that are deleted are skipped.
     */
    public static function add(int $batchId, array $studentIds, ?int $by = null): int
    {
        if (!self::find($batchId)) {
            throw new InvalidArgumentException('That batch no longer exists.');
        }
        $ids = self::liveStudents($studentIds);
        if (!self::ready()) {
            foreach ($ids as $sid) {
                Db::run('UPDATE students SET batch_id = ? WHERE id = ?', [$batchId, $sid]);
            }
            return count($ids);
        }
        $n = 0;
        foreach ($ids as $sid) {
            $row = Db::one('SELECT left_at FROM student_batches WHERE student_id = ? AND batch_id = ?', [$sid, $batchId]);
            if ($row && $row['left_at'] === null) {
                continue;
            }
            if ($row) {
                Db::run('UPDATE student_batches SET left_at = NULL, joined_at = NOW(), added_by = ? WHERE student_id = ? AND batch_id = ?', [$by, $sid, $batchId]);
            } else {
                Db::insert('student_batches', ['student_id' => $sid, 'batch_id' => $batchId, 'added_by' => $by]);
            }
            $n++;
            self::syncMain($sid);
        }
        return $n;
    }

    /** Take students out of a batch (they "left" today). Returns how many were in it. */
    public static function remove(int $batchId, array $studentIds): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds), static fn($i) => $i > 0)));
        if (!$ids) {
            return 0;
        }
        if (!self::ready()) {
            return Db::run('UPDATE students SET batch_id = NULL WHERE batch_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
                array_merge([$batchId], $ids))->rowCount();
        }
        $n = Db::run('UPDATE student_batches SET left_at = NOW() WHERE batch_id = ? AND left_at IS NULL AND student_id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')', array_merge([$batchId], $ids))->rowCount();
        foreach ($ids as $sid) {
            self::syncMain($sid);
        }
        return $n;
    }

    /** Exactly these batches for one student (the student's Edit page). */
    public static function setFor(int $studentId, array $batchIds, ?int $by = null): void
    {
        $want = array_values(array_unique(array_filter(array_map('intval', $batchIds), static fn($i) => $i > 0)));
        $want = $want ? array_map('intval', array_column(
            Db::all('SELECT id FROM batches WHERE id IN (' . implode(',', array_fill(0, count($want), '?')) . ')', $want), 'id')) : [];
        $have = self::idsOf($studentId);
        foreach (array_diff($have, $want) as $bid) {
            self::remove((int)$bid, [$studentId]);
        }
        foreach (array_diff($want, $have) as $bid) {
            self::add((int)$bid, [$studentId], $by);
        }
        self::syncMain($studentId);
    }

    /**
     * Keep students.batch_id true: a main batch written by older code (the
     * CSV import, Student::save) becomes a membership; a main batch the
     * student has left moves to their earliest other batch, or none.
     */
    public static function syncMain(int $studentId): void
    {
        if (!self::ready()) {
            return;
        }
        $main = (int)Db::value('SELECT batch_id FROM students WHERE id = ?', [$studentId]);
        if ($main > 0) {
            $row = Db::one('SELECT left_at FROM student_batches WHERE student_id = ? AND batch_id = ?', [$studentId, $main]);
            if (!$row) {
                Db::insert('student_batches', ['student_id' => $studentId, 'batch_id' => $main]);
                return;
            }
            if ($row['left_at'] === null) {
                return;
            }
        }
        $next = Db::value('SELECT batch_id FROM student_batches WHERE student_id = ? AND left_at IS NULL ORDER BY joined_at, batch_id LIMIT 1', [$studentId]);
        Db::run('UPDATE students SET batch_id = ? WHERE id = ?', [$next ? (int)$next : null, $studentId]);
    }

    /**
     * Institute students not in this batch, for the picker: by name or roll
     * number, at most $limit.
     */
    public static function candidates(int $batchId, string $q = '', int $limit = 50): array
    {
        $where = ['s.deleted_at IS NULL' . Branch::andIn('s'), Student::typeSql('student', 's'), 'NOT (' . self::memberSql('s') . ')'];
        $args = [$batchId];
        $q = trim($q);
        if ($q !== '') {
            $where[] = '(s.name LIKE ? OR s.roll_no LIKE ?)';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $args[] = $like;
            $args[] = $like;
        }
        return Db::all('SELECT s.id, s.roll_no, s.name, s.is_active FROM students s WHERE ' . implode(' AND ', $where)
            . ' ORDER BY s.is_active DESC, s.name LIMIT ' . max(1, min(500, $limit)), $args);
    }

    /** Roll numbers (one per line or comma) to account ids; the unknown ones are returned too. */
    public static function idsForRolls(string $text): array
    {
        $rolls = array_values(array_unique(array_filter(array_map(
            static fn($r) => Student::normaliseRoll($r),
            preg_split('/[\s,;]+/', $text) ?: []
        ), static fn($r) => $r !== '')));
        if (!$rolls) {
            return ['ids' => [], 'unknown' => []];
        }
        $found = [];
        foreach (Db::all('SELECT id, roll_no FROM students WHERE deleted_at IS NULL AND roll_no IN (' . implode(',', array_fill(0, count($rolls), '?')) . ')', $rolls) as $r) {
            $found[strtoupper((string)$r['roll_no'])] = (int)$r['id'];
        }
        $unknown = array_values(array_filter($rolls, static fn($r) => !isset($found[strtoupper($r)])));
        return ['ids' => array_values($found), 'unknown' => $unknown];
    }

    // ---- a new year: moving students on (migration 070) -----------------------------

    private static ?bool $promoReady = null;

    public static function promotionsReady(): bool
    {
        if (self::$promoReady === null) {
            try {
                self::$promoReady = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'batch_promotions'");
            } catch (PDOException $e) {
                self::$promoReady = false;
            }
        }
        return self::$promoReady;
    }

    /**
     * Move students of one batch on to another (a new year, the next class):
     * they join $toId and leave $fromId today; their history in the old batch
     * (attendance, marks, fees, report cards) stays. $studentIds empty: every
     * student in it now. $closeOld switches the old batch off. Both batches
     * must be the admin's (their branches). Returns how many moved. One line
     * in batch_promotions and in staff_audit. Fees are never moved.
     */
    public static function promote(array $staff, int $fromId, int $toId, array $studentIds, bool $closeOld): int
    {
        if (!self::promotionsReady()) {
            throw new InvalidArgumentException('Moving students on needs the database update (migration 070).');
        }
        $from = self::find($fromId);
        $to = self::find($toId);
        if (!$from || !$to) {
            throw new InvalidArgumentException('Choose both batches.');
        }
        if ($fromId === $toId) {
            throw new InvalidArgumentException('Choose a different batch to move them to.');
        }
        foreach ([$from, $to] as $b) {
            if (!Branch::allows(isset($b['branch_id']) && $b['branch_id'] !== null ? (int)$b['branch_id'] : null)) {
                throw new InvalidArgumentException('Batch "' . $b['name'] . '" belongs to another branch.');
            }
        }
        $members = array_map('intval', array_column(self::members($fromId), 'id'));
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds))));
        if ($ids && array_diff($ids, $members)) {
            throw new InvalidArgumentException('Choose only students who are in "' . $from['name'] . '" now.');
        }
        $ids = $ids ?: $members;
        if (!$ids) {
            throw new InvalidArgumentException('"' . $from['name'] . '" has no students to move.');
        }
        $by = isset($staff['id']) ? (int)$staff['id'] : null;
        Db::begin();
        try {
            // Join first, then leave, so each student's main batch moves to the new one.
            self::add($toId, $ids, $by);
            self::remove($fromId, $ids);
            if ($closeOld && !array_diff($members, $ids)) {
                Db::update('batches', ['is_active' => 0], 'id = ?', [$fromId]);
            }
            Db::insert('batch_promotions', ['from_batch_id' => $fromId, 'to_batch_id' => $toId, 'students' => count($ids),
                'student_ids' => json_encode($ids), 'closed_old' => $closeOld && !array_diff($members, $ids) ? 1 : 0, 'done_by' => $by]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        StaffAudit::log('batch.promote', $from['name'] . ' → ' . $to['name'], ['students' => count($ids), 'closed_old' => $closeOld && !array_diff($members, $ids)], $staff);
        return count($ids);
    }

    /** Moves made, newest first (within the admin's branches), for the page. */
    public static function promotions(int $limit = 30): array
    {
        if (!self::promotionsReady()) {
            return [];
        }
        return Db::all('SELECT p.*, f.name AS from_name, t.name AS to_name, au.display_name AS done_name FROM batch_promotions p
                          JOIN batches f ON f.id = p.from_batch_id JOIN batches t ON t.id = p.to_batch_id
                          LEFT JOIN admin_users au ON au.id = p.done_by
                         WHERE 1=1' . Branch::andIn('t') . ' ORDER BY p.id DESC LIMIT ' . max(1, $limit));
    }

    // ---- who teaches it (migration 043) ------------------------------------------

    private static ?bool $teachersReady = null;

    /** Whether migration 043 has run here. */
    public static function teachersReady(): bool
    {
        if (self::$teachersReady === null) {
            try {
                self::$teachersReady = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'batch_teachers'");
            } catch (PDOException $e) {
                self::$teachersReady = false;
            }
        }
        return self::$teachersReady;
    }

    /** The teachers of a batch, each with the subject (0: every subject). */
    public static function teachers(int $batchId): array
    {
        if (!self::teachersReady()) {
            return [];
        }
        return Db::all(
            'SELECT bt.admin_user_id, bt.subject_id, bt.added_at, ' . (self::teacherDatesReady() ? 'bt.starts_on, bt.ends_on,' : 'NULL AS starts_on, NULL AS ends_on,') . ' u.username, u.display_name, u.is_active, u.role, s.name AS subject_name
               FROM batch_teachers bt
               JOIN admin_users u ON u.id = bt.admin_user_id
               LEFT JOIN subjects s ON s.id = bt.subject_id
              WHERE bt.batch_id = ?
              ORDER BY u.display_name, u.username, s.name',
            [$batchId]
        );
    }

    /**
     * Who teaches each batch now (2.6.0): batch id => its people on duty
     * with an account switched on, each with the subject (0: every subject).
     * A substitute's duty counts only on its days (`Teacher::onDutySql()`).
     *
     * @param list<int> $batchIds
     * @return array<int, list<array{id:int, name:string, subject_id:int, subject_name:?string}>>
     */
    public static function teacherMap(array $batchIds): array
    {
        $batchIds = array_values(array_unique(array_filter(array_map('intval', $batchIds))));
        if (!$batchIds || !self::teachersReady()) {
            return [];
        }
        $out = [];
        foreach (Db::all(
            'SELECT bt.batch_id, bt.admin_user_id, bt.subject_id, u.display_name, u.username, s.name AS subject_name
               FROM batch_teachers bt
               JOIN admin_users u ON u.id = bt.admin_user_id AND u.is_active = 1
               LEFT JOIN subjects s ON s.id = bt.subject_id
              WHERE bt.batch_id IN (' . implode(',', $batchIds) . ') AND ' . Teacher::onDutySql('bt') . '
              ORDER BY u.display_name, u.username, s.name'
        ) as $r) {
            $out[(int)$r['batch_id']][] = [
                'id' => (int)$r['admin_user_id'],
                'name' => (string)($r['display_name'] ?: $r['username']),
                'subject_id' => (int)$r['subject_id'],
                'subject_name' => $r['subject_name'] !== null ? (string)$r['subject_name'] : null,
            ];
        }
        return $out;
    }

    /**
     * The subjects of a batch's course that nobody on duty teaches (2.6.0):
     * none when the batch has no course, its course names no subjects, or
     * someone teaches it every subject.
     *
     * @param array $batch a row of `batches`
     * @param list<array{subject_id:int}> $teachers its row of `teacherMap()`
     * @return list<string>
     */
    public static function subjectsWithoutTeacher(array $batch, array $teachers): array
    {
        $course = !empty($batch['category']) ? Course::find((string)$batch['category']) : null;
        if (!$course) {
            return [];
        }
        $covered = array_map(static fn($t) => (int)$t['subject_id'], $teachers);
        if (in_array(0, $covered, true)) {
            return [];
        }
        $out = [];
        foreach (Course::subjects((int)$course['id']) as $s) {
            if (!in_array((int)$s['id'], $covered, true)) {
                $out[] = (string)$s['name'];
            }
        }
        return $out;
    }

    /**
     * Every duty of one person (2.6.0, the Staff page's "Their batches"):
     * a row per batch and subject, with the batch's name and branch, the
     * subject's name, a substitute's dates and whether it is on today.
     */
    public static function dutiesOf(int $staffId): array
    {
        if (!self::teachersReady()) {
            return [];
        }
        return Db::all(
            // The batch's own columns first: it has starts_on and ends_on too, and the duty's must win.
            'SELECT b.*, b.name AS batch_name, b.is_active AS batch_active, bt.batch_id, bt.subject_id, '
                . (self::teacherDatesReady() ? 'bt.starts_on, bt.ends_on,' : 'NULL AS starts_on, NULL AS ends_on,') . '
                    s.name AS subject_name, (' . Teacher::onDutySql('bt') . ') AS on_duty
               FROM batch_teachers bt
               JOIN batches b ON b.id = bt.batch_id
               LEFT JOIN subjects s ON s.id = bt.subject_id
              WHERE bt.admin_user_id = ?
              ORDER BY b.is_active DESC, b.name, s.name',
            [$staffId]
        );
    }

    /** Active batches of this admin's branches that nobody teaches now (2.6.0). */
    public static function withoutTeacherCount(): int
    {
        if (!self::teachersReady()) {
            return 0;
        }
        return (int)Db::value(
            'SELECT COUNT(*) FROM batches b
              WHERE b.is_active = 1' . Branch::andIn('b') . '
                AND NOT EXISTS (SELECT 1 FROM batch_teachers bt JOIN admin_users u ON u.id = bt.admin_user_id AND u.is_active = 1
                                 WHERE bt.batch_id = b.id AND ' . Teacher::onDutySql('bt') . ')'
        );
    }

    /** Put a teacher on a batch for a subject (0: every subject). */
    public static function addTeacher(int $batchId, int $staffId, int $subjectId, ?array $actor = null, ?string $startsOn = null, ?string $endsOn = null): void
    {
        foreach ([$startsOn, $endsOn] as $d) {
            if ($d !== null && $d !== '' && !(DateTime::createFromFormat('!Y-m-d', $d) && DateTime::createFromFormat('!Y-m-d', $d)->format('Y-m-d') === $d)) {
                throw new InvalidArgumentException('A date does not look right.');
            }
        }
        $startsOn = $startsOn ?: null;
        $endsOn = $endsOn ?: null;
        if ($startsOn && $endsOn && $endsOn < $startsOn) {
            throw new InvalidArgumentException('The duty cannot end before it starts.');
        }
        $batch = self::find($batchId);
        if (!$batch) {
            throw new InvalidArgumentException('That batch no longer exists.');
        }
        $t = Db::one('SELECT id, username, display_name, role FROM admin_users WHERE id = ?', [$staffId]);
        if (!$t || !in_array($t['role'], [ROLE_TEACHER, ROLE_ADMIN], true)) {
            throw new InvalidArgumentException('Choose a teacher from the list.');
        }
        // An admin who teaches (2.7.0): only by their own press, or by the super admin; and only with the part.
        if ($t['role'] === ROLE_ADMIN) {
            $byOwnOrSuper = $actor === null || (int)($actor['id'] ?? 0) === (int)$t['id'] || ($actor['role'] ?? '') === ROLE_SUPER;
            if (!$byOwnOrSuper) {
                throw new InvalidArgumentException('An admin puts only themselves on a batch; the super admin may put any admin.');
            }
            if (!Teaching::mayTeach(['id' => (int)$t['id'], 'role' => ROLE_ADMIN])) {
                throw new InvalidArgumentException('Teaching batches is locked for that admin under Control access.');
            }
        }
        $subject = $subjectId > 0 ? Subject::find($subjectId) : null;
        if ($subjectId > 0 && !$subject) {
            throw new InvalidArgumentException('Choose a subject from the list.');
        }
        // Dates make it a substitute's duty (migration 046); a second add for the same subject replaces the dates.
        $n = self::teacherDatesReady()
            ? Db::run('INSERT INTO batch_teachers (batch_id, admin_user_id, subject_id, starts_on, ends_on, added_by) VALUES (?, ?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE starts_on = VALUES(starts_on), ends_on = VALUES(ends_on)',
                [$batchId, $staffId, max(0, $subjectId), $startsOn, $endsOn, isset($actor['id']) ? (int)$actor['id'] : null])->rowCount()
            : Db::run('INSERT IGNORE INTO batch_teachers (batch_id, admin_user_id, subject_id, added_by) VALUES (?, ?, ?, ?)',
                [$batchId, $staffId, max(0, $subjectId), isset($actor['id']) ? (int)$actor['id'] : null])->rowCount();
        if ($n > 0) {
            StaffAudit::log('batch.teacher', (string)$batch['name'], ['teacher' => (string)($t['display_name'] ?: $t['username']),
                'subject' => $subject ? (string)$subject['name'] : 'every subject', 'did' => 'added', 'from' => $startsOn, 'until' => $endsOn], $actor);
        }
    }

    /**
     * Give one's place on a batch to a teacher (2.7.0, an admin who taught it
     * until a teacher came): the teacher takes the duty for the same subject,
     * the weekly classes and the classes still to come move to them
     * (`Timetable::handOver()`), and the duty is taken off. Classes already
     * taught, attendance and marks keep who did them.
     */
    public static function handOver(int $batchId, int $fromId, int $subjectId, int $toId, ?array $actor = null): void
    {
        if (!Db::value('SELECT 1 FROM batch_teachers WHERE batch_id = ? AND admin_user_id = ? AND subject_id = ?', [$batchId, $fromId, max(0, $subjectId)])) {
            throw new InvalidArgumentException('That place on the batch is no longer theirs.');
        }
        if ($toId === $fromId || !Db::value("SELECT 1 FROM admin_users WHERE id = ? AND role = 'teacher' AND is_active = 1", [$toId])) {
            throw new InvalidArgumentException('Choose the teacher who takes the batch.');
        }
        Db::begin();
        try {
            self::addTeacher($batchId, $toId, $subjectId, $actor);
            Timetable::handOver($batchId, $fromId, $toId, $subjectId);
            self::removeTeacher($batchId, $fromId, $subjectId, $actor);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    public static function removeTeacher(int $batchId, int $staffId, int $subjectId, ?array $actor = null): void
    {
        $batch = self::find($batchId);
        $t = Db::one('SELECT username, display_name FROM admin_users WHERE id = ?', [$staffId]);
        $n = Db::run('DELETE FROM batch_teachers WHERE batch_id = ? AND admin_user_id = ? AND subject_id = ?', [$batchId, $staffId, max(0, $subjectId)])->rowCount();
        if ($n > 0 && $batch && $t) {
            $subject = $subjectId > 0 ? Subject::find($subjectId) : null;
            StaffAudit::log('batch.teacher', (string)$batch['name'], ['teacher' => (string)($t['display_name'] ?: $t['username']),
                'subject' => $subject ? (string)$subject['name'] : 'every subject', 'did' => 'removed'], $actor);
        }
    }

    /**
     * A teacher's batches, each with its subjects (names, "Every subject")
     * and its number of students now.
     */
    public static function ofTeacher(int $staffId): array
    {
        if (!self::teachersReady()) {
            return [];
        }
        $count = self::ready()
            ? '(SELECT COUNT(*) FROM student_batches sb JOIN students s ON s.id = sb.student_id WHERE sb.batch_id = b.id AND sb.left_at IS NULL AND s.deleted_at IS NULL)'
            : '(SELECT COUNT(*) FROM students s WHERE s.batch_id = b.id AND s.deleted_at IS NULL)';
        $rows = Db::all(
            "SELECT b.*, $count AS student_count,
                    GROUP_CONCAT(IF(bt.subject_id = 0, 'Every subject', sj.name) ORDER BY sj.name SEPARATOR ', ') AS subjects
               FROM batch_teachers bt
               JOIN batches b ON b.id = bt.batch_id
               LEFT JOIN subjects sj ON sj.id = bt.subject_id
              WHERE bt.admin_user_id = ? AND " . Teacher::onDutySql('bt') . "
              GROUP BY b.id
              ORDER BY b.is_active DESC, b.name",
            [$staffId]
        );
        return $rows;
    }

    private static ?bool $teacherDates = null;

    /** Migration 046 has run here (a teacher's duty can have dates). */
    public static function teacherDatesReady(): bool
    {
        if (self::$teacherDates === null) {
            try {
                self::$teacherDates = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'batch_teachers' AND COLUMN_NAME = 'ends_on'");
            } catch (PDOException $e) {
                self::$teacherDates = false;
            }
        }
        return self::$teacherDates;
    }

    /**
     * Active teacher accounts, for the picker: id => name. With admins (the
     * super admin's picker, 2.7.0) the admins who may teach follow, marked.
     */
    public static function teacherOptions(bool $withAdmins = false): array
    {
        $out = [];
        try {
            foreach (Db::all("SELECT id, username, display_name FROM admin_users WHERE role = 'teacher' AND is_active = 1 ORDER BY display_name, username") as $r) {
                $out[(int)$r['id']] = (string)($r['display_name'] ?: $r['username']);
            }
            if ($withAdmins) {
                foreach (Db::all("SELECT id, username, display_name FROM admin_users WHERE role = 'admin' AND is_active = 1 ORDER BY display_name, username") as $r) {
                    if (Teaching::mayTeach(['id' => (int)$r['id'], 'role' => ROLE_ADMIN])) {
                        $out[(int)$r['id']] = (string)($r['display_name'] ?: $r['username']) . ' (admin)';
                    }
                }
            }
        } catch (PDOException $e) {
            // Before migration 043 there is no teacher role yet.
        }
        return $out;
    }

    private static function liveStudents(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
        if (!$ids) {
            return [];
        }
        return array_map('intval', array_column(Db::all(
            'SELECT id FROM students WHERE deleted_at IS NULL AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids), 'id'));
    }

    /** For tests. */
    public static function forget(): void
    {
        self::$ready = null;
        self::$teachersReady = null;
    }
}
