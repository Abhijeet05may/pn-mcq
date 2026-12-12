<?php

/**
 * Class notes (migration 099, owner's request of 11 Dec 2026): what the
 * teacher who ran a class leaves on it, a short note and up to MAX_FILES
 * photos or PDFs. The only reader and writer of class_notes.
 *
 * - Who may write is the class's runner (Timetable::mayRun(): its teacher, a
 *   substitute, an admin who teaches it), once the class has begun, never on a
 *   cancelled class or a holiday (whyNot()). One note a class (session_id is
 *   unique), changed later as needed.
 * - Students see the notes of the batches they are in now (forSessions(),
 *   student file reads through student/class_note_file.php), at once, with no
 *   review. **Parents never see them** (owner's choice), so no parent page
 *   reads this class.
 * - An admin of the batch's branch removes one with a reason (remove(), a
 *   staff_audit line). Files are deleted with the note.
 * - Teaching content, not a student's personal data: nothing here names a
 *   student, so an erased account changes nothing.
 */

declare(strict_types=1);

final class ClassNotes
{
    public const DIR = 'class_notes';
    public const MAX_FILES = 5;
    public const BODY_MAX = 2000;
    /** Photos and PDFs, by their content (rule 8). */
    public const TYPES = ['pdf', 'jpg', 'png', 'webp'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_notes'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Class notes are offered: the feature, the timetable and the table. */
    public static function on(): bool
    {
        return self::ready() && Timetable::ready() && Features::on('class_notes') && Features::on('timetable');
    }

    /** Whether this staff member may hold the part (a teacher, or an admin in the teacher panel). */
    public static function mayWrite(?array $staff = null): bool
    {
        return self::on() && StaffAccess::allows('teach.class_notes', $staff);
    }

    /** Why this teacher may not leave notes on this class, or null. */
    public static function whyNot(int $tid, array $c, ?int $now = null): ?string
    {
        $now ??= time();
        if (!Timetable::mayRun($tid, $c)) {
            return 'Only the teacher who takes this class leaves its notes.';
        }
        if (!empty($c['holiday'])) {
            return 'That day is a holiday.';
        }
        if ($c['status'] === 'cancelled') {
            return 'This class was cancelled.';
        }
        // Once it has begun: notes on a class still to come would tell the
        // students about a class that has not happened.
        if ($c['date'] . ' ' . substr((string)$c['starts_at'], 0, 5) > date('Y-m-d H:i', $now)) {
            return 'Notes go on a class once it has begun.';
        }
        return null;
    }

    // ---- writing ----------------------------------------------------------------------------------

    /**
     * Leave or change the notes of a class: the words, files kept (the
     * indexes in $keep of the files it had), and new files.
     *
     * @param list<int>   $keep  indexes of the files already on it that stay
     * @param list<array> $files PHP upload arrays
     */
    public static function save(array $staff, string $key, string $body, array $keep, array $files): int
    {
        $tid = (int)$staff['id'];
        $c = Timetable::byKey($key);
        if (!$c) {
            throw new InvalidArgumentException('That class is no longer in the timetable.');
        }
        if ($why = self::whyNot($tid, $c)) {
            throw new InvalidArgumentException($why);
        }
        $body = mb_substr(trim(str_replace("\r\n", "\n", $body)), 0, self::BODY_MAX);
        $old = $c['session_id'] ? self::forSession((int)$c['session_id']) : null;
        $had = $old ? $old['files'] : [];
        $keep = array_values(array_intersect(array_map('intval', $keep), array_keys($had)));
        $kept = array_values(array_map(static fn(int $i): array => $had[$i], $keep));
        $files = array_values(array_filter($files, static fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
        if (count($kept) + count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException('At most ' . self::MAX_FILES . ' files a class. Put several pages in one PDF.');
        }
        if ($body === '' && !$kept && !$files) {
            throw new InvalidArgumentException($old ? 'Nothing is left: use Delete notes to take them off.' : 'Write a note or add a photo or PDF.');
        }
        foreach ($files as $f) {
            if (($f['error'] ?? UPLOAD_ERR_OK) === UPLOAD_ERR_OK && is_file((string)($f['tmp_name'] ?? '')) && !in_array(Notes::detect((string)$f['tmp_name']), self::TYPES, true)) {
                throw new InvalidArgumentException('Add photos (JPG, PNG or WEBP) or PDFs only.');
            }
        }
        $stored = [];
        try {
            foreach ($files as $f) {
                $stored[] = Homework::store($f, self::TYPES, 'class-notes', self::DIR);
            }
            $all = array_merge($kept, $stored);
            $json = $all ? json_encode($all, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
            $sessionId = Timetable::ensureSession($c);
            if ($old) {
                Db::update('class_notes', ['body' => $body !== '' ? $body : null, 'files' => $json, 'teacher_id' => $tid, 'updated_at' => date('Y-m-d H:i:s')], 'id = ?', [(int)$old['id']]);
                $id = (int)$old['id'];
            } else {
                $id = (int)Db::insert('class_notes', ['session_id' => $sessionId, 'batch_id' => (int)$c['batch_id'], 'teacher_id' => $tid,
                    'body' => $body !== '' ? $body : null, 'files' => $json]);
            }
        } catch (Throwable $e) {
            foreach ($stored as $s) {
                Homework::remove($s['path'], self::DIR);
            }
            throw $e;
        }
        // Files taken off go only once the row no longer names them.
        foreach ($had as $i => $f) {
            if (!in_array($i, $keep, true)) {
                Homework::remove($f['path'], self::DIR);
            }
        }
        return $id;
    }

    /** The runner takes a class's notes off, with their files. */
    public static function delete(array $staff, string $key): void
    {
        $c = Timetable::byKey($key);
        $n = $c && $c['session_id'] ? self::forSession((int)$c['session_id']) : null;
        if (!$c || !$n) {
            throw new InvalidArgumentException('Those notes are already gone.');
        }
        if (!Timetable::mayRun((int)$staff['id'], $c)) {
            throw new InvalidArgumentException('Only the teacher who takes this class deletes its notes.');
        }
        self::drop($n);
        StaffAudit::log('classnote.delete', self::label($c), [], $staff);
    }

    /** An admin of the batch's branch removes notes, with a reason the log keeps. */
    public static function remove(array $staff, int $id, string $reason): void
    {
        $reason = mb_substr(trim($reason), 0, 300);
        if ($reason === '') {
            throw new InvalidArgumentException('Say why the notes are removed.');
        }
        $n = self::one($id);
        if (!$n || !Timetable::adminBatch((int)$n['batch_id'])) {
            throw new InvalidArgumentException('Those notes are already gone.');
        }
        self::drop($n);
        StaffAudit::log('classnote.remove', $n['batch_name'] . ', ' . date('j M Y', (int)strtotime((string)$n['class_date'])) . ' ' . substr((string)$n['starts_at'], 0, 5)
            . ($n['subject_name'] ? ' ' . $n['subject_name'] : ''), ['reason' => $reason], $staff);
    }

    private static function drop(array $n): void
    {
        Db::run('DELETE FROM class_notes WHERE id = ?', [(int)$n['id']]);
        foreach ($n['files'] as $f) {
            Homework::remove($f['path'], self::DIR);
        }
    }

    /** Before a batch is deleted: its notes' files (the rows go with the batch). */
    public static function forgetBatch(int $batchId): void
    {
        if (!self::ready()) {
            return;
        }
        foreach (Db::all('SELECT files FROM class_notes WHERE batch_id = ?', [$batchId]) as $r) {
            foreach (Homework::files($r['files']) as $f) {
                Homework::remove($f['path'], self::DIR);
            }
        }
        Db::run('DELETE FROM class_notes WHERE batch_id = ?', [$batchId]);
    }

    /** Whether a class (by its row) carries notes. */
    public static function exists(int $sessionId): bool
    {
        return self::ready() && (bool)Db::value('SELECT 1 FROM class_notes WHERE session_id = ?', [$sessionId]);
    }

    // ---- reading ----------------------------------------------------------------------------------

    private const SELECT = 'SELECT n.*, cs.class_date, cs.starts_at, cs.ends_at, cs.status, b.name AS batch_name, b.branch_id,
                                   sj.name AS subject_name, au.display_name AS teacher_name
                              FROM class_notes n JOIN class_sessions cs ON cs.id = n.session_id JOIN batches b ON b.id = n.batch_id
                              LEFT JOIN subjects sj ON sj.id = cs.subject_id LEFT JOIN admin_users au ON au.id = n.teacher_id';

    private static function shape(array $r): array
    {
        $r['files'] = Homework::files($r['files']);
        return $r;
    }

    public static function one(int $id): ?array
    {
        $r = self::ready() ? Db::one(self::SELECT . ' WHERE n.id = ?', [$id]) : null;
        return $r ? self::shape($r) : null;
    }

    public static function forSession(int $sessionId): ?array
    {
        $r = self::ready() ? Db::one(self::SELECT . ' WHERE n.session_id = ?', [$sessionId]) : null;
        return $r ? self::shape($r) : null;
    }

    /**
     * The notes of these classes, by session id. The caller has the classes
     * from Timetable (a student's: their batches now; a teacher's: theirs).
     *
     * @param list<int> $sessionIds
     * @return array<int,array>
     */
    public static function forSessions(array $sessionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sessionIds))));
        if (!$ids || !self::ready()) {
            return [];
        }
        $out = [];
        foreach (Db::all(self::SELECT . ' WHERE n.session_id IN (' . implode(',', $ids) . ')') as $r) {
            $out[(int)$r['session_id']] = self::shape($r);
        }
        return $out;
    }

    /** The notes of a list of classes, by session id (the classes' own session ids). */
    public static function forClasses(array $classes): array
    {
        return self::forSessions(array_map(static fn(array $c) => (int)($c['session_id'] ?? 0), $classes));
    }

    /** Notes of the student's batches (now) since a time, newest first: for the inbox. */
    public static function recentFor(int $sid, string $since, int $limit = 10): array
    {
        $batches = Batch::idsOf($sid);
        if (!$batches || !self::ready()) {
            return [];
        }
        return array_map([self::class, 'shape'], Db::all(self::SELECT . ' WHERE n.batch_id IN (' . implode(',', array_map('intval', $batches)) . ')
            AND n.updated_at >= ? ORDER BY n.updated_at DESC LIMIT ' . max(1, $limit), [$since]));
    }

    /** The admin's list: notes of their branches' batches, newest first, PER_PAGE a page. */
    public const PER_PAGE = 30;

    public static function adminList(int $batchId = 0, int $page = 1): array
    {
        if (!self::ready()) {
            return ['rows' => [], 'total' => 0];
        }
        $where = '1=1' . Branch::andIn('b');
        $args = [];
        if ($batchId > 0) {
            $where .= ' AND n.batch_id = ?';
            $args[] = $batchId;
        }
        $total = (int)Db::value("SELECT COUNT(*) FROM class_notes n JOIN batches b ON b.id = n.batch_id WHERE $where", $args);
        $rows = Db::all(self::SELECT . " WHERE $where ORDER BY cs.class_date DESC, cs.starts_at DESC, n.id DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . (max(1, $page) - 1) * self::PER_PAGE, $args);
        return ['rows' => array_map([self::class, 'shape'], $rows), 'total' => $total];
    }

    /** "JEE Morning, Fri 12 Dec 9:30 Physics" */
    public static function label(array $c): string
    {
        return trim($c['batch_name'] . ', ' . date('D j M', (int)strtotime((string)$c['date'])) . ' ' . $c['starts_at'] . ' ' . ($c['subject_name'] ?? ''));
    }

    // ---- files ------------------------------------------------------------------------------------

    /**
     * One file of a note for whoever is asking, or null: a student in its
     * batch now, a teacher on duty in it or who ran the class, an admin of its
     * branch. Parents are never asked.
     *
     * @param array{kind:string,id:int} $viewer kind student, teacher or admin
     */
    public static function file(array $viewer, int $id, int $i): ?array
    {
        $n = self::one($id);
        $f = $n['files'][$i] ?? null;
        if (!$n || !$f) {
            return null;
        }
        $batch = (int)$n['batch_id'];
        $ok = match ($viewer['kind']) {
            'student' => in_array($batch, Batch::idsOf((int)$viewer['id']), true),
            'teacher' => Teacher::hasBatch((int)$viewer['id'], $batch) || (int)$n['teacher_id'] === (int)$viewer['id']
                || (bool)Db::value('SELECT 1 FROM class_sessions WHERE id = ? AND (teacher_id = ? OR cover_id = ?)', [(int)$n['session_id'], (int)$viewer['id'], (int)$viewer['id']]),
            'admin' => Timetable::adminBatch($batch) !== null,
            default => false,
        };
        return $ok ? $f : null;
    }

    public static function send(array $f, bool $inline): void
    {
        Homework::send($f['path'], $f['name'], $f['ext'], $inline, self::DIR);
    }
}
