<?php

/**
 * Teachers' requests to move one of their classes or to have a substitute
 * for it (Phase 10.1, migration 066, decision F41: the admin always
 * decides). The only reader and writer of class_requests; the class
 * itself changes only through lib/Timetable.php (moveClass(), setCover()).
 *
 * - A teacher asks only for a class they run (Timetable::mayRun()), still
 *   scheduled and not yet begun; one open request per class. They may
 *   withdraw it while it waits.
 * - The admin (kept to their branches through the class's batch) approves
 *   or refuses with a word. Approving applies the change in the same
 *   transaction: a move cancels the class with a word saying where it went
 *   and makes the class at the new time; a substitute is put on the class.
 *   A clash refuses the approval and leaves the request waiting.
 * - Every decision is a staff_audit line.
 */

declare(strict_types=1);

final class ClassChange
{
    public const KINDS = ['reschedule' => 'Move the class', 'substitute' => 'A substitute'];
    public const STATUS = ['pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Refused', 'cancelled' => 'Withdrawn'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_requests'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /**
     * A teacher asks. $in: kind, reason; for a move new_date, new_starts_at,
     * new_ends_at, new_room; for a substitute cover_id (0: the admin picks).
     */
    public static function ask(array $staff, string $key, array $in): int
    {
        if (!self::ready()) {
            throw new InvalidArgumentException('Requests need the database update (migration 066).');
        }
        $tid = (int)$staff['id'];
        $c = Timetable::byKey($key);
        if (!$c || !Timetable::mayRun($tid, $c)) {
            throw new InvalidArgumentException('That class is not one of yours.');
        }
        if ($c['status'] !== 'scheduled' || strtotime($c['date'] . ' ' . $c['starts_at']) <= time()) {
            throw new InvalidArgumentException('Ask only for a class still to come.');
        }
        $kind = (string)($in['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Choose to move the class or to have a substitute.');
        }
        $reason = mb_substr(trim((string)($in['reason'] ?? '')), 0, 500);
        if ($reason === '') {
            throw new InvalidArgumentException('Say why: the admin reads it.');
        }
        $row = ['staff_id' => $tid, 'kind' => $kind, 'reason' => $reason];
        if ($kind === 'reschedule') {
            $date = Timetable::date((string)($in['new_date'] ?? ''), 'The new day');
            [$start, $end] = Timetable::times((string)($in['new_starts_at'] ?? ''), (string)($in['new_ends_at'] ?? ''));
            if (!$date || strtotime($date . ' ' . $start) <= time()) {
                throw new InvalidArgumentException('Choose a new day and time that has not passed.');
            }
            $room = mb_substr(trim((string)($in['new_room'] ?? '')), 0, 60) ?: null;
            // Checked now so the teacher knows at once; checked again when the admin approves.
            if ($why = Timetable::clashOn($date, $start, $end, (int)$c['batch_id'], $c['cover_id'] ?? $c['teacher_id'], $room ?? $c['room'], $c['key'])) {
                throw new InvalidArgumentException($why);
            }
            $row += ['new_date' => $date, 'new_starts_at' => $start, 'new_ends_at' => $end, 'new_room' => $room];
        } else {
            $cover = (int)($in['cover_id'] ?? 0);
            if ($cover > 0 && ($cover === $tid || !Db::value('SELECT 1 FROM admin_users au WHERE au.id = ? AND au.is_active = 1 AND ' . Teaching::teacherSql('au'), [$cover]))) {
                throw new InvalidArgumentException('Choose another teacher, or leave it to the admin.');
            }
            $row['cover_id'] = $cover ?: null;
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $sid = Timetable::ensureSession($c);
            if (Db::value("SELECT 1 FROM class_requests WHERE session_id = ? AND status = 'pending' FOR UPDATE", [$sid])) {
                throw new InvalidArgumentException('A request for this class is already waiting.');
            }
            $id = Db::insert('class_requests', $row + ['session_id' => $sid]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    /** The teacher withdraws their own request while it waits. */
    public static function withdraw(int $tid, int $id): void
    {
        if (Db::run("UPDATE class_requests SET status = 'cancelled' WHERE id = ? AND staff_id = ? AND status = 'pending'", [$id, $tid])->rowCount() !== 1) {
            throw new InvalidArgumentException('That request has already been decided.');
        }
    }

    private const SELECT = "SELECT r.*, cs.class_date, cs.starts_at, cs.ends_at, cs.status AS class_status, cs.batch_id, b.name AS batch_name,
                                   sj.name AS subject_name, au.display_name AS staff_name, cv.display_name AS cover_name, d.display_name AS decided_by
                              FROM class_requests r JOIN class_sessions cs ON cs.id = r.session_id JOIN batches b ON b.id = cs.batch_id
                              LEFT JOIN subjects sj ON sj.id = cs.subject_id
                              JOIN admin_users au ON au.id = r.staff_id
                              LEFT JOIN admin_users cv ON cv.id = r.cover_id
                              LEFT JOIN admin_users d ON d.id = r.decided_by_id";

    /** A teacher's own requests, newest first. */
    public static function of(int $tid, int $limit = 30): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all(self::SELECT . ' WHERE r.staff_id = ? ORDER BY r.id DESC LIMIT ' . max(1, $limit), [$tid]);
    }

    /** Requests for the admin, within their branches (waiting first); '' for every status. */
    public static function list(string $status = 'pending', int $limit = 100): array
    {
        if (!self::ready()) {
            return [];
        }
        $params = [];
        $where = '1=1' . Branch::andIn('b');
        if ($status !== '') {
            $where .= ' AND r.status = ?';
            $params[] = $status;
        }
        return Db::all(self::SELECT . " WHERE $where ORDER BY r.status = 'pending' DESC, r.id DESC LIMIT " . max(1, $limit), $params);
    }

    public static function pendingCount(): int
    {
        if (!self::ready()) {
            return 0;
        }
        return (int)Db::value("SELECT COUNT(*) FROM class_requests r JOIN class_sessions cs ON cs.id = r.session_id JOIN batches b ON b.id = cs.batch_id
                                WHERE r.status = 'pending'" . Branch::andIn('b'));
    }

    /**
     * The admin decides. Approving applies the change; $coverId (a
     * substitute request) replaces the teacher's suggestion. A refusal
     * needs a word.
     */
    public static function decide(array $admin, int $id, bool $approve, string $note = '', int $coverId = 0): void
    {
        $r = Db::one(self::SELECT . ' WHERE r.id = ?' . Branch::andIn('b'), [$id]);
        if (!$r || $r['status'] !== 'pending') {
            throw new InvalidArgumentException('That request has already been decided.');
        }
        $note = mb_substr(trim($note), 0, 255);
        if (!$approve && $note === '') {
            throw new InvalidArgumentException('Say why it is refused: the teacher reads it.');
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            // Claimed with one UPDATE, so two admins pressing at once apply it once.
            $claimed = Db::run("UPDATE class_requests SET status = ?, decided_by_id = ?, decided_at = NOW(), decision_note = ? WHERE id = ? AND status = 'pending'",
                [$approve ? 'approved' : 'rejected', (int)$admin['id'], $note ?: null, $id])->rowCount();
            if ($claimed !== 1) {
                throw new InvalidArgumentException('That request has already been decided.');
            }
            $what = '';
            if ($approve) {
                $c = Timetable::byKey('session-' . (int)$r['session_id']);
                if (!$c || $c['status'] !== 'scheduled') {
                    throw new InvalidArgumentException('That class has already been taught or cancelled.');
                }
                if ($r['kind'] === 'reschedule') {
                    $new = Timetable::moveClass((int)$admin['id'], $c, (string)$r['new_date'], (string)$r['new_starts_at'], (string)$r['new_ends_at'], $r['new_room']);
                    Db::update('class_requests', ['new_session_id' => $new], 'id = ?', [$id]);
                    $what = 'Moved to ' . $r['new_date'] . ' ' . substr((string)$r['new_starts_at'], 0, 5);
                } else {
                    $cover = $coverId > 0 ? $coverId : (int)($r['cover_id'] ?? 0);
                    if ($cover <= 0 || $cover === (int)$r['staff_id']) {
                        throw new InvalidArgumentException('Choose the substitute.');
                    }
                    Timetable::setCover($c['key'], $cover);
                    Db::update('class_requests', ['cover_id' => $cover], 'id = ?', [$id]);
                    $what = 'Substitute: ' . (string)Db::value('SELECT display_name FROM admin_users WHERE id = ?', [$cover]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        StaffAudit::log($approve ? 'classreq.approve' : 'classreq.reject',
            $r['staff_name'] . ': ' . $r['batch_name'] . ', ' . $r['class_date'] . ' ' . substr((string)$r['starts_at'], 0, 5),
            ['kind' => $r['kind'], 'note' => $approve ? ($what . ($note !== '' ? ' · ' . $note : '')) : $note], $admin);
    }

    /** "Mon 24 Nov, 10:00 am" of the class asked about. */
    public static function when(array $r): string
    {
        return date('D j M', (int)strtotime((string)$r['class_date'])) . ', ' . Timetable::time(substr((string)$r['starts_at'], 0, 5));
    }

    /** What was asked, in words. */
    public static function asked(array $r): string
    {
        if ($r['kind'] === 'reschedule') {
            return 'Move to ' . date('D j M', (int)strtotime((string)$r['new_date'])) . ', ' . Timetable::time(substr((string)$r['new_starts_at'], 0, 5))
                . ' – ' . Timetable::time(substr((string)$r['new_ends_at'], 0, 5)) . ($r['new_room'] ? ', ' . $r['new_room'] : '');
        }
        return 'A substitute' . ($r['cover_name'] ? ': ' . $r['cover_name'] : '');
    }
}
