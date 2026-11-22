<?php

/**
 * Staff salaries (Phase 13.4, migration 077, decision F31). The only reader
 * and writer of salary_profiles, salary_runs and salary_slips.
 *
 * - A profile says how someone is paid from a day on: a fixed sum each
 *   month, by teaching hours, or by classes taught (both from
 *   Attendance::hours(), so a class marked taught by its runner, a substitute
 *   included); fixed allowances and deductions; whether unpaid leave (Leave,
 *   kind 'unpaid') is cut. A later profile replaces it; the old one stays for
 *   the months it covered.
 * - A month's run is a draft worked out from the profile in force on the
 *   month's last day; an admin adds a bonus or an advance recovered, with a
 *   note, and can work it out again (keeping those) until it is final.
 *   Final locks every figure. Paying a slip records the day, how and a
 *   reference once, and puts a Salaries expense on the book (Ledger::add(),
 *   source 'salary', once per slip).
 * - **Salaries are staff's personal data**: the part money.payroll is shut
 *   for admins until the super admin opens it (StaffAccess::ADMIN_OFF); an
 *   admin kept to branches sees their branches' staff (and staff of no
 *   branch); finalising a month is for an admin of every branch. Each staff
 *   member sees only their own final slips. Every change is a staff_audit
 *   line.
 * - Not worked out: PF, ESI, TDS, professional tax, bank transfer files.
 */

declare(strict_types=1);

final class Payroll
{
    public const KINDS = ['monthly' => 'Fixed each month', 'hourly' => 'By teaching hours', 'per_class' => 'By classes taught'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'salary_slips'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('payroll');
    }

    // ---- who ------------------------------------------------------------------------------------------

    /** SQL keeping staff (alias) to the signed-in admin's branches, and those of no branch. */
    private static function scopeSql(string $alias = 'au'): string
    {
        $scope = Branch::scope();
        if ($scope === null) {
            return '';
        }
        $ids = implode(',', array_map('intval', $scope));
        return " AND (NOT EXISTS (SELECT 1 FROM staff_branches sb_p WHERE sb_p.admin_user_id = $alias.id)
                      OR EXISTS (SELECT 1 FROM staff_branches sb_p WHERE sb_p.admin_user_id = $alias.id AND sb_p.branch_id IN ($ids)))";
    }

    /** Staff the admin may pay: admins, editors and teachers in use (never the super admin). */
    public static function staff(): array
    {
        return Db::all("SELECT au.id, au.display_name, au.role FROM admin_users au
                         WHERE au.is_active = 1 AND au.role IN (?, ?, ?)" . self::scopeSql() . ' ORDER BY au.display_name', [ROLE_ADMIN, ROLE_EDITOR, ROLE_TEACHER]);
    }

    private static function staffAllowed(int $staffId): array
    {
        foreach (self::staff() as $s) {
            if ((int)$s['id'] === $staffId) {
                return $s;
            }
        }
        throw new InvalidArgumentException('That staff member is not one you can pay.');
    }

    // ---- profiles -------------------------------------------------------------------------------------

    /** The profile in force on a day (Y-m-d), or null. */
    public static function profile(int $staffId, string $onDay): ?array
    {
        return self::ready() ? Db::one('SELECT * FROM salary_profiles WHERE staff_id = ? AND starts_on <= ? ORDER BY starts_on DESC LIMIT 1', [$staffId, $onDay]) : null;
    }

    /** Every profile a staff member has had, newest first. */
    public static function profiles(int $staffId): array
    {
        return self::ready() ? Db::all('SELECT * FROM salary_profiles WHERE staff_id = ? ORDER BY starts_on DESC', [$staffId]) : [];
    }

    /** A profile from a day on. */
    public static function setProfile(array $admin, int $staffId, array $in): int
    {
        $s = self::staffAllowed($staffId);
        $kind = (string)($in['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Choose how they are paid.');
        }
        $rate = Fees::paise((string)($in['rate'] ?? ''));
        if ($rate === null) {
            throw new InvalidArgumentException($kind === 'monthly' ? 'Give the monthly salary in rupees.' : ($kind === 'hourly' ? 'Give the pay for an hour in rupees.' : 'Give the pay for a class in rupees.'));
        }
        $money = static function (string $v, string $what): int {
            if (trim($v) === '') {
                return 0;
            }
            $p = Fees::paise($v);
            if ($p === null) {
                throw new InvalidArgumentException('Give ' . $what . ' in rupees, or leave it empty.');
            }
            return $p;
        };
        $d = DateTime::createFromFormat('!Y-m-d', (string)($in['starts_on'] ?? ''));
        if (!$d) {
            throw new InvalidArgumentException('Give the day it starts from.');
        }
        if (Db::value('SELECT 1 FROM salary_profiles WHERE staff_id = ? AND starts_on = ?', [$staffId, $d->format('Y-m-d')])) {
            throw new InvalidArgumentException('There is already a profile from that day. Choose another day.');
        }
        $id = Db::insert('salary_profiles', [
            'staff_id' => $staffId, 'kind' => $kind, 'rate_paise' => $rate,
            'allowances_paise' => $money((string)($in['allowances'] ?? ''), 'the allowances'), 'deductions_paise' => $money((string)($in['deductions'] ?? ''), 'the deductions'),
            'cut_unpaid_leave' => !empty($in['cut_unpaid_leave']) ? 1 : 0, 'starts_on' => $d->format('Y-m-d'),
            'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 255) ?: null, 'created_by' => (int)$admin['id'],
        ]);
        StaffAudit::log('payroll.profile', $s['display_name'] . ': ' . self::KINDS[$kind] . ' ' . Fees::money($rate) . ' from ' . $d->format('j M Y'), [], $admin);
        return $id;
    }

    // ---- a month ----------------------------------------------------------------------------------------

    public static function run(int $id): ?array
    {
        return self::ready() ? Db::one('SELECT * FROM salary_runs WHERE id = ?', [$id]) : null;
    }

    public static function runs(): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT r.*, (SELECT COUNT(*) FROM salary_slips s WHERE s.run_id = r.id) AS slips,
                               (SELECT COALESCE(SUM(s.net_paise), 0) FROM salary_slips s WHERE s.run_id = r.id) AS total,
                               (SELECT COUNT(*) FROM salary_slips s WHERE s.run_id = r.id AND s.paid_on IS NOT NULL) AS paid
                          FROM salary_runs r ORDER BY r.month DESC LIMIT 36');
    }

    /** Work out one staff member's month from their profile, hours and leave. */
    public static function workOut(array $profile, int $staffId, string $month): array
    {
        $rate = (int)$profile['rate_paise'];
        $units = 0.0;
        $base = 0;
        $hours = null;
        if ($profile['kind'] !== 'monthly') {
            $hours = Timetable::ready() && Attendance::ready() ? Attendance::hours($staffId, $month) : ['classes' => 0, 'class_minutes' => 0];
        }
        if ($profile['kind'] === 'monthly') {
            $base = $rate;
        } elseif ($profile['kind'] === 'hourly') {
            $units = round((int)$hours['class_minutes'] / 60, 2);
            $base = (int)round($rate * (int)$hours['class_minutes'] / 60);
        } else {
            $units = (float)(int)$hours['classes'];
            $base = $rate * (int)$hours['classes'];
        }
        $leaveDays = 0.0;
        $leave = 0;
        if ((int)$profile['cut_unpaid_leave'] && $profile['kind'] === 'monthly') {
            $leaveDays = Leave::daysIn($staffId, $month, 'unpaid');
            $leave = (int)round($rate * $leaveDays / (int)date('t', (int)strtotime($month . '-01')));
        }
        return ['kind' => $profile['kind'], 'rate_paise' => $rate, 'units' => $units, 'base_paise' => $base,
            'allowances_paise' => (int)$profile['allowances_paise'], 'deductions_paise' => (int)$profile['deductions_paise'],
            'leave_days' => $leaveDays, 'leave_paise' => $leave];
    }

    private static function net(array $s): int
    {
        return (int)$s['base_paise'] + (int)$s['allowances_paise'] - (int)$s['deductions_paise'] - (int)$s['leave_paise'] + (int)$s['bonus_paise'] - (int)$s['advance_paise'];
    }

    /** Start a month's run: a draft slip for each staff member with a profile in force. Returns the run's id. */
    public static function startRun(array $admin, string $month): int
    {
        if (!self::ready()) {
            throw new InvalidArgumentException('Run migration 077 first.');
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $month > date('Y-m')) {
            throw new InvalidArgumentException('Choose this month or an earlier one.');
        }
        if (Db::value('SELECT 1 FROM salary_runs WHERE month = ?', [$month])) {
            throw new InvalidArgumentException('That month has been started already.');
        }
        $id = Db::insert('salary_runs', ['month' => $month, 'created_by' => (int)$admin['id']]);
        self::fill($id, $month);
        StaffAudit::log('payroll.run', 'Salaries for ' . date('F Y', (int)strtotime($month . '-01')), [], $admin);
        return $id;
    }

    /** Draft slips worked out (again), keeping each bonus, advance and note; a slip for anyone new. */
    private static function fill(int $runId, string $month): void
    {
        $last = date('Y-m-t', (int)strtotime($month . '-01'));
        $have = array_column(Db::all('SELECT * FROM salary_slips WHERE run_id = ?', [$runId]), null, 'staff_id');
        foreach (Db::all("SELECT id FROM admin_users WHERE is_active = 1 AND role IN (?, ?, ?)", [ROLE_ADMIN, ROLE_EDITOR, ROLE_TEACHER]) as $st) {
            $sid = (int)$st['id'];
            $p = self::profile($sid, $last);
            if (!$p) {
                continue;
            }
            $row = self::workOut($p, $sid, $month);
            $old = $have[$sid] ?? null;
            $row += ['bonus_paise' => (int)($old['bonus_paise'] ?? 0), 'advance_paise' => (int)($old['advance_paise'] ?? 0)];
            $row['net_paise'] = self::net($row);
            if ($old) {
                Db::update('salary_slips', $row, 'id = ?', [(int)$old['id']]);
            } else {
                Db::insert('salary_slips', $row + ['run_id' => $runId, 'staff_id' => $sid]);
            }
        }
    }

    /** Work a draft month out again (hours or leave changed since). */
    public static function refresh(array $admin, int $runId): void
    {
        $r = self::run($runId);
        if (!$r || $r['status'] !== 'draft') {
            throw new InvalidArgumentException('Only a draft month can be worked out again.');
        }
        self::fill($runId, (string)$r['month']);
        StaffAudit::log('payroll.run', 'Salaries for ' . date('F Y', (int)strtotime($r['month'] . '-01')) . ' worked out again', [], $admin);
    }

    /** The slips of a run the admin may see, with names. */
    public static function slips(int $runId): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT s.*, au.display_name, au.role FROM salary_slips s JOIN admin_users au ON au.id = s.staff_id
                         WHERE s.run_id = ?' . self::scopeSql() . ' ORDER BY au.display_name', [$runId]);
    }

    public static function slip(int $id): ?array
    {
        return self::ready() ? Db::one('SELECT s.*, r.month, r.status AS run_status, au.display_name, au.role FROM salary_slips s
                                          JOIN salary_runs r ON r.id = s.run_id JOIN admin_users au ON au.id = s.staff_id WHERE s.id = ?', [$id]) : null;
    }

    private static function slipAllowed(int $slipId): array
    {
        $s = self::slip($slipId);
        if (!$s) {
            throw new InvalidArgumentException('That slip is not there.');
        }
        self::staffAllowed((int)$s['staff_id']);
        return $s;
    }

    /** May the signed-in admin see this slip? */
    public static function mayOpen(array $slip): bool
    {
        try {
            self::staffAllowed((int)$slip['staff_id']);
            return true;
        } catch (InvalidArgumentException $e) {
            return false;
        }
    }

    /** A bonus or an advance recovered, with a note, on a draft slip. */
    public static function adjust(array $admin, int $slipId, string $bonus, string $advance, string $note): void
    {
        $s = self::slipAllowed($slipId);
        if ($s['run_status'] !== 'draft') {
            throw new InvalidArgumentException('That month is final.');
        }
        $money = static function (string $v): int {
            if (trim($v) === '') {
                return 0;
            }
            $p = Fees::paise($v);
            if ($p === null) {
                throw new InvalidArgumentException('Give the bonus and the advance in rupees, or leave them empty.');
            }
            return $p;
        };
        $s['bonus_paise'] = $money($bonus);
        $s['advance_paise'] = $money($advance);
        $note = mb_substr(trim($note), 0, 255);
        if (($s['bonus_paise'] || $s['advance_paise']) && $note === '') {
            throw new InvalidArgumentException('Say what the bonus or advance is for.');
        }
        Db::update('salary_slips', ['bonus_paise' => $s['bonus_paise'], 'advance_paise' => $s['advance_paise'], 'note' => $note ?: null, 'net_paise' => self::net($s)], 'id = ?', [$slipId]);
        StaffAudit::log('payroll.adjust', $s['display_name'] . ', ' . date('F Y', (int)strtotime($s['month'] . '-01')),
            ['bonus' => $s['bonus_paise'], 'advance' => $s['advance_paise'], 'note' => $note], $admin);
    }

    /** Lock a month. For an admin of every branch; never with a slip below nothing. */
    public static function finalise(array $admin, int $runId): void
    {
        $r = self::run($runId);
        if (!$r || $r['status'] !== 'draft') {
            throw new InvalidArgumentException('Only a draft month can be made final.');
        }
        if (Branch::scope() !== null) {
            throw new InvalidArgumentException('Making a month final is for an admin of every branch.');
        }
        if (Db::value('SELECT 1 FROM salary_slips WHERE run_id = ? AND net_paise < 0', [$runId])) {
            throw new InvalidArgumentException('A slip comes to less than nothing. Change its advance first.');
        }
        Db::update('salary_runs', ['status' => 'final', 'finalised_by' => (int)$admin['id'], 'finalised_at' => date('Y-m-d H:i:s')], 'id = ?', [$runId]);
        StaffAudit::log('payroll.final', 'Salaries for ' . date('F Y', (int)strtotime($r['month'] . '-01')) . ' made final', [], $admin);
    }

    /** Delete a draft month (and its slips). */
    public static function deleteRun(array $admin, int $runId): void
    {
        $r = self::run($runId);
        if (!$r || $r['status'] !== 'draft') {
            throw new InvalidArgumentException('Only a draft month can be deleted.');
        }
        Db::run('DELETE FROM salary_runs WHERE id = ?', [$runId]);
        StaffAudit::log('payroll.run', 'Salaries for ' . date('F Y', (int)strtotime($r['month'] . '-01')) . ' deleted (draft)', [], $admin);
    }

    /**
     * Record that a final slip was paid, once, and put a Salaries expense on
     * the book. Returns the book's entry id, or null when it could not go
     * there (the book off, or no Salaries head).
     */
    public static function markPaid(array $admin, int $slipId, array $in): ?int
    {
        $s = self::slipAllowed($slipId);
        if ($s['run_status'] !== 'final') {
            throw new InvalidArgumentException('Make the month final before paying.');
        }
        $d = DateTime::createFromFormat('!Y-m-d', (string)($in['paid_on'] ?? ''));
        if (!$d || $d->format('Y-m-d') > date('Y-m-d')) {
            throw new InvalidArgumentException('Give the day it was paid: today or earlier.');
        }
        $method = (string)($in['method'] ?? '');
        if (!isset(Ledger::METHODS[$method])) {
            throw new InvalidArgumentException('Choose how it was paid.');
        }
        $ref = mb_substr(trim((string)($in['reference'] ?? '')), 0, 80);
        $claimed = Db::run('UPDATE salary_slips SET paid_on = ?, paid_method = ?, paid_reference = ?, paid_by = ?, paid_at = NOW() WHERE id = ? AND paid_on IS NULL',
            [$d->format('Y-m-d'), $method, $ref ?: null, (int)$admin['id'], $slipId])->rowCount();
        if ($claimed !== 1) {
            throw new InvalidArgumentException('That slip is already paid.');
        }
        $entry = null;
        $head = Ledger::on() ? Db::value("SELECT id FROM ledger_categories WHERE kind = 'expense' AND is_active = 1 AND name LIKE 'Salar%' ORDER BY sort_order LIMIT 1") : null;
        if ($head && (int)$s['net_paise'] > 0) {
            $branches = Branch::on() ? Branch::ofStaff((int)$s['staff_id']) : [];
            $scope = Branch::scope();
            $branch = count($branches) === 1 ? $branches[0] : ($scope[0] ?? 0);
            try {
                $entry = Ledger::add($admin, ['kind' => 'expense', 'category_id' => (int)$head, 'amount' => number_format((int)$s['net_paise'] / 100, 2, '.', ''),
                    'entry_date' => $d->format('Y-m-d'), 'method' => $method, 'party' => (string)$s['display_name'], 'reference' => $ref,
                    'note' => 'Salary for ' . date('F Y', (int)strtotime($s['month'] . '-01')) . ' (slip #' . $slipId . ')', 'branch_id' => $branch],
                    null, ['source' => 'salary', 'source_id' => $slipId]);
                Db::update('salary_slips', ['ledger_entry_id' => $entry], 'id = ?', [$slipId]);
            } catch (Throwable $e) {
                error_log('salary to the book: ' . $e->getMessage());
                $entry = null;
            }
        }
        StaffAudit::log('payroll.paid', $s['display_name'] . ', ' . date('F Y', (int)strtotime($s['month'] . '-01')) . ' ' . Fees::money((int)$s['net_paise']), ['method' => $method], $admin);
        return $entry;
    }

    // ---- a staff member's own ---------------------------------------------------------------------------

    /** Their own final slips, newest first. */
    public static function mine(int $staffId): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all("SELECT s.*, r.month FROM salary_slips s JOIN salary_runs r ON r.id = s.run_id
                         WHERE s.staff_id = ? AND r.status = 'final' ORDER BY r.month DESC", [$staffId]);
    }

    public static function hasSlips(int $staffId): bool
    {
        return self::on() && (bool)Db::value("SELECT 1 FROM salary_slips s JOIN salary_runs r ON r.id = s.run_id WHERE s.staff_id = ? AND r.status = 'final' LIMIT 1", [$staffId]);
    }

    /** One of their own final slips, or null. */
    public static function mySlip(int $staffId, int $slipId): ?array
    {
        $s = self::slip($slipId);
        return $s && (int)$s['staff_id'] === $staffId && $s['run_status'] === 'final' ? $s : null;
    }
}
