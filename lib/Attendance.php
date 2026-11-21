<?php

/**
 * Attendance (Phase 3, migration 050): a teacher's punch in and out with
 * the phone's location (decision F24), students' attendance in each class,
 * the corrections a teacher asks the admin for, and teaching hours. The
 * only reader and writer of staff_punches, student_attendance and
 * attendance_requests.
 *
 * - A punch without a location is allowed and kept as "no location", so a
 *   phone with location off never stops a teacher; the admin sees it.
 *   Outside the branch's radius is kept too, as "outside". The location
 *   itself is cleared after Privacy::PUNCH_LOCATION_MONTHS (Retention).
 * - Students' attendance is marked by whoever runs the class
 *   (Timetable::mayRun()), on its day and EDIT_DAYS after; later, only an
 *   approved request changes it.
 * - Teaching hours are the classes a teacher marked taught; time at work is
 *   the first punch in to the last punch out of each day.
 */

declare(strict_types=1);

final class Attendance
{
    /** Days after a class its teacher may still change its attendance. */
    public const EDIT_DAYS = 2;
    /** Days back a teacher may ask for a forgotten punch. */
    public const PUNCH_BACK_DAYS = 31;
    public const STATUS = ['present' => 'Present', 'absent' => 'Absent', 'late' => 'Late', 'excused' => 'Excused'];
    public const PLACES = ['inside' => 'At the branch', 'outside' => 'Away from the branch', 'no_location' => 'No location',
        'no_branch' => 'No branch to check', 'correction' => 'Added by correction'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance_requests'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ---- the punch ------------------------------------------------------------------------------

    /**
     * Punch in or out now. $lat/$lng/$acc from the phone, or null when it
     * gave none ($note says why). Returns the row written.
     */
    public static function punch(array $staff, string $kind, ?float $lat, ?float $lng, ?int $acc, string $note = ''): array
    {
        $sid = (int)$staff['id'];
        if (!in_array($kind, ['in', 'out'], true)) {
            throw new InvalidArgumentException('Punch in or punch out.');
        }
        $last = self::lastToday($sid);
        if ($kind === 'in' && $last && $last['kind'] === 'in') {
            throw new InvalidArgumentException('You are already punched in. Punch out when you leave.');
        }
        if ($kind === 'out' && (!$last || $last['kind'] !== 'in')) {
            throw new InvalidArgumentException('Punch in first. Forgot this morning? Ask for a correction below.');
        }
        if ($lat !== null && ($lat < -90 || $lat > 90 || $lng === null || $lng < -180 || $lng > 180)) {
            $lat = $lng = null;
        }
        $row = ['staff_id' => $sid, 'kind' => $kind, 'punched_at' => date('Y-m-d H:i:s'),
            'latitude' => $lat, 'longitude' => $lat !== null ? $lng : null, 'accuracy_m' => $lat !== null && $acc !== null ? max(0, min($acc, 100000)) : null,
            'note' => mb_substr(trim($note), 0, 255) ?: null, 'ip_address' => client_ip() ?: null,
            'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null];
        $row += self::place($sid, $lat, $lng, $acc);
        $row['id'] = Db::insert('staff_punches', $row);
        return $row;
    }

    /**
     * Where a punch was: the nearest of the staff member's branches (or of
     * every branch) that has a location, and whether it was within its
     * radius. The phone's own accuracy is given up to 100 m of benefit.
     *
     * @return array{branch_id:?int,distance_m:?int,place:string}
     */
    public static function place(int $staffId, ?float $lat, ?float $lng, ?int $acc): array
    {
        if ($lat === null || $lng === null) {
            return ['branch_id' => null, 'distance_m' => null, 'place' => 'no_location'];
        }
        $branches = [];
        if (Branch::ready()) {
            $mine = Branch::ofStaff($staffId);
            foreach (Branch::all(true) as $b) {
                if ($b['latitude'] !== null && $b['longitude'] !== null && (!$mine || in_array((int)$b['id'], $mine, true))) {
                    $branches[] = $b;
                }
            }
        }
        $best = null;
        foreach ($branches as $b) {
            $d = Branch::distanceM($lat, $lng, (float)$b['latitude'], (float)$b['longitude']);
            if ($best === null || $d < $best[1]) {
                $best = [$b, $d];
            }
        }
        if ($best === null) {
            return ['branch_id' => null, 'distance_m' => null, 'place' => 'no_branch'];
        }
        [$b, $d] = $best;
        $slack = min(max(0, (int)$acc), 100);
        return ['branch_id' => (int)$b['id'], 'distance_m' => (int)round($d),
            'place' => $d - $slack <= (int)$b['radius_m'] ? 'inside' : 'outside'];
    }

    public static function lastToday(int $staffId): ?array
    {
        return Db::one('SELECT * FROM staff_punches WHERE staff_id = ? AND punched_at >= CURDATE() ORDER BY punched_at DESC, id DESC LIMIT 1', [$staffId]) ?: null;
    }

    /** One staff member's punches between two days (Y-m-d, both included), newest first. */
    public static function punches(int $staffId, string $from, string $to): array
    {
        return Db::all('SELECT p.*, b.name AS branch_name FROM staff_punches p LEFT JOIN branches b ON b.id = p.branch_id
                         WHERE p.staff_id = ? AND p.punched_at >= ? AND p.punched_at < ? + INTERVAL 1 DAY ORDER BY p.punched_at DESC, p.id DESC',
            [$staffId, $from, $to]);
    }

    /**
     * Every teacher's punches for the admin, between two days; $flagged
     * keeps those away from the branch or without a location.
     */
    public static function punchesForAdmin(string $from, string $to, int $staffId = 0, bool $flagged = false): array
    {
        $params = [$from, $to];
        $where = 'p.punched_at >= ? AND p.punched_at < ? + INTERVAL 1 DAY' . self::staffScope('au');
        if ($staffId > 0) {
            $where .= ' AND p.staff_id = ?';
            $params[] = $staffId;
        }
        if ($flagged) {
            $where .= " AND p.place IN ('outside', 'no_location')";
        }
        return Db::all("SELECT p.*, au.display_name AS staff_name, b.name AS branch_name
                          FROM staff_punches p JOIN admin_users au ON au.id = p.staff_id
                          LEFT JOIN branches b ON b.id = p.branch_id
                         WHERE $where ORDER BY p.punched_at DESC, p.id DESC LIMIT 500", $params);
    }

    /**
     * An admin kept to some branches sees staff of those branches, and
     * staff who belong to none (who work at every branch).
     */
    private static function staffScope(string $alias): string
    {
        $scope = Branch::scope();
        if ($scope === null) {
            return '';
        }
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        $ids = implode(',', array_map('intval', $scope));
        return " AND (NOT EXISTS (SELECT 1 FROM staff_branches sb_s WHERE sb_s.admin_user_id = $a.id)
                      OR EXISTS (SELECT 1 FROM staff_branches sb_s WHERE sb_s.admin_user_id = $a.id AND sb_s.branch_id IN ($ids)))";
    }

    /** Teachers an admin may see, for pickers and reports. */
    public static function teachers(): array
    {
        return Db::all("SELECT au.id, au.display_name FROM admin_users au WHERE au.role = 'teacher' AND au.is_active = 1" . self::staffScope('au') . ' ORDER BY au.display_name');
    }

    // ---- students' attendance --------------------------------------------------------------------

    /** Why this teacher cannot mark this class's attendance now, or null when they may. */
    public static function whyNotMark(int $tid, ?array $c): ?string
    {
        if (!$c || !Timetable::mayRun($tid, $c)) {
            return 'That class is not one of yours.';
        }
        if ($c['status'] === 'cancelled') {
            return 'The class was cancelled.';
        }
        if ($c['date'] > date('Y-m-d')) {
            return 'Attendance is taken on the day of the class.';
        }
        if ($c['date'] < date('Y-m-d', strtotime('-' . self::EDIT_DAYS . ' days'))) {
            return 'More than ' . self::EDIT_DAYS . ' days have passed: ask the admin for a correction instead.';
        }
        return null;
    }

    /** The batch's students now, each with their mark for this class (or null). Name and roll only (F8). */
    public static function roster(array $c): array
    {
        $sessionId = $c['session_id'] ?: 0;
        return Db::all(
            'SELECT s.id, s.name, s.roll_no, sa.status, sa.marked_at
               FROM student_batches sb JOIN students s ON s.id = sb.student_id AND s.deleted_at IS NULL
               LEFT JOIN student_attendance sa ON sa.session_id = ? AND sa.student_id = s.id
              WHERE sb.batch_id = ? AND sb.left_at IS NULL ORDER BY s.name, s.roll_no', [$sessionId, $c['batch_id']]);
    }

    /**
     * Mark a class: $marks is student id => status, for students of the
     * batch now. Returns how many were written.
     */
    public static function mark(array $staff, string $key, array $marks): int
    {
        $tid = (int)$staff['id'];
        $c = Timetable::byKey($key);
        $why = self::whyNotMark($tid, $c);
        if ($why !== null) {
            throw new InvalidArgumentException($why);
        }
        $in = array_column(self::roster($c), 'id');
        $in = array_flip(array_map('intval', $in));
        $session = Timetable::ensureSession($c);
        $n = 0;
        foreach ($marks as $sid => $status) {
            $sid = (int)$sid;
            if (!isset($in[$sid]) || !isset(self::STATUS[$status])) {
                continue;
            }
            $before = Db::value('SELECT status FROM student_attendance WHERE session_id = ? AND student_id = ?', [$session, $sid]);
            self::write($session, $sid, (string)$status, $tid);
            if ($status === 'absent' && $before !== 'absent') {
                self::tellParents($session, $sid, $c);
            }
            $n++;
        }
        return $n;
    }

    /**
     * A student newly marked absent: an email to each parent with an
     * account (lib/Guardian.php), once per class. Never stops the marking.
     */
    private static function tellParents(int $session, int $student, array $c): void
    {
        try {
            if (!Features::on('parents') || !Guardian::ready()) {
                return;
            }
            $child = (string)Db::value('SELECT name FROM students WHERE id = ?', [$student]);
            $class = 'the ' . (!empty($c['subject_name']) ? $c['subject_name'] . ' ' : '') . 'class of ' . ($c['batch_name'] ?? 'the batch') . ' on ' . date('D j M', (int)strtotime((string)$c['date']))
                . (!empty($c['starts_at']) ? ' at ' . date('g:i a', (int)strtotime((string)$c['starts_at'])) : '');
            foreach (Guardian::emailsOf($student) as $p) {
                Notify::absentAlert((string)$p['email'], (string)$p['name'], $child, $class, 'absent:' . $session . ':' . $student);
                // By SMS or WhatsApp too, where the owner switched it on (lib/Messaging.php).
                if (!empty($p['phone']) && Messaging::on()) {
                    Messaging::absentAlert((string)$p['phone'], $child, $class);
                }
            }
        } catch (Throwable $e) {
            error_log('absent alert: ' . $e->getMessage());
        }
    }

    private static function write(int $session, int $student, string $status, int $by): void
    {
        Db::run('INSERT INTO student_attendance (session_id, student_id, status, marked_by_id, marked_at) VALUES (?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE status = VALUES(status), marked_by_id = VALUES(marked_by_id), marked_at = VALUES(marked_at)',
            [$session, $student, $status, $by]);
    }

    /**
     * A student's attendance in each of their batches: classes marked,
     * attended (present or late) and the share. Excused classes do not count.
     *
     * @return list<array{batch_id:int,batch_name:string,marked:int,attended:int,absent:int,pct:?int}>
     */
    public static function studentSummary(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = Db::all(
            "SELECT b.id AS batch_id, b.name AS batch_name,
                    SUM(sa.status <> 'excused') AS marked, SUM(sa.status IN ('present','late')) AS attended, SUM(sa.status = 'absent') AS absent
               FROM student_attendance sa JOIN class_sessions cs ON cs.id = sa.session_id JOIN batches b ON b.id = cs.batch_id
              WHERE sa.student_id = ? GROUP BY b.id, b.name ORDER BY b.name", [$sid]);
        foreach ($rows as &$r) {
            $r['marked'] = (int)$r['marked'];
            $r['attended'] = (int)$r['attended'];
            $r['absent'] = (int)$r['absent'];
            $r['pct'] = $r['marked'] > 0 ? (int)round(100 * $r['attended'] / $r['marked']) : null;
        }
        return $rows;
    }

    /** session id => status, for one student, to show on their timetable. */
    public static function studentMarks(int $sid, string $from, string $to): array
    {
        if (!self::ready()) {
            return [];
        }
        return array_column(Db::all('SELECT sa.session_id, sa.status FROM student_attendance sa JOIN class_sessions cs ON cs.id = sa.session_id
                                      WHERE sa.student_id = ? AND cs.class_date BETWEEN ? AND ?', [$sid, $from, $to]), 'status', 'session_id');
    }

    /** Every student of a batch between two days: classes marked, attended, absent, share. */
    public static function batchSummary(int $batchId, string $from, string $to): array
    {
        $rows = Db::all(
            "SELECT s.id, s.name, s.roll_no,
                    COALESCE(SUM(sa.status <> 'excused'), 0) AS marked, COALESCE(SUM(sa.status IN ('present','late')), 0) AS attended,
                    COALESCE(SUM(sa.status = 'absent'), 0) AS absent
               FROM student_batches sb JOIN students s ON s.id = sb.student_id AND s.deleted_at IS NULL
               LEFT JOIN class_sessions cs ON cs.batch_id = sb.batch_id AND cs.class_date BETWEEN ? AND ?
               LEFT JOIN student_attendance sa ON sa.session_id = cs.id AND sa.student_id = s.id
              WHERE sb.batch_id = ? AND sb.left_at IS NULL
              GROUP BY s.id, s.name, s.roll_no ORDER BY s.name, s.roll_no", [$from, $to, $batchId]);
        foreach ($rows as &$r) {
            $r['pct'] = (int)$r['marked'] > 0 ? (int)round(100 * (int)$r['attended'] / (int)$r['marked']) : null;
        }
        return $rows;
    }

    // ---- corrections ---------------------------------------------------------------------------------

    /** A teacher asks for a punch they forgot. $at: Y-m-d\TH:i. */
    public static function askPunch(array $staff, string $kind, string $at, string $reason): int
    {
        if (!in_array($kind, ['in', 'out'], true)) {
            throw new InvalidArgumentException('Choose punch in or punch out.');
        }
        $t = DateTime::createFromFormat('Y-m-d\TH:i', $at);
        if (!$t || $t->getTimestamp() > time() || $t->getTimestamp() < strtotime('-' . self::PUNCH_BACK_DAYS . ' days')) {
            throw new InvalidArgumentException('Choose a time in the last ' . self::PUNCH_BACK_DAYS . ' days, not in the future.');
        }
        return Db::insert('attendance_requests', ['staff_id' => (int)$staff['id'], 'kind' => 'punch', 'punch_kind' => $kind,
            'punch_at' => $t->format('Y-m-d H:i:00'), 'reason' => self::reason($reason)]);
    }

    /** A teacher asks to change a student's attendance in one of their classes after the days they may. */
    public static function askStudent(array $staff, string $key, int $studentId, string $status, string $reason): int
    {
        $tid = (int)$staff['id'];
        $c = Timetable::byKey($key);
        if (!$c || !Timetable::mayRun($tid, $c) || $c['status'] === 'cancelled' || $c['date'] > date('Y-m-d')) {
            throw new InvalidArgumentException('That class is not one of yours.');
        }
        if (!isset(self::STATUS[$status])) {
            throw new InvalidArgumentException('Choose present, absent, late or excused.');
        }
        if (!in_array($studentId, array_map('intval', array_column(self::roster($c), 'id')), true)) {
            throw new InvalidArgumentException('That student is not in the batch.');
        }
        return Db::insert('attendance_requests', ['staff_id' => $tid, 'kind' => 'student', 'session_id' => Timetable::ensureSession($c),
            'student_id' => $studentId, 'new_status' => $status, 'reason' => self::reason($reason)]);
    }

    private static function reason(string $r): string
    {
        $r = mb_substr(trim($r), 0, 500);
        if ($r === '') {
            throw new InvalidArgumentException('Say why: the admin reads it.');
        }
        return $r;
    }

    /** A teacher's own requests, newest first. */
    public static function requestsOf(int $staffId, int $limit = 30): array
    {
        return Db::all('SELECT r.*, s.name AS student_name, cs.class_date FROM attendance_requests r
                          LEFT JOIN students s ON s.id = r.student_id LEFT JOIN class_sessions cs ON cs.id = r.session_id
                         WHERE r.staff_id = ? ORDER BY r.id DESC LIMIT ' . max(1, $limit), [$staffId]);
    }

    /** Requests for the admin (waiting first), within their branches. */
    public static function requests(string $status = 'pending', int $limit = 200): array
    {
        $params = [];
        $where = '1=1' . self::staffScope('au');
        if ($status !== '') {
            $where .= ' AND r.status = ?';
            $params[] = $status;
        }
        return Db::all("SELECT r.*, au.display_name AS staff_name, s.name AS student_name, s.roll_no, cs.class_date, cs.starts_at, b.name AS batch_name,
                               d.display_name AS decided_by
                          FROM attendance_requests r JOIN admin_users au ON au.id = r.staff_id
                          LEFT JOIN students s ON s.id = r.student_id
                          LEFT JOIN class_sessions cs ON cs.id = r.session_id LEFT JOIN batches b ON b.id = cs.batch_id
                          LEFT JOIN admin_users d ON d.id = r.decided_by_id
                         WHERE $where ORDER BY r.status = 'pending' DESC, r.id DESC LIMIT " . max(1, $limit), $params);
    }

    public static function pendingCount(): int
    {
        if (!self::ready()) {
            return 0;
        }
        return (int)Db::value("SELECT COUNT(*) FROM attendance_requests r JOIN admin_users au ON au.id = r.staff_id WHERE r.status = 'pending'" . self::staffScope('au'));
    }

    /** The admin approves (and so applies) or refuses a request. */
    public static function decide(array $admin, int $id, bool $approve, string $note = ''): void
    {
        $r = Db::one("SELECT r.* FROM attendance_requests r JOIN admin_users au ON au.id = r.staff_id WHERE r.id = ?" . self::staffScope('au'), [$id]);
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
            $claimed = Db::run("UPDATE attendance_requests SET status = ?, decided_by_id = ?, decided_at = NOW(), decision_note = ? WHERE id = ? AND status = 'pending'",
                [$approve ? 'approved' : 'rejected', (int)$admin['id'], $note ?: null, $id])->rowCount();
            if ($claimed === 1 && $approve) {
                if ($r['kind'] === 'punch') {
                    Db::insert('staff_punches', ['staff_id' => (int)$r['staff_id'], 'kind' => $r['punch_kind'], 'punched_at' => $r['punch_at'],
                        'place' => 'correction', 'note' => mb_substr('Approved: ' . $r['reason'], 0, 255)]);
                } else {
                    self::write((int)$r['session_id'], (int)$r['student_id'], (string)$r['new_status'], (int)$r['staff_id']);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        StaffAudit::log($approve ? 'attendance.approve' : 'attendance.reject', 'request #' . $id,
            ['note' => $approve ? ($note ?: null) : $note, 'kind' => $r['kind']], $admin);
    }

    // ---- hours ----------------------------------------------------------------------------------------

    /**
     * One teacher's month ('Y-m'): classes they marked taught and their
     * minutes, and each day's first punch in to last punch out.
     *
     * @return array{classes:int,class_minutes:int,days:list<array{day:string,in:?string,out:?string,minutes:int,flags:int}>,work_minutes:int,leave_days:float}
     */
    public static function hours(int $tid, string $month): array
    {
        [$from, $to] = self::monthRange($month);
        $c = Db::one("SELECT COUNT(*) AS n, COALESCE(SUM(TIMESTAMPDIFF(MINUTE, starts_at, ends_at)), 0) AS m FROM class_sessions
                       WHERE status = 'done' AND marked_by_id = ? AND class_date BETWEEN ? AND ?", [$tid, $from, $to]);
        $days = [];
        foreach (array_reverse(self::punches($tid, $from, $to)) as $p) {
            $d = substr((string)$p['punched_at'], 0, 10);
            $days[$d] ??= ['day' => $d, 'in' => null, 'out' => null, 'minutes' => 0, 'flags' => 0];
            if ($p['kind'] === 'in' && $days[$d]['in'] === null) {
                $days[$d]['in'] = (string)$p['punched_at'];
            }
            if ($p['kind'] === 'out') {
                $days[$d]['out'] = (string)$p['punched_at'];
            }
            if (in_array($p['place'], ['outside', 'no_location'], true)) {
                $days[$d]['flags']++;
            }
        }
        $work = 0;
        foreach ($days as &$d) {
            if ($d['in'] && $d['out'] && $d['out'] > $d['in']) {
                $d['minutes'] = (int)round((strtotime($d['out']) - strtotime($d['in'])) / 60);
                $work += $d['minutes'];
            }
        }
        return ['classes' => (int)$c['n'], 'class_minutes' => (int)$c['m'], 'days' => array_values($days), 'work_minutes' => $work,
            'leave_days' => Leave::daysIn($tid, $month)];
    }

    /** Every teacher the admin may see, for one month. */
    public static function hoursAll(string $month): array
    {
        $out = [];
        foreach (self::teachers() as $t) {
            $h = self::hours((int)$t['id'], $month);
            $out[] = ['id' => (int)$t['id'], 'name' => (string)$t['display_name'], 'classes' => $h['classes'], 'class_minutes' => $h['class_minutes'],
                'days' => count(array_filter($h['days'], static fn($d) => $d['in'] !== null)), 'work_minutes' => $h['work_minutes'],
                'flags' => array_sum(array_column($h['days'], 'flags')), 'leave_days' => $h['leave_days']];
        }
        return $out;
    }

    /** @return array{string,string} first and last day of 'Y-m' (this month when not valid) */
    public static function monthRange(string $month): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $month = date('Y-m');
        }
        return [$month . '-01', date('Y-m-t', strtotime($month . '-01'))];
    }

    /** "6 h 30 min" */
    public static function duration(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return ($h ? $h . ' h' : '') . ($h && $m ? ' ' : '') . ($m || !$h ? $m . ' min' : '');
    }

    // ---- data rights and retention ---------------------------------------------------------------------

    /** For the student's data download: each class's mark, without who marked it. */
    public static function export(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT b.name AS batch, cs.class_date, cs.starts_at, sa.status FROM student_attendance sa
                          JOIN class_sessions cs ON cs.id = sa.session_id JOIN batches b ON b.id = cs.batch_id
                         WHERE sa.student_id = ? ORDER BY cs.class_date, cs.starts_at', [$sid]);
    }

    /** Erasing an account removes its attendance and requests about it. */
    public static function erase(int $sid): void
    {
        if (!self::ready()) {
            return;
        }
        Db::run('DELETE FROM attendance_requests WHERE student_id = ?', [$sid]);
        Db::run('DELETE FROM student_attendance WHERE student_id = ?', [$sid]);
    }

    /** Clears punch locations older than the notice says; the punch and its place stay. */
    public static function clearOldLocations(string $before): int
    {
        if (!self::ready()) {
            return 0;
        }
        return Db::run('UPDATE staff_punches SET latitude = NULL, longitude = NULL, accuracy_m = NULL
                         WHERE punched_at < ? AND (latitude IS NOT NULL OR longitude IS NOT NULL)', [$before])->rowCount();
    }
}
