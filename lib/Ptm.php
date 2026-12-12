<?php

/**
 * Parent-teacher meetings (Phase 12.3, migration 073). The only reader and
 * writer of ptm_days, ptm_teachers and ptm_bookings.
 *
 * - The admin (part people.ptm, kept to their branches) makes a day: for
 *   every batch or one, every branch or one, in person or online, the length
 *   of a meeting, and until when parents may book or cancel. They add each
 *   teacher with their hours; the times are worked out from those (slots()),
 *   never stored. It is a draft until opened; opening emails the parents it
 *   is for. Called off with a word, the booked parents are told.
 * - **A parent books for one child, one time with each teacher of that
 *   child** (the teachers on duty in the child's batches who are at the
 *   meeting), and may cancel until the booking closes. Who may book what is
 *   whyNotBook() and nowhere else. One time cannot go to two parents (a
 *   unique key, so two at once cannot both win).
 * - A teacher sees their own list: the time, the student's name, roll number
 *   and batch, never a parent's name, mobile number or email (F8).
 * - Emails are the optional kind `ptm`: the day opening (ref ptm:open:<id>),
 *   a reminder the day before (ptm:rem:<booking>, from cron/mail.php) and the
 *   day called off (ptm:off:<id>).
 * - Bookings are personal data: in the parent's download, deleted with the
 *   parent's or the student's account.
 */

declare(strict_types=1);

final class Ptm
{
    public const STATUS = ['draft' => 'Draft', 'open' => 'Open for booking', 'cancelled' => 'Called off'];
    public const MODES = ['in_person' => 'At the institute', 'online' => 'Online'];
    public const SLOT_MIN = [5, 10, 15, 20, 30];
    /** Times one teacher may offer in a day. */
    public const MAX_SLOTS = 60;
    public const TITLE_MAX = 150;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ptm_bookings'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('ptm') && Guardian::on();
    }

    public static function find(int $id): ?array
    {
        if (!self::ready()) {
            return null;
        }
        return Db::one('SELECT d.*, br.name AS branch_name, b.name AS batch_name FROM ptm_days d LEFT JOIN branches br ON br.id = d.branch_id
                         LEFT JOIN batches b ON b.id = d.batch_id WHERE d.id = ?', [$id]);
    }

    /** Who a day is for, in words. */
    public static function scopeLabel(array $d): string
    {
        if ($d['batch_id'] !== null) {
            return 'Batch ' . ($d['batch_name'] ?? '');
        }
        return $d['branch_id'] !== null ? ($d['branch_name'] ?? '') . ' branch' : 'Every batch';
    }

    /** Whether the signed-in admin may change this day. */
    public static function mayManage(array $d): bool
    {
        $scope = Branch::scope();
        if ($scope === null) {
            return true;
        }
        if ($d['batch_id'] !== null) {
            $b = Batch::find((int)$d['batch_id']);
            return $b && Branch::allows($b['branch_id'] !== null ? (int)$b['branch_id'] : null);
        }
        return $d['branch_id'] !== null && in_array((int)$d['branch_id'], $scope, true);
    }

    /** Days the signed-in admin may manage, newest first. */
    public static function forAdmin(): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = Db::all('SELECT d.*, br.name AS branch_name, b.name AS batch_name,
                                (SELECT COUNT(*) FROM ptm_teachers t WHERE t.ptm_id = d.id) AS teachers,
                                (SELECT COUNT(*) FROM ptm_bookings k WHERE k.ptm_id = d.id) AS bookings
                           FROM ptm_days d LEFT JOIN branches br ON br.id = d.branch_id LEFT JOIN batches b ON b.id = d.batch_id
                          ORDER BY d.held_on DESC, d.id DESC LIMIT 100');
        return array_values(array_filter($rows, [self::class, 'mayManage']));
    }

    /** Whether the day can still be changed: not called off and not past. */
    private static function changeable(array $d): bool
    {
        return $d['status'] !== 'cancelled' && (string)$d['held_on'] >= date('Y-m-d');
    }

    private static function managed(int $id): array
    {
        $d = self::find($id);
        if (!$d || !self::mayManage($d)) {
            throw new InvalidArgumentException('That meeting day is not one you can change.');
        }
        return $d;
    }

    /** Add ($id 0) or change a day. Returns its id. */
    public static function save(array $staff, int $id, array $in): int
    {
        if (!self::ready()) {
            throw new InvalidArgumentException('Run migration 073 first.');
        }
        $old = $id > 0 ? self::managed($id) : null;
        if ($old && !self::changeable($old)) {
            throw new InvalidArgumentException('That meeting day is over or called off.');
        }
        $title = trim(preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new InvalidArgumentException('Give it a name of up to ' . self::TITLE_MAX . ' characters.');
        }
        $day = Timetable::date((string)($in['held_on'] ?? ''), 'The day');
        if (!$day || $day < date('Y-m-d')) {
            throw new InvalidArgumentException('Choose today or a later day.');
        }
        $slot = (int)($in['slot_min'] ?? 10);
        if (!in_array($slot, self::SLOT_MIN, true)) {
            throw new InvalidArgumentException('Choose how long each meeting is.');
        }
        if ($old && $slot !== (int)$old['slot_min'] && self::bookingCount($id) > 0) {
            throw new InvalidArgumentException('Parents have booked: the length of a meeting can no longer change.');
        }
        $mode = (string)($in['mode'] ?? 'in_person');
        if (!isset(self::MODES[$mode])) {
            throw new InvalidArgumentException('Choose at the institute or online.');
        }
        $link = self::link((string)($in['link'] ?? ''));
        $until = trim(str_replace('T', ' ', (string)($in['book_until'] ?? '')));
        $ts = $until !== '' ? strtotime($until) : false;
        if (!$ts || date('Y-m-d', $ts) > $day) {
            throw new InvalidArgumentException('Give the time booking closes, on or before the day.');
        }
        if (!$old && $ts <= time()) {
            throw new InvalidArgumentException('Booking must close later than now.');
        }
        $batchId = (int)($in['batch_id'] ?? 0);
        $branchId = (int)($in['branch_id'] ?? 0);
        if ($batchId > 0) {
            $b = Batch::find($batchId);
            if (!$b || !Branch::allows($b['branch_id'] !== null ? (int)$b['branch_id'] : null)) {
                throw new InvalidArgumentException('Choose a batch of yours.');
            }
            $branchId = 0;
        } elseif ($branchId > 0 && !array_key_exists($branchId, Branch::options(null, false))) {
            throw new InvalidArgumentException('Choose a branch of yours.');
        } elseif ($branchId === 0 && Branch::scope() !== null) {
            throw new InvalidArgumentException('Choose one of your branches, or a batch.');
        }
        $row = [
            'title' => $title, 'held_on' => $day, 'branch_id' => $branchId ?: null, 'batch_id' => $batchId ?: null, 'slot_min' => $slot,
            'mode' => $mode, 'place' => mb_substr(trim((string)($in['place'] ?? '')), 0, 150) ?: null, 'link' => $link,
            'instructions' => mb_substr(trim(str_replace("\r\n", "\n", (string)($in['instructions'] ?? ''))), 0, 2000) ?: null,
            'book_until' => date('Y-m-d H:i:00', $ts),
        ];
        if ($old) {
            Db::update('ptm_days', $row, 'id = ?', [$id]);
        } else {
            $id = Db::insert('ptm_days', $row + ['created_by' => (int)$staff['id']]);
        }
        StaffAudit::log($old ? 'ptm.change' : 'ptm.add', $title . ' (' . date('j M Y', (int)strtotime($day)) . ')', [], $staff);
        return $id;
    }

    /** The teachers of a day, with their hours and how many have booked. */
    public static function teachers(int $ptmId): array
    {
        return Db::all('SELECT t.*, au.display_name, (SELECT COUNT(*) FROM ptm_bookings k WHERE k.ptm_id = t.ptm_id AND k.teacher_id = t.teacher_id) AS booked
                          FROM ptm_teachers t JOIN admin_users au ON au.id = t.teacher_id WHERE t.ptm_id = ? ORDER BY au.display_name', [$ptmId]);
    }

    /** The times a teacher offers, 'H:i', from their hours and the day's meeting length. */
    public static function slots(array $day, array $teacher): array
    {
        $out = [];
        $step = max(5, (int)$day['slot_min']) * 60;
        $end = strtotime('2000-01-01 ' . $teacher['ends_at']);
        for ($t = strtotime('2000-01-01 ' . $teacher['starts_at']); $t + $step <= $end; $t += $step) {
            $out[] = date('H:i', $t);
        }
        return $out;
    }

    /** Add a teacher to a day, or change their hours. */
    public static function setTeacher(array $staff, int $ptmId, int $teacherId, string $start, string $end, string $room = '', string $link = ''): void
    {
        $d = self::managed($ptmId);
        if (!self::changeable($d)) {
            throw new InvalidArgumentException('That meeting day is over or called off.');
        }
        if (!in_array($teacherId, array_map('intval', array_column(Attendance::teachers(), 'id')), true)) {
            throw new InvalidArgumentException('Choose a teacher of yours.');
        }
        [$s, $e] = Timetable::times(substr($start, 0, 5), substr($end, 0, 5));
        $row = ['starts_at' => $s, 'ends_at' => $e, 'room' => mb_substr(trim($room), 0, 60) ?: null, 'link' => self::link($link)];
        $times = self::slots($d, $row);
        if (!$times) {
            throw new InvalidArgumentException('Those hours are shorter than one meeting.');
        }
        if (count($times) > self::MAX_SLOTS) {
            throw new InvalidArgumentException('That is more than ' . self::MAX_SLOTS . ' meetings for one teacher.');
        }
        foreach (Db::all('SELECT slot_at FROM ptm_bookings WHERE ptm_id = ? AND teacher_id = ?', [$ptmId, $teacherId]) as $k) {
            if (!in_array(substr((string)$k['slot_at'], 0, 5), $times, true)) {
                throw new InvalidArgumentException('A parent has booked ' . Timetable::time(substr((string)$k['slot_at'], 0, 5)) . ', which those hours leave out.');
            }
        }
        if (Db::value('SELECT 1 FROM ptm_teachers WHERE ptm_id = ? AND teacher_id = ?', [$ptmId, $teacherId])) {
            Db::update('ptm_teachers', $row, 'ptm_id = ? AND teacher_id = ?', [$ptmId, $teacherId]);
        } else {
            Db::insert('ptm_teachers', $row + ['ptm_id' => $ptmId, 'teacher_id' => $teacherId]);
        }
    }

    public static function removeTeacher(array $staff, int $ptmId, int $teacherId): void
    {
        $d = self::managed($ptmId);
        if (!self::changeable($d)) {
            throw new InvalidArgumentException('That meeting day is over or called off.');
        }
        if (Db::value('SELECT 1 FROM ptm_bookings WHERE ptm_id = ? AND teacher_id = ? LIMIT 1', [$ptmId, $teacherId])) {
            throw new InvalidArgumentException('Parents have booked this teacher. Remove their bookings first.');
        }
        Db::run('DELETE FROM ptm_teachers WHERE ptm_id = ? AND teacher_id = ?', [$ptmId, $teacherId]);
    }

    public static function bookingCount(int $ptmId): int
    {
        return (int)Db::value('SELECT COUNT(*) FROM ptm_bookings WHERE ptm_id = ?', [$ptmId]);
    }

    /** Open a draft for booking and email the parents it is for. Returns the emails queued. */
    public static function open(array $staff, int $id): int
    {
        $d = self::managed($id);
        if ($d['status'] !== 'draft' || !self::changeable($d)) {
            throw new InvalidArgumentException('Only a draft still to come can be opened.');
        }
        if (!self::teachers($id)) {
            throw new InvalidArgumentException('Add at least one teacher and their hours first.');
        }
        if (strtotime((string)$d['book_until']) <= time()) {
            throw new InvalidArgumentException('Booking would already be closed. Change the time it closes.');
        }
        Db::update('ptm_days', ['status' => 'open', 'opened_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        StaffAudit::log('ptm.open', $d['title'] . ' (' . date('j M Y', (int)strtotime((string)$d['held_on'])) . ')', [], $staff);
        $n = 0;
        try {
            $button = Notify::canLink() ? ['Book a time', Notify::siteUrl('parent/ptm.php')] : null;
            foreach (self::parentsOf($d) as $p) {
                $n += (int)Notify::queue((string)$p['email'], 'ptm', 'Parent-teacher meeting: ' . $d['title'], [
                    'Dear ' . $p['name'] . ',',
                    'A parent-teacher meeting is on ' . date('l j F', (int)strtotime((string)$d['held_on'])) . ($d['mode'] === 'online' ? ', online.' : ($d['place'] ? ' at ' . $d['place'] . '.' : '.')),
                    'Sign in to the parents\' pages to choose a time with each teacher, before ' . date('j M, g:i a', (int)strtotime((string)$d['book_until'])) . '.',
                ], $button, 'ptm:open:' . $id);
            }
        } catch (Throwable $e) {
            error_log('ptm open mail: ' . $e->getMessage());
        }
        return $n;
    }

    /** Call a day off with a word; the booked parents are told. */
    public static function cancel(array $staff, int $id, string $note): void
    {
        $d = self::managed($id);
        $note = trim($note);
        if ($d['status'] === 'cancelled') {
            throw new InvalidArgumentException('That meeting day is already called off.');
        }
        if ($note === '') {
            throw new InvalidArgumentException('Write a word for the parents.');
        }
        Db::update('ptm_days', ['status' => 'cancelled', 'cancel_note' => mb_substr($note, 0, 500)], 'id = ?', [$id]);
        StaffAudit::log('ptm.cancel', $d['title'] . ' (' . date('j M Y', (int)strtotime((string)$d['held_on'])) . ')', ['why' => $note], $staff);
        if ($d['status'] !== 'open') {
            return;
        }
        try {
            foreach (Db::all('SELECT DISTINCT p.name, p.email FROM ptm_bookings k JOIN parents p ON p.id = k.parent_id WHERE k.ptm_id = ?', [$id]) as $p) {
                Notify::queue((string)$p['email'], 'ptm', 'Called off: ' . $d['title'], [
                    'Dear ' . $p['name'] . ',',
                    'The parent-teacher meeting on ' . date('l j F', (int)strtotime((string)$d['held_on'])) . ' is called off.',
                    $note,
                ], null, 'ptm:off:' . $id);
            }
        } catch (Throwable $e) {
            error_log('ptm cancel mail: ' . $e->getMessage());
        }
    }

    /** Whether a day is for this student. */
    public static function appliesTo(array $d, int $sid): bool
    {
        if ($d['batch_id'] !== null) {
            return in_array((int)$d['batch_id'], Batch::idsOf($sid), true);
        }
        if ($d['branch_id'] !== null) {
            return (int)Db::value('SELECT branch_id FROM students WHERE id = ?', [$sid]) === (int)$d['branch_id'];
        }
        return true;
    }

    /** Open days still to come that are for this student (the parent's inbox). */
    public static function openFor(int $sid): array
    {
        if (!self::on()) {
            return [];
        }
        $days = Db::all("SELECT d.* FROM ptm_days d WHERE d.status = 'open' AND d.held_on >= CURDATE() ORDER BY d.held_on, d.id");
        return array_values(array_filter($days, static fn($d) => self::appliesTo($d, $sid)));
    }

    /** The parents of the students a day is for (emails), each once. */
    private static function parentsOf(array $d): array
    {
        if ($d['batch_id'] !== null) {
            $sids = Db::all('SELECT s.id FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL AND ' . Batch::memberSql('s'), [(int)$d['batch_id']]);
        } elseif ($d['branch_id'] !== null) {
            $sids = Db::all('SELECT s.id FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL AND s.branch_id = ?', [(int)$d['branch_id']]);
        } else {
            $sids = Db::all('SELECT s.id FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL');
        }
        return Guardian::ofStudents(array_map('intval', array_column($sids, 'id')));
    }

    /**
     * What a parent may book: for each child, each open day still to come that
     * is for them, with the child's teachers at it and each teacher's times
     * (free, taken, or theirs).
     */
    public static function forParent(array $parent): array
    {
        if (!self::on()) {
            return [];
        }
        $days = Db::all("SELECT d.* FROM ptm_days d WHERE d.status = 'open' AND d.held_on >= CURDATE() ORDER BY d.held_on, d.id");
        $out = [];
        foreach (Guardian::children((int)$parent['id']) as $c) {
            $sid = (int)$c['id'];
            $mine = array_column(Chat::teachersOf($sid), null, 'id');
            foreach ($days as $d) {
                if (!self::appliesTo($d, $sid)) {
                    continue;
                }
                $teachers = [];
                foreach (self::teachers((int)$d['id']) as $t) {
                    $tid = (int)$t['teacher_id'];
                    if (!isset($mine[$tid])) {
                        continue;
                    }
                    $taken = array_column(Db::all('SELECT slot_at, student_id, parent_id, id FROM ptm_bookings WHERE ptm_id = ? AND teacher_id = ?', [(int)$d['id'], $tid]), null, 'slot_at');
                    $times = [];
                    $booking = null;
                    foreach (self::slots($d, $t) as $hm) {
                        $k = $taken[$hm . ':00'] ?? null;
                        $state = $k === null ? 'free' : ((int)$k['student_id'] === $sid ? 'mine' : 'taken');
                        if ($state === 'mine') {
                            $booking = ['id' => (int)$k['id'], 'slot' => $hm, 'by_me' => (int)$k['parent_id'] === (int)$parent['id']];
                        }
                        $times[$hm] = $state;
                    }
                    $teachers[] = ['teacher_id' => $tid, 'name' => (string)$t['display_name'], 'subjects' => (string)$mine[$tid]['subjects'],
                        'room' => $t['room'], 'link' => $t['link'] ?: $d['link'], 'times' => $times, 'booking' => $booking];
                }
                if ($teachers) {
                    $out[] = ['child' => $c, 'day' => $d, 'teachers' => $teachers];
                }
            }
        }
        return $out;
    }

    /** Why this parent may not book this time, or null when they may. */
    public static function whyNotBook(array $parent, int $ptmId, int $sid, int $teacherId, string $slot): ?string
    {
        $d = self::find($ptmId);
        if (!$d || !self::on() || $d['status'] !== 'open' || (string)$d['held_on'] < date('Y-m-d')) {
            return 'That meeting is not open for booking.';
        }
        if (strtotime((string)$d['book_until']) <= time()) {
            return 'Booking for that meeting has closed.';
        }
        if (!Guardian::child((int)$parent['id'], $sid) || !self::appliesTo($d, $sid)) {
            return 'That meeting is not for your child.';
        }
        if (!in_array($teacherId, array_map('intval', array_column(Chat::teachersOf($sid), 'id')), true)) {
            return 'That teacher does not teach your child.';
        }
        $t = Db::one('SELECT * FROM ptm_teachers WHERE ptm_id = ? AND teacher_id = ?', [$ptmId, $teacherId]);
        if (!$t || !in_array($slot, self::slots($d, $t), true)) {
            return 'Choose one of the times shown.';
        }
        if (Db::value('SELECT 1 FROM ptm_bookings WHERE ptm_id = ? AND teacher_id = ? AND student_id = ?', [$ptmId, $teacherId, $sid])) {
            return 'You already have a time with this teacher. Cancel it to choose another.';
        }
        return null;
    }

    /** Book a time. Returns the booking's id. */
    public static function book(array $parent, int $ptmId, int $sid, int $teacherId, string $slot): int
    {
        if ($why = self::whyNotBook($parent, $ptmId, $sid, $teacherId, $slot)) {
            throw new InvalidArgumentException($why);
        }
        try {
            return Db::insert('ptm_bookings', ['ptm_id' => $ptmId, 'teacher_id' => $teacherId, 'slot_at' => $slot . ':00', 'student_id' => $sid, 'parent_id' => (int)$parent['id']]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new InvalidArgumentException('That time was just taken. Choose another.');
            }
            throw $e;
        }
    }

    /** A parent cancels a booking for their child, until booking closes. */
    public static function cancelBooking(array $parent, int $bookingId): void
    {
        $k = Db::one('SELECT k.*, d.status, d.book_until FROM ptm_bookings k JOIN ptm_days d ON d.id = k.ptm_id WHERE k.id = ?', [$bookingId]);
        if (!$k || !Guardian::child((int)$parent['id'], (int)$k['student_id'])) {
            throw new InvalidArgumentException('That booking is not yours.');
        }
        if ($k['status'] !== 'open' || strtotime((string)$k['book_until']) <= time()) {
            throw new InvalidArgumentException('Booking has closed: ask the office to change it.');
        }
        Db::run('DELETE FROM ptm_bookings WHERE id = ?', [$bookingId]);
    }

    /** Every booking of a day, for the admin: teacher, time, student and parent. */
    public static function bookings(int $ptmId): array
    {
        return Db::all('SELECT k.*, au.display_name AS teacher_name, s.name AS student_name, s.roll_no, p.name AS parent_name FROM ptm_bookings k
                          JOIN admin_users au ON au.id = k.teacher_id JOIN students s ON s.id = k.student_id JOIN parents p ON p.id = k.parent_id
                         WHERE k.ptm_id = ? ORDER BY au.display_name, k.slot_at', [$ptmId]);
    }

    /** One child's times booked on a day (the inbox), each with the teacher's name. */
    public static function bookedFor(int $ptmId, int $sid): array
    {
        return Db::all('SELECT k.slot_at, au.display_name AS teacher_name FROM ptm_bookings k JOIN admin_users au ON au.id = k.teacher_id
                         WHERE k.ptm_id = ? AND k.student_id = ? ORDER BY k.slot_at', [$ptmId, $sid]);
    }

    /** The admin takes a booking off (the parent can book again). */
    public static function removeBooking(array $staff, int $bookingId): void
    {
        $k = Db::one('SELECT k.*, d.title FROM ptm_bookings k JOIN ptm_days d ON d.id = k.ptm_id WHERE k.id = ?', [$bookingId]);
        if (!$k) {
            throw new InvalidArgumentException('That booking is no longer there.');
        }
        self::managed((int)$k['ptm_id']);
        Db::run('DELETE FROM ptm_bookings WHERE id = ?', [$bookingId]);
        StaffAudit::log('ptm.unbook', $k['title'] . ', ' . substr((string)$k['slot_at'], 0, 5), ['student' => (int)$k['student_id']], $staff);
    }

    /**
     * A teacher's meetings from yesterday on: each day they are at, their
     * hours and link, and their bookings with the student's name, roll number
     * and batches. No parent's name, mobile number or email (F8).
     */
    public static function forTeacher(int $tid): array
    {
        if (!self::on()) {
            return [];
        }
        $out = [];
        foreach (Db::all("SELECT d.*, t.starts_at, t.ends_at, t.room, t.link AS my_link FROM ptm_teachers t JOIN ptm_days d ON d.id = t.ptm_id
                           WHERE t.teacher_id = ? AND d.status <> 'draft' AND d.held_on >= CURDATE() - INTERVAL 1 DAY ORDER BY d.held_on, d.id", [$tid]) as $d) {
            $d['bookings'] = Db::all("SELECT k.slot_at, s.name AS student_name, s.roll_no,
                                             (SELECT GROUP_CONCAT(b.name ORDER BY b.name SEPARATOR ', ') FROM student_batches sb JOIN batches b ON b.id = sb.batch_id
                                               WHERE sb.student_id = s.id AND sb.left_at IS NULL) AS batches
                                        FROM ptm_bookings k JOIN students s ON s.id = k.student_id
                                       WHERE k.ptm_id = ? AND k.teacher_id = ? ORDER BY k.slot_at", [(int)$d['id'], $tid]);
            $out[] = $d;
        }
        return $out;
    }

    /** The reminder the day before, once per booking (from cron/mail.php). Returns emails queued. */
    public static function queueReminders(?int $now = null): int
    {
        if (!self::on()) {
            return 0;
        }
        $tomorrow = date('Y-m-d', strtotime('+1 day', $now ?? time()));
        $n = 0;
        foreach (Db::all("SELECT k.id, k.slot_at, d.title, d.held_on, d.mode, d.place, d.link, t.room, t.link AS t_link, au.display_name AS teacher_name,
                                 s.name AS student_name, p.name AS parent_name, p.email
                            FROM ptm_bookings k JOIN ptm_days d ON d.id = k.ptm_id AND d.status = 'open' AND d.held_on = ?
                            JOIN ptm_teachers t ON t.ptm_id = k.ptm_id AND t.teacher_id = k.teacher_id
                            JOIN admin_users au ON au.id = k.teacher_id JOIN students s ON s.id = k.student_id
                            JOIN parents p ON p.id = k.parent_id AND p.is_active = 1", [$tomorrow]) as $k) {
            $where = $k['mode'] === 'online' ? 'Online: the link is on the parents\' pages.' : trim(($k['place'] ? 'At ' . $k['place'] : '') . ($k['room'] ? ', ' . $k['room'] : '')) . '.';
            $n += (int)Notify::queue((string)$k['email'], 'ptm', 'Tomorrow: meeting with ' . $k['teacher_name'], [
                'Dear ' . $k['parent_name'] . ',',
                'Your meeting with ' . $k['teacher_name'] . ' about ' . $k['student_name'] . ' is tomorrow, ' . date('l j F', (int)strtotime((string)$k['held_on']))
                    . ', at ' . Timetable::time(substr((string)$k['slot_at'], 0, 5)) . '.',
                $where === '.' ? 'Please come on time.' : $where,
            ], null, 'ptm:rem:' . (int)$k['id']);
        }
        return $n;
    }

    /** A parent's bookings, for their download. */
    public static function exportParent(int $pid): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT d.title, d.held_on, k.slot_at, au.display_name AS teacher, s.name AS child, k.created_at FROM ptm_bookings k
                          JOIN ptm_days d ON d.id = k.ptm_id JOIN admin_users au ON au.id = k.teacher_id JOIN students s ON s.id = k.student_id
                         WHERE k.parent_id = ? ORDER BY d.held_on, k.slot_at', [$pid]);
    }

    public static function eraseStudent(int $sid): void
    {
        if (self::ready()) {
            Db::run('DELETE FROM ptm_bookings WHERE student_id = ?', [$sid]);
        }
    }

    public static function eraseParent(int $pid): void
    {
        if (self::ready()) {
            Db::run('DELETE FROM ptm_bookings WHERE parent_id = ?', [$pid]);
        }
    }

    private static function link(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (mb_strlen($v) > 500 || !preg_match('#^https?://#i', $v) || !filter_var($v, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('An online link starts with https:// and is a full address.');
        }
        return $v;
    }
}
