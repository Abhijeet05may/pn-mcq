<?php

/**
 * Timetable, classes and syllabus progress (Phase 2.3, migration 049). The
 * only reader and writer of class_slots, class_sessions and
 * syllabus_progress.
 *
 * - The admin sets each batch's weekly timetable: slots (weekday, time,
 *   subject, teacher, room, live class link, the days it holds).
 * - A class is a slot on a day. It needs no row until something is known:
 *   a teacher marks it taught (with the chapter and topic) or cancelled
 *   (with a word the students read), or changes its live link. An extra
 *   class a teacher adds is a session with no slot.
 * - Who runs a class is decided in mayRun() and nowhere else: its teacher,
 *   or, with no teacher named, any teacher on duty in the batch.
 * - A student sees only the classes of the batches they are in now.
 * - Syllabus progress is per batch and chapter of the batch's course.
 */

declare(strict_types=1);

final class Timetable
{
    public const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
    /** The live link opens this many minutes before the class starts. */
    public const LIVE_BEFORE_MIN = 15;
    public const STATUS = ['scheduled' => 'Scheduled', 'done' => 'Taught', 'cancelled' => 'Cancelled'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'syllabus_progress'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ---- the weekly timetable (admin) ------------------------------------------------------

    /** A batch the admin may plan for: theirs when kept to some branches. */
    public static function adminBatch(int $batchId): ?array
    {
        $b = Batch::find($batchId);
        return $b && Branch::allows(isset($b['branch_id']) ? ($b['branch_id'] !== null ? (int)$b['branch_id'] : null) : null) ? $b : null;
    }

    public static function slots(int $batchId): array
    {
        return Db::all(
            'SELECT sl.*, sj.name AS subject_name, au.display_name AS teacher_name
               FROM class_slots sl LEFT JOIN subjects sj ON sj.id = sl.subject_id
               LEFT JOIN admin_users au ON au.id = sl.teacher_id
              WHERE sl.batch_id = ? ORDER BY sl.weekday, sl.starts_at', [$batchId]);
    }

    public static function slot(int $id): ?array
    {
        return Db::one('SELECT * FROM class_slots WHERE id = ?', [$id]) ?: null;
    }

    /**
     * A batch's classes move from one teacher to another (2.7.0,
     * `Batch::handOver()`): its weekly classes, and its classes still to
     * come that are not done, of that subject (0: every subject). A class
     * already taught keeps who taught it; a substitute stays.
     */
    public static function handOver(int $batchId, int $fromId, int $toId, int $subjectId): void
    {
        $subj = $subjectId > 0 ? ' AND subject_id = ' . (int)$subjectId : '';
        Db::run('UPDATE class_slots SET teacher_id = ? WHERE batch_id = ? AND teacher_id = ?' . $subj, [$toId, $batchId, $fromId]);
        Db::run("UPDATE class_sessions SET teacher_id = ? WHERE batch_id = ? AND teacher_id = ? AND class_date >= CURDATE() AND status <> 'done'" . $subj,
            [$toId, $batchId, $fromId]);
    }

    /**
     * Weekly classes still to hold whose named teacher is not on duty in
     * the batch (2.6.0). Such a teacher runs the class (`mayRun()`) but
     * the batch's students, homework and tests are not theirs, so the
     * timetable page lists these to be put right.
     *
     * @param list<int> $batchIds
     */
    public static function offBatchSlots(array $batchIds): array
    {
        $batchIds = array_values(array_unique(array_filter(array_map('intval', $batchIds))));
        if (!$batchIds || !Batch::teachersReady()) {
            return [];
        }
        return Db::all(
            'SELECT sl.*, b.name AS batch_name, sj.name AS subject_name, au.display_name AS teacher_name
               FROM class_slots sl
               JOIN batches b ON b.id = sl.batch_id
               JOIN admin_users au ON au.id = sl.teacher_id
               LEFT JOIN subjects sj ON sj.id = sl.subject_id
              WHERE sl.batch_id IN (' . implode(',', $batchIds) . ') AND sl.is_active = 1
                AND (sl.valid_to IS NULL OR sl.valid_to >= CURDATE())
                AND NOT EXISTS (SELECT 1 FROM batch_teachers bt WHERE bt.batch_id = sl.batch_id AND bt.admin_user_id = sl.teacher_id AND ' . Teacher::onDutySql('bt') . ')
              ORDER BY b.name, sl.weekday, sl.starts_at'
        );
    }

    /** Add or change a slot. $in: batch_id, weekday, starts_at, ends_at, subject_id, teacher_id, room, live_link, valid_from, valid_to, is_active. */
    public static function saveSlot(int $staffId, int $id, array $in): int
    {
        $batchId = (int)($in['batch_id'] ?? 0);
        if ($id > 0) {
            $old = self::slot($id);
            if (!$old) {
                throw new InvalidArgumentException('That class is no longer in the timetable.');
            }
            $batchId = (int)$old['batch_id'];
        }
        if (!self::adminBatch($batchId)) {
            throw new InvalidArgumentException('Choose a batch.');
        }
        $day = (int)($in['weekday'] ?? 0);
        if (!isset(self::DAYS[$day])) {
            throw new InvalidArgumentException('Choose the day of the week.');
        }
        [$start, $end] = self::times((string)($in['starts_at'] ?? ''), (string)($in['ends_at'] ?? ''));
        $from = self::date((string)($in['valid_from'] ?? ''), 'The first day');
        $to = self::date((string)($in['valid_to'] ?? ''), 'The last day');
        // A new weekly class with no first day starts today (or on the batch's
        // first day, if later), so it never fills the weeks before it existed
        // with classes "not marked".
        if ($id <= 0 && $from === null) {
            $start0 = max(date('Y-m-d'), (string)(Db::value('SELECT starts_on FROM batches WHERE id = ?', [$batchId]) ?: ''));
            if ($to === null || $to >= $start0) {
                $from = $start0;
            }
        }
        if ($from && $to && $to < $from) {
            throw new InvalidArgumentException('The last day comes before the first.');
        }
        $teacher = (int)($in['teacher_id'] ?? 0);
        // A teacher, or an admin who teaches this batch (2.7.0).
        if ($teacher > 0 && !Db::value("SELECT 1 FROM admin_users WHERE id = ? AND (role = 'teacher' OR (role = 'admin' AND EXISTS (SELECT 1 FROM batch_teachers bt WHERE bt.admin_user_id = admin_users.id AND bt.batch_id = ?)))", [$teacher, $batchId])) {
            throw new InvalidArgumentException('Choose a teacher.');
        }
        $row = [
            'weekday' => $day, 'starts_at' => $start, 'ends_at' => $end,
            'subject_id' => self::subject((int)($in['subject_id'] ?? 0)), 'teacher_id' => $teacher ?: null,
            'room' => mb_substr(trim((string)($in['room'] ?? '')), 0, 60) ?: null,
            'live_link' => self::link((string)($in['live_link'] ?? '')),
            'valid_from' => $from, 'valid_to' => $to, 'is_active' => empty($in['is_active']) ? 0 : 1,
        ];
        if ($row['is_active'] && ($why = self::slotClash($id, $batchId, $day, $start, $end, $row['teacher_id'], $row['room'], $from, $to))) {
            throw new InvalidArgumentException($why);
        }
        if ($id > 0) {
            Db::update('class_slots', $row, 'id = ?', [$id]);
            return $id;
        }
        return Db::insert('class_slots', $row + ['batch_id' => $batchId, 'created_by_id' => $staffId]);
    }

    // ---- clashes (Phase 10.1) ----------------------------------------------------------------

    private static function overlaps(string $s1, string $e1, string $s2, string $e2): bool
    {
        return substr($s1, 0, 5) < substr($e2, 0, 5) && substr($s2, 0, 5) < substr($e1, 0, 5);
    }

    /** batch id => branch id (null: no branch), for the room check. */
    private static function branches(): array
    {
        $out = [];
        foreach (Db::all('SELECT * FROM batches') as $b) {
            $out[(int)$b['id']] = isset($b['branch_id']) && $b['branch_id'] !== null ? (int)$b['branch_id'] : null;
        }
        return $out;
    }

    private static function sameRoom(?string $a, ?string $b): bool
    {
        $a = mb_strtolower(trim((string)$a));
        return $a !== '' && $a === mb_strtolower(trim((string)$b));
    }

    /**
     * Why a weekly slot would clash with another in the timetable, or null:
     * the same batch, the same teacher, or the same room of the same branch,
     * on the same weekday at overlapping times, while both hold.
     */
    public static function slotClash(int $exceptId, int $batchId, int $weekday, string $start, string $end, ?int $teacherId, ?string $room, ?string $from, ?string $to): ?string
    {
        $rows = Db::all(
            'SELECT sl.*, b.name AS batch_name FROM class_slots sl JOIN batches b ON b.id = sl.batch_id
              WHERE sl.id <> ? AND sl.is_active = 1 AND b.is_active = 1 AND sl.weekday = ? AND sl.starts_at < ? AND sl.ends_at > ?',
            [$exceptId, $weekday, $end, $start]);
        $branch = self::branches();
        $at = static fn(array $r): string => self::time(substr((string)$r['starts_at'], 0, 5)) . ' – ' . self::time(substr((string)$r['ends_at'], 0, 5));
        foreach ($rows as $r) {
            // Both must hold on some day: their first and last days overlap.
            if (($r['valid_to'] !== null && $from !== null && $r['valid_to'] < $from) || ($r['valid_from'] !== null && $to !== null && $r['valid_from'] > $to)) {
                continue;
            }
            $day = self::DAYS[$weekday] . ' ' . $at($r);
            if ((int)$r['batch_id'] === $batchId) {
                return 'This batch already has a class on ' . $day . '.';
            }
            if ($teacherId !== null && $r['teacher_id'] !== null && (int)$r['teacher_id'] === $teacherId) {
                return 'That teacher already teaches ' . $r['batch_name'] . ' on ' . $day . '.';
            }
            if (self::sameRoom($room, $r['room']) && ($branch[$batchId] ?? null) === ($branch[(int)$r['batch_id']] ?? null)) {
                return room_label((string)$r['room']) . ' is taken by ' . $r['batch_name'] . ' on ' . $day . '.';
            }
        }
        return null;
    }

    /**
     * Why a class on one day would clash, or null: another class of the
     * same batch, a class the same teacher runs (as its teacher or its
     * substitute), or the same room of the same branch, at overlapping
     * times. Cancelled classes and the class itself ($exceptKey) do not
     * count. $batchId 0 checks the teacher only (a substitute).
     */
    public static function clashOn(string $date, string $start, string $end, int $batchId, ?int $teacherId, ?string $room, ?string $exceptKey = null, ?int $exceptSession = null): ?string
    {
        $ids = array_map('intval', array_column(Db::all('SELECT id FROM batches WHERE is_active = 1'), 'id'));
        $branch = self::branches();
        foreach (self::classes($ids, $date, $date) as $c) {
            if ($c['status'] === 'cancelled' || ($exceptKey !== null && $c['key'] === $exceptKey)
                || ($exceptSession !== null && $c['session_id'] === $exceptSession) || !self::overlaps($start, $end, $c['starts_at'], $c['ends_at'])) {
                continue;
            }
            $at = date('D j M', (int)strtotime($date)) . ', ' . self::time($c['starts_at']) . ' – ' . self::time($c['ends_at']);
            if ($batchId > 0 && $c['batch_id'] === $batchId) {
                return 'This batch already has a class then (' . $at . ').';
            }
            $runner = $c['cover_id'] ?? $c['teacher_id'];
            if ($teacherId !== null && $runner !== null && $runner === $teacherId) {
                return 'That teacher already has a class with ' . $c['batch_name'] . ' then (' . $at . ').';
            }
            if ($batchId > 0 && self::sameRoom($room, $c['room']) && ($branch[$batchId] ?? null) === ($branch[$c['batch_id']] ?? null)) {
                return room_label((string)$c['room']) . ' is taken by ' . $c['batch_name'] . ' then (' . $at . ').';
            }
        }
        return null;
    }

    /**
     * Clashes already in the coming days, for the admin to sort out: each
     * pair of overlapping classes (same batch, same teacher, or same room
     * of a branch) where at least one is of $batchIds. Nothing is changed.
     *
     * @param list<int> $batchIds
     * @return list<string>
     */
    public static function clashesAhead(array $batchIds, int $days = 14, int $limit = 20): array
    {
        $mine = array_flip(array_map('intval', $batchIds));
        if (!$mine) {
            return [];
        }
        $ids = array_map('intval', array_column(Db::all('SELECT id FROM batches WHERE is_active = 1'), 'id'));
        $branch = self::branches();
        $byDay = [];
        foreach (self::classes($ids, date('Y-m-d'), date('Y-m-d', strtotime('+' . max(1, $days) . ' days'))) as $c) {
            if ($c['status'] !== 'cancelled') {
                $byDay[$c['date']][] = $c;
            }
        }
        $out = [];
        foreach ($byDay as $date => $list) {
            $n = count($list);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    [$a, $b] = [$list[$i], $list[$j]];
                    if ((!isset($mine[$a['batch_id']]) && !isset($mine[$b['batch_id']])) || !self::overlaps($a['starts_at'], $a['ends_at'], $b['starts_at'], $b['ends_at'])) {
                        continue;
                    }
                    $ra = $a['cover_id'] ?? $a['teacher_id'];
                    $rb = $b['cover_id'] ?? $b['teacher_id'];
                    $why = match (true) {
                        $a['batch_id'] === $b['batch_id'] => 'two classes of ' . $a['batch_name'],
                        $ra !== null && $ra === $rb => 'one teacher (' . ($a['cover_id'] !== null ? $a['cover_name'] : $a['teacher_name']) . ') in ' . $a['batch_name'] . ' and ' . $b['batch_name'],
                        self::sameRoom($a['room'], $b['room']) && ($branch[$a['batch_id']] ?? null) === ($branch[$b['batch_id']] ?? null)
                            => room_label((string)$a['room']) . ' for ' . $a['batch_name'] . ' and ' . $b['batch_name'],
                        default => '',
                    };
                    if ($why !== '') {
                        $out[] = date('D j M', (int)strtotime($date)) . ', ' . self::time(max($a['starts_at'], $b['starts_at'])) . ': ' . $why . '.';
                        if (count($out) >= $limit) {
                            return $out;
                        }
                    }
                }
            }
        }
        return $out;
    }

    /** Remove a slot from the timetable; classes already marked keep their record. */
    public static function deleteSlot(int $id): void
    {
        $s = self::slot($id);
        if (!$s || !self::adminBatch((int)$s['batch_id'])) {
            throw new InvalidArgumentException('That class is no longer in the timetable.');
        }
        Db::run('DELETE FROM class_slots WHERE id = ?', [$id]);
    }

    // ---- classes on days -----------------------------------------------------------------------

    /**
     * Every class of these batches from $from to $to (Y-m-d, both included),
     * by day and time: the timetable's slots, with what is known about each
     * on that day, and extra classes.
     *
     * @param list<int> $batchIds
     */
    public static function classes(array $batchIds, string $from, string $to): array
    {
        $batchIds = array_values(array_unique(array_filter(array_map('intval', $batchIds))));
        if (!$batchIds || !self::ready()) {
            return [];
        }
        $in = implode(',', $batchIds);
        $slots = Db::all(
            "SELECT sl.*, b.name AS batch_name, sj.name AS subject_name, au.display_name AS teacher_name
               FROM class_slots sl JOIN batches b ON b.id = sl.batch_id
               LEFT JOIN subjects sj ON sj.id = sl.subject_id
               LEFT JOIN admin_users au ON au.id = sl.teacher_id
              WHERE sl.batch_id IN ($in) AND sl.is_active = 1 AND b.is_active = 1
                AND (sl.valid_from IS NULL OR sl.valid_from <= ?) AND (sl.valid_to IS NULL OR sl.valid_to >= ?)",
            [$to, $from]);
        $sessions = Db::all(
            "SELECT cs.*, b.name AS batch_name, sj.name AS subject_name, au.display_name AS teacher_name, ch.name AS chapter_name" . (self::covers() ? ', cv.display_name AS cover_name' : ', NULL AS cover_id, NULL AS cover_name') . "
               FROM class_sessions cs JOIN batches b ON b.id = cs.batch_id
               LEFT JOIN subjects sj ON sj.id = cs.subject_id
               LEFT JOIN admin_users au ON au.id = cs.teacher_id
               LEFT JOIN chapters ch ON ch.id = cs.chapter_id" . (self::covers() ? ' LEFT JOIN admin_users cv ON cv.id = cs.cover_id' : '') . "
              WHERE cs.batch_id IN ($in) AND cs.class_date BETWEEN ? AND ?", [$from, $to]);
        $known = [];
        $used = [];
        $out = [];
        foreach ($sessions as $s) {
            if ($s['slot_id'] !== null) {
                $known[(int)$s['slot_id'] . '|' . $s['class_date']] = $s;
            } else {
                $out[] = self::fromSession($s);
            }
        }
        for ($d = strtotime($from); $d <= strtotime($to); $d = strtotime('+1 day', $d)) {
            $date = date('Y-m-d', $d);
            $dow = (int)date('N', $d);
            foreach ($slots as $sl) {
                if ((int)$sl['weekday'] !== $dow || ($sl['valid_from'] && $sl['valid_from'] > $date) || ($sl['valid_to'] && $sl['valid_to'] < $date)) {
                    continue;
                }
                $s = $known[(int)$sl['id'] . '|' . $date] ?? null;
                if ($s) {
                    $used[(int)$sl['id'] . '|' . $date] = true;
                }
                $out[] = $s ? self::fromSession($s) : [
                    'key' => 'slot-' . (int)$sl['id'] . '-' . $date, 'session_id' => null, 'slot_id' => (int)$sl['id'],
                    'batch_id' => (int)$sl['batch_id'], 'batch_name' => $sl['batch_name'], 'subject_id' => $sl['subject_id'] !== null ? (int)$sl['subject_id'] : null,
                    'subject_name' => $sl['subject_name'], 'teacher_id' => $sl['teacher_id'] !== null ? (int)$sl['teacher_id'] : null,
                    'teacher_name' => $sl['teacher_name'], 'cover_id' => null, 'cover_name' => null, 'date' => $date, 'starts_at' => substr((string)$sl['starts_at'], 0, 5),
                    'ends_at' => substr((string)$sl['ends_at'], 0, 5), 'room' => $sl['room'], 'live_link' => $sl['live_link'],
                    'status' => 'scheduled', 'chapter_id' => null, 'chapter_name' => null, 'topic' => null, 'note' => null, 'extra' => false,
                    'zoom_meeting_id' => null, 'created_by' => null, 'holiday' => null,
                ];
            }
        }
        foreach ($known as $k => $s) {
            if (!isset($used[$k])) {
                $out[] = self::fromSession($s);
            }
        }
        // On a holiday of the batch (lib/Calendar.php, migration 073) a class still
        // scheduled is off. Worked out here, never written, so a holiday taken off
        // the calendar gives the classes back.
        if ($hol = Calendar::ready() ? Calendar::holidays($batchIds, $from, $to) : []) {
            foreach ($out as &$c) {
                $t = $hol[$c['batch_id']][$c['date']] ?? null;
                if ($t !== null && $c['status'] === 'scheduled') {
                    $c['status'] = 'cancelled';
                    $c['holiday'] = $t;
                    $c['note'] = 'Holiday: ' . $t;
                }
            }
            unset($c);
        }
        usort($out, static fn($a, $b) => [$a['date'], $a['starts_at'], $a['batch_name']] <=> [$b['date'], $b['starts_at'], $b['batch_name']]);
        return $out;
    }

    private static function fromSession(array $s): array
    {
        return [
            'key' => 'session-' . (int)$s['id'], 'session_id' => (int)$s['id'], 'slot_id' => $s['slot_id'] !== null ? (int)$s['slot_id'] : null,
            'batch_id' => (int)$s['batch_id'], 'batch_name' => $s['batch_name'], 'subject_id' => $s['subject_id'] !== null ? (int)$s['subject_id'] : null,
            'subject_name' => $s['subject_name'], 'teacher_id' => $s['teacher_id'] !== null ? (int)$s['teacher_id'] : null,
            'teacher_name' => $s['teacher_name'], 'cover_id' => $s['cover_id'] !== null ? (int)$s['cover_id'] : null,
            'cover_name' => $s['cover_name'] ?? null, 'date' => $s['class_date'], 'starts_at' => substr((string)$s['starts_at'], 0, 5),
            'ends_at' => substr((string)$s['ends_at'], 0, 5), 'room' => $s['room'], 'live_link' => $s['live_link'], 'status' => $s['status'],
            'chapter_id' => $s['chapter_id'] !== null ? (int)$s['chapter_id'] : null, 'chapter_name' => $s['chapter_name'] ?? null,
            'topic' => $s['topic'], 'note' => $s['note'], 'extra' => $s['slot_id'] === null && (int)$s['created_by_id'] > 0,
            'zoom_meeting_id' => $s['zoom_meeting_id'] ?? null, 'created_by' => $s['created_by_id'] !== null ? (int)$s['created_by_id'] : null,
            'holiday' => null,
        ];
    }

    /** The teacher's classes in a range: those named for them, and unnamed ones of their batches. */
    public static function forTeacher(int $tid, string $from, string $to): array
    {
        $batches = Teacher::batchIds($tid);
        if (self::covers()) {
            // Batches where they cover a class, though not their own (migration 051).
            $batches = array_merge($batches, array_map('intval', array_column(Db::all(
                'SELECT DISTINCT batch_id FROM class_sessions WHERE cover_id = ? AND class_date BETWEEN ? AND ?', [$tid, $from, $to]), 'batch_id')));
        }
        return array_values(array_filter(self::classes($batches, $from, $to), static fn($c) => self::mayRun($tid, $c)));
    }

    /** The student's classes in a range: their batches now. */
    public static function forStudent(int $sid, string $from, string $to): array
    {
        return self::classes(Batch::idsOf($sid), $from, $to);
    }

    /** Whether this teacher runs (and marks) this class. */
    public static function mayRun(int $tid, array $c): bool
    {
        // A substitute runs the class in place of its own teacher (migration 051).
        if (($c['cover_id'] ?? null) !== null) {
            return (int)$c['cover_id'] === $tid;
        }
        if ($c['teacher_id'] !== null) {
            return (int)$c['teacher_id'] === $tid;
        }
        return Teacher::hasBatch($tid, (int)$c['batch_id']);
    }

    /** One class by its key (slot-<id>-<date> or session-<id>), or null. */
    public static function byKey(string $key): ?array
    {
        if (preg_match('/^session-(\d+)$/', $key, $m)) {
            $s = Db::one('SELECT batch_id, class_date FROM class_sessions WHERE id = ?', [(int)$m[1]]);
            if (!$s) {
                return null;
            }
            $id = (int)$m[1];
            $want = static fn(array $c): bool => $c['session_id'] === $id;
            [$batch, $date] = [(int)$s['batch_id'], (string)$s['class_date']];
        } elseif (preg_match('/^slot-(\d+)-(\d{4}-\d{2}-\d{2})$/', $key, $m)) {
            [$slot, $date] = [(int)$m[1], $m[2]];
            $want = static fn(array $c): bool => $c['slot_id'] === $slot && $c['date'] === $date;
            $batch = (int)Db::value('SELECT batch_id FROM class_slots WHERE id = ?', [$slot]);
        } else {
            return null;
        }
        foreach (self::classes([$batch], $date, $date) as $c) {
            if ($want($c)) {
                return $c;
            }
        }
        return null;
    }
    /**
     * A teacher marks a class: done (taught: chapter and topic), cancelled
     * (a word for the students), or scheduled again; and its live link.
     */
    public static function mark(array $staff, string $key, string $status, array $in): void
    {
        $tid = (int)$staff['id'];
        $c = self::byKey($key);
        if (!$c || !self::mayRun($tid, $c)) {
            throw new InvalidArgumentException('That class is not one of yours.');
        }
        if (!empty($c['holiday'])) {
            throw new InvalidArgumentException('That day is a holiday (' . $c['holiday'] . '): classes are off.');
        }
        if (!isset(self::STATUS[$status])) {
            throw new InvalidArgumentException('Choose taught, cancelled or scheduled.');
        }
        if ($status === 'done' && $c['date'] > date('Y-m-d')) {
            throw new InvalidArgumentException('A class can be marked taught on its day or after.');
        }
        $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 500);
        if ($status === 'cancelled' && $note === '') {
            throw new InvalidArgumentException('Say why it is cancelled: the students read it.');
        }
        $chapter = (int)($in['chapter_id'] ?? 0);
        if ($chapter > 0 && !Db::value('SELECT 1 FROM chapters WHERE id = ?', [$chapter])) {
            $chapter = 0;
        }
        $row = [
            'status' => $status, 'chapter_id' => $status === 'done' && $chapter ? $chapter : null,
            'topic' => $status === 'done' ? (mb_substr(trim((string)($in['topic'] ?? '')), 0, 255) ?: null) : null,
            'note' => $note ?: null, 'live_link' => array_key_exists('live_link', $in) ? self::link((string)$in['live_link']) : $c['live_link'],
            'marked_by_id' => $tid, 'marked_at' => date('Y-m-d H:i:s'),
        ];
        if ($c['session_id']) {
            Db::update('class_sessions', $row, 'id = ?', [$c['session_id']]);
        } else {
            Db::insert('class_sessions', $row + [
                'slot_id' => $c['slot_id'], 'batch_id' => $c['batch_id'], 'subject_id' => $c['subject_id'], 'teacher_id' => $c['teacher_id'],
                'class_date' => $c['date'], 'starts_at' => $c['starts_at'] . ':00', 'ends_at' => $c['ends_at'] . ':00', 'room' => $c['room'],
            ]);
        }
        if ($status === 'cancelled' && $c['status'] !== 'cancelled') {
            self::tell($c, 'cancelled', $note);
        }
        if ($status !== $c['status']) {
            StaffAudit::log('class.mark', $c['batch_name'] . ', ' . $c['date'] . ' ' . $c['starts_at'], ['status' => $status] + ($note !== '' ? ['note' => $note] : []), $staff);
        }
        if ($status === 'done' && $chapter) {
            // Taught from a chapter: it is under way, unless already done.
            Db::run("INSERT IGNORE INTO syllabus_progress (batch_id, chapter_id, status, started_on, updated_by_id) VALUES (?, ?, 'in_progress', ?, ?)",
                [$c['batch_id'], $chapter, $c['date'], $tid]);
        }
    }

    private static ?bool $covers = null;

    /** Whether migration 051 (substitutes) has run. */
    public static function covers(): bool
    {
        if (self::$covers === null) {
            try {
                self::$covers = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_sessions' AND COLUMN_NAME = 'cover_id'");
            } catch (PDOException $e) {
                self::$covers = false;
            }
        }
        return self::$covers;
    }

    /**
     * Put a substitute on one class, or take them off (null). The admin's,
     * through lib/Leave.php's page; the batch must be theirs to plan.
     */
    public static function setCover(string $key, ?int $coverId): array
    {
        $c = self::byKey($key);
        if (!$c || !self::adminBatch((int)$c['batch_id'])) {
            throw new InvalidArgumentException('That class is no longer in the timetable.');
        }
        if ($c['status'] !== 'scheduled') {
            throw new InvalidArgumentException('That class has already been ' . ($c['status'] === 'done' ? 'taught' : 'cancelled') . '.');
        }
        if ($coverId !== null) {
            // A teacher, or an admin who teaches (2.7.0).
            if (!Db::value('SELECT 1 FROM admin_users au WHERE au.id = ? AND au.is_active = 1 AND ' . Teaching::teacherSql('au'), [$coverId])) {
                throw new InvalidArgumentException('Choose a teacher.');
            }
            if ($coverId === $c['teacher_id']) {
                $coverId = null;
            }
            if ($coverId !== null && ($why = self::clashOn($c['date'], $c['starts_at'], $c['ends_at'], 0, $coverId, null, $c['key']))) {
                throw new InvalidArgumentException($why);
            }
        }
        Db::update('class_sessions', ['cover_id' => $coverId], 'id = ?', [self::ensureSession($c)]);
        return $c;
    }

    /** The admin cancels a class (a teacher on leave with no substitute); the word reaches the students. */
    public static function adminCancel(int $adminId, string $key, string $note): void
    {
        $c = self::byKey($key);
        if (!$c || !self::adminBatch((int)$c['batch_id'])) {
            throw new InvalidArgumentException('That class is no longer in the timetable.');
        }
        $note = mb_substr(trim($note), 0, 500);
        if ($note === '') {
            throw new InvalidArgumentException('Say why it is cancelled: the students read it.');
        }
        Db::update('class_sessions', ['status' => 'cancelled', 'note' => $note, 'marked_by_id' => $adminId, 'marked_at' => date('Y-m-d H:i:s')],
            'id = ?', [self::ensureSession($c)]);
        if ($c['status'] !== 'cancelled') {
            self::tell($c, 'cancelled', $note);
        }
    }

    /**
     * Move a class to another day and time (a teacher's request the admin
     * approved, lib/ClassChange.php): the class is cancelled with a word
     * saying where it went, and a class is made at the new time for the
     * same batch, subject and teacher (its substitute, if it had one).
     * Returns the new class's id. The caller holds the transaction.
     */
    public static function moveClass(int $adminId, array $c, string $date, string $start, string $end, ?string $room): int
    {
        if (!self::adminBatch((int)$c['batch_id'])) {
            throw new InvalidArgumentException('That class is no longer in the timetable.');
        }
        if ($c['status'] !== 'scheduled') {
            throw new InvalidArgumentException('That class has already been ' . ($c['status'] === 'done' ? 'taught' : 'cancelled') . '.');
        }
        $date = self::date($date, 'The new day');
        [$start, $end] = self::times(substr($start, 0, 5), substr($end, 0, 5));
        if (!$date || strtotime($date . ' ' . $start) <= time()) {
            throw new InvalidArgumentException('Choose a new time that has not passed.');
        }
        if ($h = Calendar::ready() ? Calendar::holidayOn((int)$c['batch_id'], $date) : null) {
            throw new InvalidArgumentException('That day is a holiday (' . $h . ').');
        }
        $room = $room !== null && trim($room) !== '' ? mb_substr(trim($room), 0, 60) : $c['room'];
        $runner = $c['cover_id'] ?? $c['teacher_id'];
        if ($why = self::clashOn($date, $start, $end, (int)$c['batch_id'], $runner, $room, $c['key'])) {
            throw new InvalidArgumentException($why);
        }
        $where = date('D j M', (int)strtotime($date)) . ' at ' . self::time(substr($start, 0, 5));
        Db::update('class_sessions', ['status' => 'cancelled', 'note' => 'Moved to ' . $where . '.', 'marked_by_id' => $adminId, 'marked_at' => date('Y-m-d H:i:s')],
            'id = ?', [self::ensureSession($c)]);
        $id = Db::insert('class_sessions', [
            'slot_id' => null, 'batch_id' => $c['batch_id'], 'subject_id' => $c['subject_id'], 'teacher_id' => $runner,
            'class_date' => $date, 'starts_at' => $start, 'ends_at' => $end, 'room' => $room, 'live_link' => $c['live_link'], 'status' => 'scheduled',
            'note' => 'Moved from ' . date('D j M', (int)strtotime($c['date'])) . ' at ' . self::time($c['starts_at']) . '.', 'created_by_id' => $adminId,
        ]);
        self::tell($c, 'moved', 'Moved to ' . $where . ($room ? ', ' . $room : '') . '.', $date . ' ' . substr($start, 0, 5));
        return $id;
    }

    /**
     * The batch's students are told a class coming up was cancelled or
     * moved (Notify kind class_changed, optional). A past class is not
     * news. A mail problem never stops the change.
     */
    private static function tell(array $c, string $what, string $note, string $to = ''): void
    {
        if ($c['date'] < date('Y-m-d')) {
            return;
        }
        try {
            Notify::classChanged($c, $what, $note, $to);
        } catch (Throwable $e) {
            error_log('Class change email failed: ' . $e->getMessage());
        }
    }

    /**
     * The class's row, made now if it had none (a scheduled slot class), so
     * attendance has something to hang on (migration 050). Returns its id.
     */
    /**
     * A Zoom meeting made for a class (lib/Zoom.php, migration 057): its join
     * link becomes the class's live link, and its id finds the class when the
     * recording is ready.
     */
    public static function setZoom(array $c, string $meetingId, string $joinUrl): void
    {
        $sid = self::ensureSession($c);
        Db::update('class_sessions', ['zoom_meeting_id' => mb_substr($meetingId, 0, 30), 'live_link' => self::link($joinUrl)], 'id = ?', [$sid]);
    }

    /** The class a Zoom meeting was made for, with its batch and subject names. */
    public static function byZoomMeeting(string $meetingId): ?array
    {
        return Db::one('SELECT cs.*, b.name AS batch_name, sj.name AS subject_name FROM class_sessions cs JOIN batches b ON b.id = cs.batch_id
                          LEFT JOIN subjects sj ON sj.id = cs.subject_id WHERE cs.zoom_meeting_id = ? ORDER BY cs.id DESC LIMIT 1', [$meetingId]) ?: null;
    }

    public static function ensureSession(array $c): int
    {
        if ($c['session_id']) {
            return (int)$c['session_id'];
        }
        Db::run(
            'INSERT IGNORE INTO class_sessions (slot_id, batch_id, subject_id, teacher_id, class_date, starts_at, ends_at, room, live_link, status, created_by_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'scheduled\', NULL)',
            [$c['slot_id'], $c['batch_id'], $c['subject_id'], $c['teacher_id'], $c['date'], $c['starts_at'] . ':00', $c['ends_at'] . ':00', $c['room'], $c['live_link']]);
        return (int)Db::value('SELECT id FROM class_sessions WHERE slot_id = ? AND class_date = ?', [$c['slot_id'], $c['date']]);
    }

    /** An extra class for one of the teacher's batches. $in: batch_id, date, starts_at, ends_at, subject_id, room, live_link, topic. */
    public static function addExtra(array $staff, array $in): int
    {
        $tid = (int)$staff['id'];
        $batchId = (int)($in['batch_id'] ?? 0);
        if (!Teacher::hasBatch($tid, $batchId)) {
            throw new InvalidArgumentException('Choose one of your batches.');
        }
        $date = self::date((string)($in['date'] ?? ''), 'The day');
        if (!$date || $date < date('Y-m-d')) {
            throw new InvalidArgumentException('Choose today or a later day.');
        }
        [$start, $end] = self::times((string)($in['starts_at'] ?? ''), (string)($in['ends_at'] ?? ''));
        $subject = self::subject((int)($in['subject_id'] ?? 0));
        $mine = Teacher::subjects($tid, $batchId);
        if ($subject !== null && $mine !== null && !in_array($subject, $mine, true)) {
            throw new InvalidArgumentException('Choose a subject you teach in that batch.');
        }
        if ($h = Calendar::ready() ? Calendar::holidayOn($batchId, $date) : null) {
            throw new InvalidArgumentException('That day is a holiday (' . $h . ').');
        }
        if ($why = self::clashOn($date, $start, $end, $batchId, $tid, trim((string)($in['room'] ?? '')) ?: null)) {
            throw new InvalidArgumentException($why);
        }
        StaffAudit::log('class.extra', (string)Db::value('SELECT name FROM batches WHERE id = ?', [$batchId]) . ', ' . $date . ' ' . substr($start, 0, 5), [], $staff);
        return Db::insert('class_sessions', [
            'slot_id' => null, 'batch_id' => $batchId, 'subject_id' => $subject ?? ($mine !== null && count($mine) === 1 ? $mine[0] : null),
            'teacher_id' => $tid, 'class_date' => $date, 'starts_at' => $start, 'ends_at' => $end,
            'room' => mb_substr(trim((string)($in['room'] ?? '')), 0, 60) ?: null, 'live_link' => self::link((string)($in['live_link'] ?? '')),
            'status' => 'scheduled', 'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 500) ?: null, 'created_by_id' => $tid,
        ]);
    }

    /** Remove an extra class the teacher added, while it is not yet taught. */
    public static function deleteExtra(int $tid, int $sessionId): void
    {
        $s = Db::one('SELECT * FROM class_sessions WHERE id = ?', [$sessionId]);
        if (!$s || $s['slot_id'] !== null || (int)$s['created_by_id'] !== $tid || $s['status'] === 'done') {
            throw new InvalidArgumentException('You can remove only an extra class you added and have not yet taught.');
        }
        if (Attendance::classReady() && Db::value('SELECT 1 FROM staff_punches WHERE session_id = ?', [$sessionId])) {
            throw new InvalidArgumentException('This class has been punched: cancel it instead, with a word for the students.');
        }
        if (ClassNotes::exists($sessionId)) {
            throw new InvalidArgumentException('This class has notes for the students: delete them first, or cancel the class instead.');
        }
        Db::run('DELETE FROM class_sessions WHERE id = ?', [$sessionId]);
        StaffAudit::log('class.extra_delete', (string)Db::value('SELECT name FROM batches WHERE id = ?', [(int)$s['batch_id']]) . ', ' . $s['class_date'] . ' ' . substr((string)$s['starts_at'], 0, 5));
    }

    /** Whether the live link is open now: from LIVE_BEFORE_MIN before the start to the end, unless cancelled. */
    public static function liveOpen(array $c, ?int $now = null): bool
    {
        if (!$c['live_link'] || $c['status'] === 'cancelled') {
            return false;
        }
        $now ??= time();
        $start = strtotime($c['date'] . ' ' . $c['starts_at']);
        $end = strtotime($c['date'] . ' ' . $c['ends_at']);
        return $now >= $start - self::LIVE_BEFORE_MIN * 60 && $now <= $end;
    }

    // ---- syllabus progress ----------------------------------------------------------------------

    /**
     * The chapters of the batch's course (its subjects, or those given), each
     * with how far the batch has got. Empty when the batch has no course.
     *
     * @param list<int>|null $subjects
     */
    public static function syllabus(int $batchId, ?array $subjects = null): array
    {
        $b = Batch::find($batchId);
        if (!$b || empty($b['category'])) {
            return [];
        }
        $params = [$batchId, (string)$b['category']];
        $where = '';
        if ($subjects !== null) {
            if (!$subjects) {
                return [];
            }
            $where = ' AND c.subject_id IN (' . implode(',', array_map('intval', $subjects)) . ')';
        }
        return Db::all(
            "SELECT c.id, c.name, c.subject_id, sj.name AS subject_name, sp.status, sp.started_on, sp.done_on
               FROM chapters c LEFT JOIN subjects sj ON sj.id = c.subject_id
               LEFT JOIN syllabus_progress sp ON sp.chapter_id = c.id AND sp.batch_id = ?
              WHERE c.category = ? AND c.is_visible = 1$where
              ORDER BY sj.name, c.sort_order, c.name", $params);
    }

    /** Set a chapter's progress for a batch: in_progress, done, or '' (not started). */
    public static function setProgress(int $staffId, int $batchId, int $chapterId, string $status): void
    {
        if (!in_array($status, ['', 'in_progress', 'done'], true)) {
            throw new InvalidArgumentException('Choose not started, in progress or done.');
        }
        $b = Batch::find($batchId);
        if (!$b || !Db::value('SELECT 1 FROM chapters WHERE id = ? AND category = ?', [$chapterId, (string)($b['category'] ?? '')])) {
            throw new InvalidArgumentException('That chapter is not in the batch\'s course.');
        }
        if ($status === '') {
            Db::run('DELETE FROM syllabus_progress WHERE batch_id = ? AND chapter_id = ?', [$batchId, $chapterId]);
            return;
        }
        $today = date('Y-m-d');
        Db::run(
            'INSERT INTO syllabus_progress (batch_id, chapter_id, status, started_on, done_on, updated_by_id) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), started_on = COALESCE(started_on, VALUES(started_on)),
                                     done_on = VALUES(done_on), updated_by_id = VALUES(updated_by_id)',
            [$batchId, $chapterId, $status, $today, $status === 'done' ? $today : null, $staffId]);
    }

    /**
     * Per subject: chapters done, under way and in all, for a progress bar.
     *
     * @return list<array{subject:string,done:int,going:int,total:int}>
     */
    public static function summary(int $batchId): array
    {
        $out = [];
        foreach (self::syllabus($batchId) as $r) {
            $k = (string)($r['subject_name'] ?? 'Chapters');
            $out[$k] ??= ['subject' => $k, 'done' => 0, 'going' => 0, 'total' => 0];
            $out[$k]['total']++;
            if ($r['status'] === 'done') {
                $out[$k]['done']++;
            } elseif ($r['status'] === 'in_progress') {
                $out[$k]['going']++;
            }
        }
        return array_values($out);
    }

    // ---- helpers ----------------------------------------------------------------------------------

    /** Minutes before its start that a class reads "starting soon" (the teacher's dashboard). */
    public const SOON_MIN = 15;

    /**
     * Where a class stands at $now, for the teacher's dashboard and top bar:
     * holiday, cancelled, done (marked taught), now, soon, later, or over
     * (its time has passed and nobody marked it). Worked out, never stored.
     */
    public static function stage(array $c, ?int $now = null): string
    {
        if ($c['status'] === 'cancelled') {
            return !empty($c['holiday']) ? 'holiday' : 'cancelled';
        }
        if ($c['status'] === 'done') {
            return 'done';
        }
        $now ??= time();
        $start = strtotime($c['date'] . ' ' . $c['starts_at']);
        $end = strtotime($c['date'] . ' ' . $c['ends_at']);
        return match (true) {
            $now >= $end => 'over',
            $now >= $start => 'now',
            $now >= $start - self::SOON_MIN * 60 => 'soon',
            default => 'later',
        };
    }

    /** Of one day's classes, the one on now, else the next still to start; null when none is left. */
    public static function nowOrNext(array $classes, ?int $now = null): ?array
    {
        $now ??= time();
        foreach ($classes as $c) {
            if (in_array(self::stage($c, $now), ['now', 'soon', 'later'], true)) {
                return $c;
            }
        }
        return null;
    }

    /** The Monday of the week holding $date (Y-m-d), or of this week. */
    public static function monday(?string $date = null): string
    {
        $t = $date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) ? strtotime($date) : time();
        return date('Y-m-d', strtotime('-' . ((int)date('N', $t) - 1) . ' days', $t));
    }

    /** "9:30 am" */
    public static function time(string $hm): string
    {
        return date('g:i a', (int)strtotime('2000-01-01 ' . $hm));
    }

    /** @return array{string,string} start and end as H:i:00 */
    public static function times(string $start, string $end): array
    {
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end)) {
            throw new InvalidArgumentException('Give the start and end time.');
        }
        if ($end <= $start) {
            throw new InvalidArgumentException('The class must end after it starts.');
        }
        return [$start . ':00', $end . ':00'];
    }

    public static function date(string $v, string $what): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) {
            throw new InvalidArgumentException($what . ' does not look right.');
        }
        return $v;
    }

    private static function subject(int $id): ?int
    {
        if ($id <= 0) {
            return null;
        }
        if (!Db::value('SELECT 1 FROM subjects WHERE id = ?', [$id])) {
            throw new InvalidArgumentException('Choose a subject.');
        }
        return $id;
    }

    /** A live class link: http(s) only, or null. */
    private static function link(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (mb_strlen($v) > 500 || !filter_var($v, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $v)) {
            throw new InvalidArgumentException('The live class link must be a full address starting with https://');
        }
        return $v;
    }
}
