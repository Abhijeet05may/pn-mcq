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
 * - Since migration 066 a class has its own punch too (staff_punches with
 *   session_id): its start and end, taken like the day's punch, by whoever
 *   runs the class. A taught class with both counts its real minutes, one
 *   without counts its timetable length and is shown as "no punch"; it is
 *   never refused (decision F40). Late and early are worked out on read
 *   against the class's own times and the admin's minutes (F39).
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

    /** A class may be punched from this many minutes before it starts... */
    public const CLASS_BEFORE_MIN = 30;
    /** ...until this many minutes after it was due to end. */
    public const CLASS_AFTER_MIN = 120;
    /** Late / early minutes when the admin has set none (F39). */
    public const SLACK_DEFAULT = 5;
    public const SLACK_MAX = 60;

    private static ?bool $ready = null;
    private static ?bool $classReady = null;

    /** Whether migration 066 (a punch for each class) has run. */
    public static function classReady(): bool
    {
        if (self::$classReady === null) {
            try {
                self::$classReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_punches' AND COLUMN_NAME = 'session_id'");
            } catch (PDOException $e) {
                self::$classReady = false;
            }
        }
        return self::$classReady;
    }

    /** SQL keeping only the day's punches (not a class's), for alias $a. */
    private static function dayOnly(string $a = ''): string
    {
        return self::classReady() ? ' AND ' . ($a !== '' ? $a . '.' : '') . 'session_id IS NULL' : '';
    }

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
        return Db::one('SELECT * FROM staff_punches WHERE staff_id = ? AND punched_at >= CURDATE()' . self::dayOnly() . ' ORDER BY punched_at DESC, id DESC LIMIT 1', [$staffId]) ?: null;
    }

    /**
     * One staff member's punches between two days (Y-m-d, both included),
     * newest first; a class's punch carries its batch and time.
     */
    public static function punches(int $staffId, string $from, string $to, bool $dayOnly = false): array
    {
        return Db::all('SELECT p.*, b.name AS branch_name' . self::classCols() . ' FROM staff_punches p LEFT JOIN branches b ON b.id = p.branch_id' . self::classJoin() . '
                         WHERE p.staff_id = ? AND p.punched_at >= ? AND p.punched_at < ? + INTERVAL 1 DAY' . ($dayOnly ? self::dayOnly('p') : '') . ' ORDER BY p.punched_at DESC, p.id DESC',
            [$staffId, $from, $to]);
    }

    private static function classCols(): string
    {
        return self::classReady()
            ? ', cb.name AS class_batch, cs.class_date AS class_date, cs.starts_at AS class_starts, cs.ends_at AS class_ends'
            : ', NULL AS session_id, NULL AS class_batch, NULL AS class_date, NULL AS class_starts, NULL AS class_ends';
    }

    private static function classJoin(): string
    {
        return self::classReady() ? ' LEFT JOIN class_sessions cs ON cs.id = p.session_id LEFT JOIN batches cb ON cb.id = cs.batch_id' : '';
    }

    // ---- a class's punch (migration 066) ------------------------------------------------------------

    /** Minutes after a class's start that a start punch is late (setting class_late_minutes). */
    public static function lateMinutes(): int
    {
        $v = get_setting('class_late_minutes');
        return $v === null || $v === '' ? self::SLACK_DEFAULT : max(0, min((int)$v, self::SLACK_MAX));
    }

    /** Minutes before a class's end that an end punch is early (setting class_early_minutes). */
    public static function earlyMinutes(): int
    {
        $v = get_setting('class_early_minutes');
        return $v === null || $v === '' ? self::SLACK_DEFAULT : max(0, min((int)$v, self::SLACK_MAX));
    }

    /** The admin sets the late and early minutes. */
    public static function setSlack(array $admin, int $late, int $early): void
    {
        if ($late < 0 || $late > self::SLACK_MAX || $early < 0 || $early > self::SLACK_MAX) {
            throw new InvalidArgumentException('Give minutes from 0 to ' . self::SLACK_MAX . '.');
        }
        set_setting('class_late_minutes', (string)$late);
        set_setting('class_early_minutes', (string)$early);
        StaffAudit::log('attendance.slack', 'Late after ' . $late . ' min, early ' . $early . ' min', [], $admin);
    }

    /**
     * Why this teacher cannot punch this class now, or null. $kind: in
     * (class starts) or out (class ends).
     */
    public static function whyNotClassPunch(int $tid, ?array $c, string $kind, ?int $now = null): ?string
    {
        $now ??= time();
        if (!$c || !Timetable::mayRun($tid, $c)) {
            return 'That class is not one of yours.';
        }
        if ($c['status'] === 'cancelled') {
            return 'That class is cancelled.';
        }
        if ($c['date'] !== date('Y-m-d', $now)) {
            return 'A class is punched on its own day.';
        }
        $start = strtotime($c['date'] . ' ' . $c['starts_at']);
        $end = strtotime($c['date'] . ' ' . $c['ends_at']);
        if ($now < $start - self::CLASS_BEFORE_MIN * 60) {
            return 'You can start this class from ' . date('g:i a', $start - self::CLASS_BEFORE_MIN * 60) . '.';
        }
        if ($now > $end + self::CLASS_AFTER_MIN * 60) {
            return 'This class ended over ' . intdiv(self::CLASS_AFTER_MIN, 60) . ' hours ago. Ask for a correction below.';
        }
        $st = $c['session_id'] ? (self::classState($tid, [(int)$c['session_id']])[(int)$c['session_id']] ?? []) : [];
        if ($kind === 'in') {
            if (!empty($st['in'])) {
                return 'You have already started this class.';
            }
            $open = self::openClass($tid);
            if ($open && (int)$open['session_id'] !== (int)$c['session_id']) {
                return 'End your class with ' . $open['batch_name'] . ' first.';
            }
        } elseif ($kind === 'out') {
            if (empty($st['in'])) {
                return 'Start the class first.';
            }
            if (!empty($st['out'])) {
                return 'You have already ended this class.';
            }
        } else {
            return 'Start or end the class.';
        }
        return null;
    }

    /** Start (in) or end (out) a class now, with the phone's location or none. */
    public static function classPunch(array $staff, string $key, string $kind, ?float $lat, ?float $lng, ?int $acc, string $note = ''): array
    {
        if (!self::classReady()) {
            throw new InvalidArgumentException('Class punches need the database update (migration 066).');
        }
        $tid = (int)$staff['id'];
        $c = Timetable::byKey($key);
        if ($why = self::whyNotClassPunch($tid, $c, $kind)) {
            throw new InvalidArgumentException($why);
        }
        if ($lat !== null && ($lat < -90 || $lat > 90 || $lng === null || $lng < -180 || $lng > 180)) {
            $lat = $lng = null;
        }
        $row = ['staff_id' => $tid, 'kind' => $kind, 'session_id' => Timetable::ensureSession($c), 'punched_at' => date('Y-m-d H:i:s'),
            'latitude' => $lat, 'longitude' => $lat !== null ? $lng : null, 'accuracy_m' => $lat !== null && $acc !== null ? max(0, min($acc, 100000)) : null,
            'note' => mb_substr(trim($note), 0, 255) ?: null, 'ip_address' => client_ip() ?: null,
            'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null];
        $row += self::place($tid, $lat, $lng, $acc);
        $row['id'] = Db::insert('staff_punches', $row);
        $row['late'] = $kind === 'in' && self::isLate($c['date'], $c['starts_at'], $row['punched_at']);
        $row['early'] = $kind === 'out' && self::isEarly($c['date'], $c['ends_at'], $row['punched_at']);
        return $row;
    }

    /** The class this teacher started and has not ended, today, or null. */
    public static function openClass(int $tid): ?array
    {
        if (!self::classReady()) {
            return null;
        }
        return Db::one("SELECT p.session_id, b.name AS batch_name FROM staff_punches p
                          JOIN class_sessions cs ON cs.id = p.session_id JOIN batches b ON b.id = cs.batch_id
                         WHERE p.staff_id = ? AND p.kind = 'in' AND p.punched_at >= CURDATE() AND cs.status <> 'cancelled'
                           AND NOT EXISTS (SELECT 1 FROM staff_punches o WHERE o.staff_id = p.staff_id AND o.session_id = p.session_id AND o.kind = 'out')
                         ORDER BY p.punched_at DESC LIMIT 1", [$tid]) ?: null;
    }

    /**
     * Each class's first start and last end punch by this teacher.
     *
     * @param list<int> $sessionIds
     * @return array<int, array{in:?string,out:?string,in_place:?string,out_place:?string}>
     */
    public static function classState(int $tid, array $sessionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sessionIds))));
        if (!$ids || !self::classReady()) {
            return [];
        }
        $out = [];
        foreach (Db::all('SELECT session_id, kind, punched_at, place FROM staff_punches WHERE staff_id = ? AND session_id IN (' . implode(',', $ids) . ')
                           ORDER BY punched_at, id', [$tid]) as $p) {
            $s = (int)$p['session_id'];
            $out[$s] ??= ['in' => null, 'out' => null, 'in_place' => null, 'out_place' => null];
            if ($p['kind'] === 'in' && $out[$s]['in'] === null) {
                $out[$s]['in'] = (string)$p['punched_at'];
                $out[$s]['in_place'] = (string)$p['place'];
            }
            if ($p['kind'] === 'out') {
                $out[$s]['out'] = (string)$p['punched_at'];
                $out[$s]['out_place'] = (string)$p['place'];
            }
        }
        return $out;
    }

    /** $start: H:i or H:i:s on $date; $at: Y-m-d H:i:s. */
    public static function isLate(string $date, string $start, string $at): bool
    {
        return strtotime($at) > strtotime($date . ' ' . substr($start, 0, 5)) + self::lateMinutes() * 60;
    }

    public static function isEarly(string $date, string $end, string $at): bool
    {
        return strtotime($at) < strtotime($date . ' ' . substr($end, 0, 5)) - self::earlyMinutes() * 60;
    }

    /**
     * One teacher's classes in a month: every class they marked taught, and
     * every class they punched, each with its punches, real minutes, late
     * and early. Newest first.
     *
     * @return list<array{session_id:int,date:string,starts_at:string,ends_at:string,batch_name:string,status:string,taught:bool,in:?string,out:?string,planned:int,minutes:int,punched:bool,late:bool,early:bool,flagged:bool}>
     */
    public static function classLog(int $tid, string $month): array
    {
        [$from, $to] = self::monthRange($month);
        $sql = "SELECT cs.id, cs.class_date, cs.starts_at, cs.ends_at, cs.status, cs.marked_by_id, b.name AS batch_name
                  FROM class_sessions cs JOIN batches b ON b.id = cs.batch_id
                 WHERE cs.class_date BETWEEN ? AND ? AND ((cs.status = 'done' AND cs.marked_by_id = ?)";
        $params = [$from, $to, $tid];
        if (self::classReady()) {
            $sql .= ' OR EXISTS (SELECT 1 FROM staff_punches p WHERE p.session_id = cs.id AND p.staff_id = ?)';
            $params[] = $tid;
        }
        $rows = Db::all($sql . ') ORDER BY cs.class_date DESC, cs.starts_at DESC', $params);
        $state = self::classState($tid, array_column($rows, 'id'));
        $out = [];
        foreach ($rows as $r) {
            $s = $state[(int)$r['id']] ?? ['in' => null, 'out' => null, 'in_place' => null, 'out_place' => null];
            $planned = (int)round((strtotime((string)$r['ends_at']) - strtotime((string)$r['starts_at'])) / 60);
            $real = $s['in'] && $s['out'] && $s['out'] > $s['in'] ? (int)round((strtotime($s['out']) - strtotime($s['in'])) / 60) : null;
            $out[] = ['session_id' => (int)$r['id'], 'date' => (string)$r['class_date'], 'starts_at' => substr((string)$r['starts_at'], 0, 5),
                'ends_at' => substr((string)$r['ends_at'], 0, 5), 'batch_name' => (string)$r['batch_name'], 'status' => (string)$r['status'],
                'taught' => $r['status'] === 'done' && (int)$r['marked_by_id'] === $tid, 'in' => $s['in'], 'out' => $s['out'],
                'planned' => $planned, 'minutes' => $real ?? $planned, 'punched' => $real !== null,
                'late' => $s['in'] !== null && self::isLate((string)$r['class_date'], (string)$r['starts_at'], $s['in']),
                'early' => $s['out'] !== null && self::isEarly((string)$r['class_date'], (string)$r['ends_at'], $s['out']),
                'flagged' => in_array($s['in_place'], ['outside', 'no_location'], true) || in_array($s['out_place'], ['outside', 'no_location'], true)];
        }
        return $out;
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
        return Db::all("SELECT p.*, au.display_name AS staff_name, b.name AS branch_name" . self::classCols() . "
                          FROM staff_punches p JOIN admin_users au ON au.id = p.staff_id
                          LEFT JOIN branches b ON b.id = p.branch_id" . self::classJoin() . "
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
        // Teachers, and admins who teach (2.7.0).
        return Db::all('SELECT au.id, au.display_name FROM admin_users au WHERE ' . Teaching::teacherSql('au') . ' AND au.is_active = 1' . self::staffScope('au') . ' ORDER BY au.display_name');
    }

    /** How many of these staff have punched in for the day today (the admin's dashboard). */
    public static function inToday(array $staffIds): int
    {
        $ids = array_values(array_filter(array_map('intval', $staffIds)));
        if (!$ids) {
            return 0;
        }
        return (int)Db::value("SELECT COUNT(DISTINCT staff_id) FROM staff_punches WHERE kind = 'in' AND punched_at >= CURDATE()"
            . self::dayOnly() . ' AND staff_id IN (' . implode(',', $ids) . ')');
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
        $changed = 0;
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
            if ($before !== false && $before !== null && $before !== $status) {
                $changed++;
            }
            $n++;
        }
        // A first marking is ordinary work; marks changed afterwards are kept on record.
        if ($changed) {
            StaffAudit::log('attendance.change', $c['batch_name'] . ', ' . $c['date'] . ' ' . $c['starts_at'], ['changed' => $changed], $staff);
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

    /**
     * Many students' attendance since a day, every batch together (the
     * at-risk list, lib/AtRisk.php): student id => classes marked (excused
     * left out) and attended (present or late). A student with no mark is absent.
     *
     * @param list<int> $ids
     * @return array<int, array{marked:int,attended:int}>
     */
    public static function shares(array $ids, string $from): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || !self::ready()) {
            return [];
        }
        $out = [];
        foreach (Db::all("SELECT sa.student_id, SUM(sa.status <> 'excused') AS marked, SUM(sa.status IN ('present','late')) AS attended
                            FROM student_attendance sa JOIN class_sessions cs ON cs.id = sa.session_id
                           WHERE cs.class_date >= ? AND cs.class_date <= CURDATE() AND sa.student_id IN (" . implode(',', $ids) . ')
                           GROUP BY sa.student_id', [$from]) as $r) {
            $out[(int)$r['student_id']] = ['marked' => (int)$r['marked'], 'attended' => (int)$r['attended']];
        }
        return $out;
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

    /**
     * A teacher asks for a class's start or end punch they forgot ($at:
     * H:i on the class's day). Kept as a punch request with the class
     * (session_id), applied only when the admin approves it.
     */
    public static function askClassPunch(array $staff, string $key, string $kind, string $at, string $reason): int
    {
        if (!self::classReady()) {
            throw new InvalidArgumentException('Class punches need the database update (migration 066).');
        }
        $tid = (int)$staff['id'];
        $c = Timetable::byKey($key);
        if (!$c || !Timetable::mayRun($tid, $c) || $c['status'] === 'cancelled') {
            throw new InvalidArgumentException('That class is not one of yours.');
        }
        if (!in_array($kind, ['in', 'out'], true)) {
            throw new InvalidArgumentException('Choose the start or the end of the class.');
        }
        $t = DateTime::createFromFormat('!Y-m-d H:i', $c['date'] . ' ' . $at);
        if (!$t || $t->format('H:i') !== $at || $t->getTimestamp() > time() || $c['date'] < date('Y-m-d', strtotime('-' . self::PUNCH_BACK_DAYS . ' days'))) {
            throw new InvalidArgumentException('Give the time on the class\'s day, in the last ' . self::PUNCH_BACK_DAYS . ' days and not in the future.');
        }
        $sid = Timetable::ensureSession($c);
        $st = self::classState($tid, [$sid])[$sid] ?? [];
        if (!empty($st[$kind])) {
            throw new InvalidArgumentException('That punch is already there.');
        }
        if (Db::value("SELECT 1 FROM attendance_requests WHERE staff_id = ? AND kind = 'punch' AND session_id = ? AND punch_kind = ? AND status = 'pending'", [$tid, $sid, $kind])) {
            throw new InvalidArgumentException('You have already asked for that punch.');
        }
        return Db::insert('attendance_requests', ['staff_id' => $tid, 'kind' => 'punch', 'punch_kind' => $kind, 'session_id' => $sid,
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
                    // A class's punch keeps its class (migration 066); the day's has none.
                    Db::insert('staff_punches', ['staff_id' => (int)$r['staff_id'], 'kind' => $r['punch_kind'], 'punched_at' => $r['punch_at'],
                        'place' => 'correction', 'note' => mb_substr('Approved: ' . $r['reason'], 0, 255)]
                        + (self::classReady() && $r['session_id'] !== null ? ['session_id' => (int)$r['session_id']] : []));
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
     * minutes (real minutes where the class was punched, the timetable's
     * otherwise), how many were punched late or ended early, and each
     * day's first punch in to last punch out.
     *
     * @return array{classes:int,class_minutes:int,no_punch:int,late:int,early:int,log:list<array>,days:list<array{day:string,in:?string,out:?string,minutes:int,flags:int}>,work_minutes:int,leave_days:float}
     */
    public static function hours(int $tid, string $month): array
    {
        [$from, $to] = self::monthRange($month);
        $log = self::classLog($tid, $month);
        $c = ['n' => 0, 'm' => 0, 'none' => 0, 'late' => 0, 'early' => 0];
        foreach ($log as $l) {
            if ($l['taught']) {
                $c['n']++;
                $c['m'] += $l['minutes'];
                $c['none'] += $l['punched'] ? 0 : 1;
            }
            $c['late'] += $l['late'] ? 1 : 0;
            $c['early'] += $l['early'] ? 1 : 0;
        }
        $days = [];
        foreach (array_reverse(self::punches($tid, $from, $to, true)) as $p) {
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
        return ['classes' => $c['n'], 'class_minutes' => $c['m'], 'no_punch' => $c['none'], 'late' => $c['late'], 'early' => $c['early'], 'log' => $log,
            'days' => array_values($days), 'work_minutes' => $work, 'leave_days' => Leave::daysIn($tid, $month)];
    }

    /** Every teacher the admin may see, for one month. */
    public static function hoursAll(string $month): array
    {
        $out = [];
        foreach (self::teachers() as $t) {
            $h = self::hours((int)$t['id'], $month);
            $out[] = ['id' => (int)$t['id'], 'name' => (string)$t['display_name'], 'classes' => $h['classes'], 'class_minutes' => $h['class_minutes'],
                'no_punch' => $h['no_punch'], 'late' => $h['late'], 'early' => $h['early'],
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
