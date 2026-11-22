<?php

/**
 * Teachers' leave and the substitutes for their classes (Phase 3.5,
 * migration 051, decision F28). The only reader and writer of
 * staff_leaves; a class's substitute is written through
 * Timetable::setCover(), which stays the only writer of class_sessions.
 *
 * A teacher asks (kind, days, half a day, reason) and may withdraw a
 * request still waiting or an approved leave not yet begun. An admin
 * approves or refuses it with a word, then puts a substitute on each of
 * the teacher's classes in those days, or cancels the class with a word
 * for the students. A substitute runs the class: marks it, takes its
 * attendance, and its hours are theirs.
 */

declare(strict_types=1);

final class Leave
{
    public const KINDS = ['casual' => 'Casual', 'sick' => 'Sick', 'earned' => 'Earned', 'unpaid' => 'Unpaid', 'other' => 'Other'];
    public const STATUS = ['pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Refused', 'cancelled' => 'Withdrawn'];
    /** The longest one request may be. */
    public const MAX_DAYS = 60;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_leaves'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ---- the teacher -----------------------------------------------------------------------

    /** Ask for leave. $in: kind, starts_on, ends_on, half_day, reason. */
    public static function ask(array $staff, array $in): int
    {
        $sid = (int)$staff['id'];
        $kind = (string)($in['kind'] ?? 'casual');
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Choose the kind of leave.');
        }
        $from = self::date((string)($in['starts_on'] ?? ''));
        $to = self::date((string)($in['ends_on'] ?? '')) ?? $from;
        if ($from === null) {
            throw new InvalidArgumentException('Choose the first day.');
        }
        if ($to < $from) {
            throw new InvalidArgumentException('The last day comes before the first.');
        }
        if ($from < date('Y-m-d', strtotime('-7 days'))) {
            throw new InvalidArgumentException('Leave can be asked for up to a week after it was taken, not earlier.');
        }
        if ((strtotime($to) - strtotime($from)) / 86400 + 1 > self::MAX_DAYS) {
            throw new InvalidArgumentException('One request can be up to ' . self::MAX_DAYS . ' days. Ask again for the rest.');
        }
        $half = !empty($in['half_day']) ? 1 : 0;
        if ($half && $from !== $to) {
            throw new InvalidArgumentException('Half a day is for a single day.');
        }
        $reason = mb_substr(trim((string)($in['reason'] ?? '')), 0, 500);
        if ($reason === '') {
            throw new InvalidArgumentException('Give a reason: the admin reads it.');
        }
        if (Db::value("SELECT 1 FROM staff_leaves WHERE staff_id = ? AND status IN ('pending', 'approved') AND starts_on <= ? AND ends_on >= ?", [$sid, $to, $from])) {
            throw new InvalidArgumentException('You already have leave asked for or approved on some of these days.');
        }
        return Db::insert('staff_leaves', ['staff_id' => $sid, 'kind' => $kind, 'starts_on' => $from, 'ends_on' => $to,
            'half_day' => $half, 'reason' => $reason]);
    }

    /** Withdraw a request still waiting, or an approved leave not yet begun. */
    public static function withdraw(int $staffId, int $id): void
    {
        $l = self::find($id);
        if (!$l || (int)$l['staff_id'] !== $staffId
            || !($l['status'] === 'pending' || ($l['status'] === 'approved' && $l['starts_on'] > date('Y-m-d')))) {
            throw new InvalidArgumentException('That leave can no longer be withdrawn. Ask the admin.');
        }
        Db::update('staff_leaves', ['status' => 'cancelled'], 'id = ?', [$id]);
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT l.*, au.display_name AS staff_name, d.display_name AS decided_by
                          FROM staff_leaves l JOIN admin_users au ON au.id = l.staff_id
                          LEFT JOIN admin_users d ON d.id = l.decided_by_id WHERE l.id = ?', [$id]) ?: null;
    }

    /** A staff member's leave, newest first. */
    public static function of(int $staffId, int $limit = 50): array
    {
        return Db::all('SELECT l.*, d.display_name AS decided_by FROM staff_leaves l LEFT JOIN admin_users d ON d.id = l.decided_by_id
                         WHERE l.staff_id = ? ORDER BY l.starts_on DESC, l.id DESC LIMIT ' . max(1, $limit), [$staffId]);
    }

    /** Whether a staff member is on approved leave on a day. */
    public static function onLeave(int $staffId, ?string $day = null): bool
    {
        if (!self::ready()) {
            return false;
        }
        $day ??= date('Y-m-d');
        return (bool)Db::value("SELECT 1 FROM staff_leaves WHERE staff_id = ? AND status = 'approved' AND starts_on <= ? AND ends_on >= ?", [$staffId, $day, $day]);
    }

    // ---- the admin --------------------------------------------------------------------------

    /**
     * Leave for the admin: waiting first, then by first day; within their
     * branches (the staff of those branches, and staff of none).
     */
    public static function list(string $status = '', int $limit = 200): array
    {
        $params = [];
        $where = '1=1' . self::staffScope('au');
        if ($status !== '') {
            $where .= ' AND l.status = ?';
            $params[] = $status;
        }
        return Db::all("SELECT l.*, au.display_name AS staff_name, d.display_name AS decided_by
                          FROM staff_leaves l JOIN admin_users au ON au.id = l.staff_id
                          LEFT JOIN admin_users d ON d.id = l.decided_by_id
                         WHERE $where ORDER BY l.status = 'pending' DESC, l.starts_on DESC, l.id DESC LIMIT " . max(1, $limit), $params);
    }

    public static function pendingCount(): int
    {
        if (!self::ready()) {
            return 0;
        }
        return (int)Db::value("SELECT COUNT(*) FROM staff_leaves l JOIN admin_users au ON au.id = l.staff_id WHERE l.status = 'pending'" . self::staffScope('au'));
    }

    /** One leave the admin may see, or null. */
    public static function forAdmin(int $id): ?array
    {
        $l = Db::one('SELECT l.*, au.display_name AS staff_name, d.display_name AS decided_by FROM staff_leaves l JOIN admin_users au ON au.id = l.staff_id
                       LEFT JOIN admin_users d ON d.id = l.decided_by_id WHERE l.id = ?' . self::staffScope('au'), [$id]);
        return $l ?: null;
    }

    /** Approve or refuse a waiting request; refusing needs a word. */
    public static function decide(array $admin, int $id, bool $approve, string $note = ''): void
    {
        $l = self::forAdmin($id);
        if (!$l || $l['status'] !== 'pending') {
            throw new InvalidArgumentException('That request has already been decided.');
        }
        $note = mb_substr(trim($note), 0, 255);
        if (!$approve && $note === '') {
            throw new InvalidArgumentException('Say why it is refused: the teacher reads it.');
        }
        $n = Db::run("UPDATE staff_leaves SET status = ?, decided_by_id = ?, decided_at = NOW(), decision_note = ? WHERE id = ? AND status = 'pending'",
            [$approve ? 'approved' : 'rejected', (int)$admin['id'], $note ?: null, $id])->rowCount();
        if ($n === 1) {
            StaffAudit::log($approve ? 'leave.approve' : 'leave.reject', (string)$l['staff_name'] . ', ' . $l['starts_on'] . ($l['ends_on'] !== $l['starts_on'] ? ' to ' . $l['ends_on'] : ''),
                ['note' => $note ?: null], $admin);
        }
    }

    /**
     * The teacher's own classes in the leave's days (the timetable names
     * them, or they were already given to them), each with its substitute.
     * A class with no teacher named is left out: the batch's other teachers
     * run it anyway.
     */
    public static function classes(array $leave): array
    {
        $tid = (int)$leave['staff_id'];
        $batches = array_map('intval', array_merge(
            array_column(Db::all('SELECT DISTINCT batch_id FROM class_slots WHERE teacher_id = ?', [$tid]), 'batch_id'),
            array_column(Db::all('SELECT DISTINCT batch_id FROM class_sessions WHERE teacher_id = ? AND class_date BETWEEN ? AND ?',
                [$tid, $leave['starts_on'], $leave['ends_on']]), 'batch_id')));
        return array_values(array_filter(Timetable::classes($batches, (string)$leave['starts_on'], (string)$leave['ends_on']),
            static fn($c) => $c['teacher_id'] === $tid));
    }

    /** Approved days in a month ('Y-m'), half a day counting 0.5. */
    public static function daysIn(int $staffId, string $month, ?string $kind = null): float
    {
        if (!self::ready()) {
            return 0.0;
        }
        [$from, $to] = Attendance::monthRange($month);
        $days = 0.0;
        // One kind only (salaries cut 'unpaid', lib/Payroll.php), or every kind.
        $args = [$staffId, $to, $from];
        if ($kind !== null) {
            $args[] = $kind;
        }
        foreach (Db::all("SELECT starts_on, ends_on, half_day FROM staff_leaves WHERE staff_id = ? AND status = 'approved' AND starts_on <= ? AND ends_on >= ?"
            . ($kind !== null ? ' AND kind = ?' : ''), $args) as $l) {
            $a = max($from, (string)$l['starts_on']);
            $b = min($to, (string)$l['ends_on']);
            $days += (int)$l['half_day'] ? 0.5 : (strtotime($b) - strtotime($a)) / 86400 + 1;
        }
        return $days;
    }

    /** Teachers who could cover, for the admin's picker: active, within the admin's branches. */
    public static function substitutes(int $exceptId): array
    {
        return array_values(array_filter(Attendance::teachers(), static fn($t) => (int)$t['id'] !== $exceptId));
    }

    /** "2 days", "half a day" */
    public static function length(array $l): string
    {
        if ((int)$l['half_day']) {
            return 'half a day';
        }
        $n = (int)((strtotime((string)$l['ends_on']) - strtotime((string)$l['starts_on'])) / 86400) + 1;
        return $n . ' ' . ($n === 1 ? 'day' : 'days');
    }

    /** "21 Nov" or "21 to 24 Nov 2026" */
    public static function when(array $l): string
    {
        $a = strtotime((string)$l['starts_on']);
        $b = strtotime((string)$l['ends_on']);
        return $a === $b ? date('D j M Y', $a) : date('j M', $a) . ' to ' . date('j M Y', $b);
    }

    private static function staffScope(string $alias): string
    {
        $scope = Branch::scope();
        if ($scope === null) {
            return '';
        }
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        $ids = implode(',', array_map('intval', $scope));
        return " AND (NOT EXISTS (SELECT 1 FROM staff_branches sb_l WHERE sb_l.admin_user_id = $a.id)
                      OR EXISTS (SELECT 1 FROM staff_branches sb_l WHERE sb_l.admin_user_id = $a.id AND sb_l.branch_id IN ($ids)))";
    }

    private static function date(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) {
            throw new InvalidArgumentException('A day does not look right.');
        }
        return $v;
    }
}
