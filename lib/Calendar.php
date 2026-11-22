<?php

/**
 * The institute calendar (Phase 12.3, migration 073): holidays, exams and
 * events, for the whole institute, a branch, a course or one batch. The only
 * reader and writer of calendar_events.
 *
 * - Whether an event is for a batch is decided here and nowhere else
 *   (appliesSql()): the batch's own events, and those with no batch whose
 *   branch (if any) is the batch's and whose course (if any) is the batch's.
 * - **On a holiday a batch's classes are off.** Timetable::classes() asks
 *   holidays() and shows each class still scheduled that day as cancelled,
 *   "Holiday: <title>", writing nothing; so nobody marks it, it is not
 *   emailed as today's class, and the teacher's report does not count it.
 *   No class can be added or moved onto a holiday.
 * - Admins (part academic.calendar) keep it, kept to their branches: an event
 *   for the whole institute or a course of every branch only by an admin kept
 *   to no branch. Each change is a staff_audit line (a holiday takes classes
 *   off).
 */

declare(strict_types=1);

final class Calendar
{
    public const KINDS = ['holiday' => 'Holiday', 'exam' => 'Exam', 'event' => 'Event'];
    public const TITLE_MAX = 150;
    public const DETAILS_MAX = 2000;
    /** The longest an event may run. */
    public const MAX_DAYS = 120;

    private static ?bool $ready = null;
    /** Holidays already read in this request, by range. */
    private static array $memo = [];

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'calendar_events'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('calendar');
    }

    public static function find(int $id): ?array
    {
        return self::ready() ? Db::one('SELECT * FROM calendar_events WHERE id = ?', [$id]) : null;
    }

    /**
     * SQL true when event e is for batch b (aliases), with the batch's row
     * joined as b (branch_id, category).
     */
    private static function appliesSql(string $e = 'e', string $b = 'b'): string
    {
        return "($e.batch_id = $b.id OR ($e.batch_id IS NULL AND ($e.branch_id IS NULL OR $e.branch_id = $b.branch_id)"
            . " AND ($e.category IS NULL OR $e.category = $b.category)))";
    }

    /**
     * Holidays of these batches from $from to $to: [batch id => [Y-m-d => title]].
     * Read once per request and range. Empty while the calendar is off.
     */
    public static function holidays(array $batchIds, string $from, string $to): array
    {
        $batchIds = array_values(array_unique(array_filter(array_map('intval', $batchIds))));
        if (!$batchIds || !self::on()) {
            return [];
        }
        sort($batchIds);
        $key = implode(',', $batchIds) . "|$from|$to";
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        $out = [];
        $rows = Db::all('SELECT b.id AS batch_id, e.title, e.starts_on, e.ends_on FROM calendar_events e JOIN batches b ON ' . self::appliesSql()
            . " WHERE e.kind = 'holiday' AND b.id IN (" . implode(',', $batchIds) . ') AND e.starts_on <= ? AND e.ends_on >= ? ORDER BY e.starts_on, e.id', [$to, $from]);
        foreach ($rows as $r) {
            $d = max(strtotime((string)$r['starts_on']), strtotime($from));
            $end = min(strtotime((string)$r['ends_on']), strtotime($to));
            for (; $d <= $end; $d = strtotime('+1 day', $d)) {
                $out[(int)$r['batch_id']][date('Y-m-d', $d)] ??= (string)$r['title'];
            }
        }
        return self::$memo[$key] = $out;
    }

    /** The holiday's title when this day is a holiday for the batch, else null. */
    public static function holidayOn(int $batchId, string $date): ?string
    {
        return self::holidays([$batchId], $date, $date)[$batchId][$date] ?? null;
    }

    /**
     * Events a student sees from $from to $to: those for any batch they are
     * in now, and those for everyone (or their branch) when in no batch.
     */
    public static function forStudent(int $sid, string $from, string $to): array
    {
        if (!self::on()) {
            return [];
        }
        $batches = Batch::idsOf($sid);
        if ($batches) {
            return self::forBatches($batches, $from, $to);
        }
        $branch = Db::value('SELECT branch_id FROM students WHERE id = ?', [$sid]);
        return Db::all('SELECT e.* FROM calendar_events e WHERE e.batch_id IS NULL AND e.category IS NULL AND (e.branch_id IS NULL'
            . ($branch !== null && $branch !== false ? ' OR e.branch_id = ' . (int)$branch : '') . ') AND e.starts_on <= ? AND e.ends_on >= ? ORDER BY e.starts_on, e.id', [$to, $from]);
    }

    /** Events for any of these batches, each once. */
    public static function forBatches(array $batchIds, string $from, string $to): array
    {
        $batchIds = array_values(array_unique(array_filter(array_map('intval', $batchIds))));
        if (!$batchIds || !self::on()) {
            return [];
        }
        return Db::all('SELECT DISTINCT e.* FROM calendar_events e JOIN batches b ON ' . self::appliesSql()
            . ' WHERE b.id IN (' . implode(',', $batchIds) . ') AND e.starts_on <= ? AND e.ends_on >= ? ORDER BY e.starts_on, e.id', [$to, $from]);
    }

    /** A teacher's: the events of the batches they are on duty in. */
    public static function forTeacher(int $tid, string $from, string $to): array
    {
        return self::forBatches(Teacher::batchIds($tid), $from, $to);
    }

    /** Events the signed-in admin may see and change, from $from to $to. */
    public static function forAdmin(string $from, string $to): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = Db::all('SELECT e.*, br.name AS branch_name, b.name AS batch_name, au.display_name AS created_name FROM calendar_events e
                           LEFT JOIN branches br ON br.id = e.branch_id LEFT JOIN batches b ON b.id = e.batch_id LEFT JOIN admin_users au ON au.id = e.created_by
                          WHERE e.starts_on <= ? AND e.ends_on >= ? ORDER BY e.starts_on, e.id', [$to, $from]);
        return array_values(array_filter($rows, static fn($r) => self::maySee($r)));
    }

    /** Whether the signed-in admin sees this event: theirs to keep, or for every branch. */
    public static function maySee(array $e): bool
    {
        if (Branch::scope() === null || ($e['batch_id'] === null && $e['branch_id'] === null)) {
            return true;
        }
        return self::mayEdit($e);
    }

    /** Whether the signed-in admin may change this event. */
    public static function mayEdit(array $e): bool
    {
        $scope = Branch::scope();
        if ($scope === null) {
            return true;
        }
        if ($e['batch_id'] !== null) {
            $b = Batch::find((int)$e['batch_id']);
            return $b && Branch::allows($b['branch_id'] !== null ? (int)$b['branch_id'] : null);
        }
        return $e['branch_id'] !== null && in_array((int)$e['branch_id'], $scope, true);
    }

    /** Who an event is for, in words. */
    public static function scopeLabel(array $e): string
    {
        if ($e['batch_id'] !== null) {
            return 'Batch ' . ($e['batch_name'] ?? Db::value('SELECT name FROM batches WHERE id = ?', [(int)$e['batch_id']]) ?: '');
        }
        $parts = [];
        if ($e['category'] !== null) {
            $parts[] = (string)$e['category'];
        }
        if ($e['branch_id'] !== null) {
            $parts[] = (string)($e['branch_name'] ?? Db::value('SELECT name FROM branches WHERE id = ?', [(int)$e['branch_id']]) ?: '') . ' branch';
        }
        return $parts ? implode(', ', $parts) : 'Everyone';
    }

    /** "3 Nov" or "3 – 5 Nov 2026". */
    public static function days(array $e): string
    {
        $a = strtotime((string)$e['starts_on']);
        $b = strtotime((string)$e['ends_on']);
        if ($a === $b) {
            return date('D j M Y', $a);
        }
        return date('j M', $a) . ' – ' . date('j M Y', $b);
    }

    /** Add ($id 0) or change an event. Returns its id. */
    public static function save(array $staff, int $id, array $in): int
    {
        if (!self::ready()) {
            throw new InvalidArgumentException('Run migration 073 first.');
        }
        $old = $id > 0 ? self::find($id) : null;
        if ($id > 0 && (!$old || !self::mayEdit($old))) {
            throw new InvalidArgumentException('That event is not one you can change.');
        }
        $kind = (string)($in['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Choose holiday, exam or event.');
        }
        $title = trim(preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new InvalidArgumentException('Give it a name of up to ' . self::TITLE_MAX . ' characters.');
        }
        $details = trim(str_replace("\r\n", "\n", (string)($in['details'] ?? '')));
        if (mb_strlen($details) > self::DETAILS_MAX) {
            throw new InvalidArgumentException('The details can be up to ' . self::DETAILS_MAX . ' characters.');
        }
        $from = Timetable::date((string)($in['starts_on'] ?? ''), 'The first day');
        $to = trim((string)($in['ends_on'] ?? '')) === '' ? $from : Timetable::date((string)$in['ends_on'], 'The last day');
        if (!$from || !$to || $to < $from) {
            throw new InvalidArgumentException('Give the first day, and a last day on or after it.');
        }
        if ((strtotime($to) - strtotime($from)) / 86400 >= self::MAX_DAYS) {
            throw new InvalidArgumentException('An event can run for up to ' . self::MAX_DAYS . ' days.');
        }
        $scope = Branch::scope();
        $batchId = (int)($in['batch_id'] ?? 0);
        $branchId = (int)($in['branch_id'] ?? 0);
        $category = trim((string)($in['category'] ?? ''));
        if ($batchId > 0) {
            $b = Batch::find($batchId);
            if (!$b || !Branch::allows($b['branch_id'] !== null ? (int)$b['branch_id'] : null)) {
                throw new InvalidArgumentException('Choose a batch of yours.');
            }
            $branchId = 0;
            $category = '';
        } else {
            if ($category !== '' && !in_array($category, Course::names(), true)) {
                throw new InvalidArgumentException('Choose a course from the list.');
            }
            if ($branchId > 0 && !array_key_exists($branchId, Branch::options(null, false))) {
                throw new InvalidArgumentException('Choose a branch of yours.');
            }
            if ($scope !== null && $branchId === 0) {
                throw new InvalidArgumentException('Choose one of your branches, or a batch: an event for every branch is for an admin of every branch.');
            }
        }
        $row = [
            'kind' => $kind, 'title' => $title, 'details' => $details !== '' ? $details : null, 'starts_on' => $from, 'ends_on' => $to,
            'branch_id' => $branchId ?: null, 'category' => $category !== '' ? $category : null, 'batch_id' => $batchId ?: null,
        ];
        if ($old) {
            Db::update('calendar_events', $row, 'id = ?', [$id]);
        } else {
            $id = Db::insert('calendar_events', $row + ['created_by' => (int)$staff['id']]);
        }
        self::$memo = [];
        StaffAudit::log($old ? 'calendar.change' : 'calendar.add', self::KINDS[$kind] . ': ' . $title . ' (' . self::days($row) . ')', ['for' => self::scopeLabel($row)], $staff);
        return $id;
    }

    public static function delete(array $staff, int $id): void
    {
        $e = self::find($id);
        if (!$e || !self::mayEdit($e)) {
            throw new InvalidArgumentException('That event is not one you can change.');
        }
        Db::run('DELETE FROM calendar_events WHERE id = ?', [$id]);
        self::$memo = [];
        StaffAudit::log('calendar.delete', self::KINDS[$e['kind']] . ': ' . $e['title'] . ' (' . self::days($e) . ')', [], $staff);
    }
}
