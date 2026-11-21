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
        if ($from && $to && $to < $from) {
            throw new InvalidArgumentException('The last day comes before the first.');
        }
        $teacher = (int)($in['teacher_id'] ?? 0);
        if ($teacher > 0 && !Db::value("SELECT 1 FROM admin_users WHERE id = ? AND role = 'teacher'", [$teacher])) {
            throw new InvalidArgumentException('Choose a teacher.');
        }
        $row = [
            'weekday' => $day, 'starts_at' => $start, 'ends_at' => $end,
            'subject_id' => self::subject((int)($in['subject_id'] ?? 0)), 'teacher_id' => $teacher ?: null,
            'room' => mb_substr(trim((string)($in['room'] ?? '')), 0, 60) ?: null,
            'live_link' => self::link((string)($in['live_link'] ?? '')),
            'valid_from' => $from, 'valid_to' => $to, 'is_active' => empty($in['is_active']) ? 0 : 1,
        ];
        if ($id > 0) {
            Db::update('class_slots', $row, 'id = ?', [$id]);
            return $id;
        }
        return Db::insert('class_slots', $row + ['batch_id' => $batchId, 'created_by_id' => $staffId]);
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
                    'zoom_meeting_id' => null,
                ];
            }
        }
        foreach ($known as $k => $s) {
            if (!isset($used[$k])) {
                $out[] = self::fromSession($s);
            }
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
            'zoom_meeting_id' => $s['zoom_meeting_id'] ?? null,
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
            if (!Db::value("SELECT 1 FROM admin_users WHERE id = ? AND role = 'teacher' AND is_active = 1", [$coverId])) {
                throw new InvalidArgumentException('Choose a teacher.');
            }
            if ($coverId === $c['teacher_id']) {
                $coverId = null;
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
        Db::run('DELETE FROM class_sessions WHERE id = ?', [$sessionId]);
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
    private static function times(string $start, string $end): array
    {
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end)) {
            throw new InvalidArgumentException('Give the start and end time.');
        }
        if ($end <= $start) {
            throw new InvalidArgumentException('The class must end after it starts.');
        }
        return [$start . ':00', $end . ':00'];
    }

    private static function date(string $v, string $what): ?string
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
