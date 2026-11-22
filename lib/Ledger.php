<?php

/**
 * The institute's income and expense book (Phase 13.3, migration 076,
 * decision F49). The only reader and writer of ledger_categories and
 * ledger_entries.
 *
 * - An entry is money spent or received outside fees and plans: rent, bills,
 *   salaries, books sold. It is never changed or deleted: a wrong one is
 *   cancelled with a reason (kept, shown struck out, left out of the sums) and
 *   entered again. Both are staff_audit lines.
 * - The month's statement adds what is kept elsewhere without copying it:
 *   fees received (Fees::receivedTotals(), net of reversals) and, for an admin
 *   of every branch, plans and teachers' products sold (Revenue, live payments
 *   only). Expenses and other income come from the entries.
 * - Admins with the part money.ledger, kept to their branches: an entry of no
 *   branch (the whole institute's) is seen and made only by an admin kept to
 *   no branch. Teachers and editors never see it.
 * - A bill is a photo or PDF by its content (rule 8), our own name, in
 *   uploads/ledger/ (deny-all), read only through admin/ledger_bill.php.
 * - source/source_id: an entry made by another part of the app (salaries,
 *   lib/Payroll.php), once each.
 */

declare(strict_types=1);

final class Ledger
{
    public const KINDS = ['expense' => 'Expense', 'income' => 'Income'];
    public const METHODS = ['cash' => 'Cash', 'upi' => 'UPI', 'bank' => 'Bank transfer', 'cheque' => 'Cheque', 'card' => 'Card', 'other' => 'Other'];
    public const DIR = 'ledger';
    /** How far back an entry may be dated. */
    public const BACK_DAYS = 400;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ledger_entries'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('ledger');
    }

    // ---- heads ---------------------------------------------------------------------------------------

    public static function categories(?string $kind = null, bool $activeOnly = false): array
    {
        if (!self::ready()) {
            return [];
        }
        $where = [];
        $args = [];
        if ($kind !== null) {
            $where[] = 'kind = ?';
            $args[] = $kind;
        }
        if ($activeOnly) {
            $where[] = 'is_active = 1';
        }
        return Db::all('SELECT c.*, (SELECT COUNT(*) FROM ledger_entries e WHERE e.category_id = c.id) AS used FROM ledger_categories c'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY kind, sort_order, name', $args);
    }

    /** Add ($id 0) a head, or rename one; its kind is fixed once made. */
    public static function saveCategory(array $staff, int $id, string $kind, string $name): int
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('Give the head a name of 2 to 80 characters.');
        }
        if ($id > 0) {
            $c = Db::one('SELECT * FROM ledger_categories WHERE id = ?', [$id]);
            if (!$c) {
                throw new InvalidArgumentException('That head is not there.');
            }
            $kind = (string)$c['kind'];
        } elseif (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Choose expense or income.');
        }
        if (Db::value('SELECT 1 FROM ledger_categories WHERE kind = ? AND name = ? AND id <> ?', [$kind, $name, $id])) {
            throw new InvalidArgumentException('There is already a head of that name.');
        }
        if ($id > 0) {
            Db::update('ledger_categories', ['name' => $name], 'id = ?', [$id]);
        } else {
            $id = Db::insert('ledger_categories', ['kind' => $kind, 'name' => $name, 'sort_order' => 50]);
        }
        StaffAudit::log('ledger.head', self::KINDS[$kind] . ' head: ' . $name, [], $staff);
        return $id;
    }

    /** Switch a head off (it stays on old entries) or on again. */
    public static function setCategoryActive(array $staff, int $id, bool $on): void
    {
        $c = Db::one('SELECT * FROM ledger_categories WHERE id = ?', [$id]);
        if (!$c) {
            throw new InvalidArgumentException('That head is not there.');
        }
        Db::update('ledger_categories', ['is_active' => $on ? 1 : 0], 'id = ?', [$id]);
        StaffAudit::log('ledger.head', self::KINDS[$c['kind']] . ' head ' . ($on ? 'on' : 'off') . ': ' . $c['name'], [], $staff);
    }

    // ---- entries -------------------------------------------------------------------------------------

    /**
     * Record money spent or received. $file is an uploaded bill or null.
     *
     * @param array{source?:string,source_id?:int} $from another part of the app making it (salaries)
     */
    public static function add(array $staff, array $in, ?array $file = null, array $from = []): int
    {
        if (!self::ready()) {
            throw new InvalidArgumentException('Run migration 076 first.');
        }
        $kind = (string)($in['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Choose expense or income.');
        }
        $cat = Db::one('SELECT * FROM ledger_categories WHERE id = ? AND kind = ? AND is_active = 1', [(int)($in['category_id'] ?? 0), $kind]);
        if (!$cat) {
            throw new InvalidArgumentException('Choose a head for the ' . strtolower(self::KINDS[$kind]) . '.');
        }
        $amount = Fees::paise((string)($in['amount'] ?? ''));
        if ($amount === null) {
            throw new InvalidArgumentException('Give the amount in rupees.');
        }
        $d = DateTime::createFromFormat('!Y-m-d', (string)($in['entry_date'] ?? ''));
        if (!$d || $d->format('Y-m-d') > date('Y-m-d') || $d->format('Y-m-d') < date('Y-m-d', strtotime('-' . self::BACK_DAYS . ' days'))) {
            throw new InvalidArgumentException('Choose the day: today or earlier, within ' . self::BACK_DAYS . ' days.');
        }
        $method = (string)($in['method'] ?? '');
        if (!isset(self::METHODS[$method])) {
            throw new InvalidArgumentException('Choose how it was paid.');
        }
        $branch = (int)($in['branch_id'] ?? 0);
        if (Branch::on()) {
            if ($branch > 0 && !array_key_exists($branch, Branch::options(null, false))) {
                throw new InvalidArgumentException('Choose a branch of yours.');
            }
            if ($branch === 0 && Branch::scope() !== null) {
                throw new InvalidArgumentException('Choose one of your branches.');
            }
        } else {
            $branch = 0;
        }
        $bill = null;
        if ($file !== null && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $bill = Homework::store($file, ['pdf', 'jpg', 'png', 'webp'], 'bill', self::DIR);
        }
        try {
            $id = Db::insert('ledger_entries', [
                'entry_date' => $d->format('Y-m-d'), 'kind' => $kind, 'category_id' => (int)$cat['id'], 'amount_paise' => $amount, 'method' => $method,
                'party' => mb_substr(trim((string)($in['party'] ?? '')), 0, 120) ?: null,
                'reference' => mb_substr(trim((string)($in['reference'] ?? '')), 0, 80) ?: null,
                'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 255) ?: null,
                'branch_id' => $branch ?: null,
                'bill_path' => $bill['path'] ?? null, 'bill_name' => $bill['name'] ?? null, 'bill_ext' => $bill['ext'] ?? null,
                'source' => $from['source'] ?? null, 'source_id' => $from['source_id'] ?? null,
                'created_by' => (int)$staff['id'],
            ]);
        } catch (Throwable $e) {
            Homework::remove($bill['path'] ?? null, self::DIR);
            throw $e;
        }
        StaffAudit::log('ledger.add', self::KINDS[$kind] . ': ' . $cat['name'] . ' ' . Fees::money($amount) . ' (' . $d->format('j M Y') . ')', ['party' => $in['party'] ?? null], $staff);
        return $id;
    }

    public static function find(int $id): ?array
    {
        return self::ready() ? Db::one('SELECT e.*, c.name AS category FROM ledger_entries e JOIN ledger_categories c ON c.id = e.category_id WHERE e.id = ?', [$id]) : null;
    }

    /** Whether the signed-in admin may see this entry: one of their branches, or any for an admin of every branch. */
    public static function allows(array $e): bool
    {
        return Branch::scope() === null || Branch::allows($e['branch_id'] !== null ? (int)$e['branch_id'] : null);
    }

    /** Cancel a wrong entry, with a reason. It stays, struck out and left out of the sums. */
    public static function cancel(array $staff, int $id, string $reason): void
    {
        $e = self::find($id);
        if (!$e || !self::allows($e)) {
            throw new InvalidArgumentException('That entry is not one you can change.');
        }
        $reason = mb_substr(trim($reason), 0, 255);
        if ($reason === '') {
            throw new InvalidArgumentException('Say why the entry is cancelled.');
        }
        if (Db::run('UPDATE ledger_entries SET cancelled_at = NOW(), cancelled_by = ?, cancel_reason = ? WHERE id = ? AND cancelled_at IS NULL',
            [(int)$staff['id'], $reason, $id])->rowCount() !== 1) {
            throw new InvalidArgumentException('That entry is already cancelled.');
        }
        StaffAudit::log('ledger.cancel', self::KINDS[$e['kind']] . ': ' . $e['category'] . ' ' . Fees::money((int)$e['amount_paise']) . ' (' . date('j M Y', (int)strtotime((string)$e['entry_date'])) . ')',
            ['reason' => $reason], $staff);
    }

    /** SQL for the signed-in admin's entries (alias e), with an optional branch chosen. */
    private static function scopeSql(int $branchId = 0): string
    {
        $sql = Branch::andIn('e');
        if ($branchId > 0) {
            $sql .= ' AND e.branch_id = ' . $branchId;
        }
        return $sql;
    }

    /**
     * Entries from $from to $to, newest first, for the admin: $kind '' for
     * both, $categoryId 0 for every head, $branchId 0 for every branch of theirs.
     */
    public static function entries(string $from, string $to, string $kind = '', int $categoryId = 0, int $branchId = 0): array
    {
        if (!self::ready()) {
            return [];
        }
        $sql = 'SELECT e.*, c.name AS category, b.name AS branch_name, au.display_name AS created_name, cx.display_name AS cancelled_name
                  FROM ledger_entries e JOIN ledger_categories c ON c.id = e.category_id LEFT JOIN branches b ON b.id = e.branch_id
                  LEFT JOIN admin_users au ON au.id = e.created_by LEFT JOIN admin_users cx ON cx.id = e.cancelled_by
                 WHERE e.entry_date BETWEEN ? AND ?' . self::scopeSql($branchId);
        $args = [$from, $to];
        if (isset(self::KINDS[$kind])) {
            $sql .= ' AND e.kind = ?';
            $args[] = $kind;
        }
        if ($categoryId > 0) {
            $sql .= ' AND e.category_id = ?';
            $args[] = $categoryId;
        }
        return Db::all($sql . ' ORDER BY e.entry_date DESC, e.id DESC LIMIT 2000', $args);
    }

    /**
     * A month's statement ('Y-m'), for the admin's branches or one of them:
     * income (fees, plans and products for an admin of every branch, other
     * income by head), expenses by head, the net, and last month's totals.
     */
    public static function statement(string $month, int $branchId = 0): array
    {
        $from = $month . '-01';
        $to = date('Y-m-t', (int)strtotime($from));
        $out = self::totals($from, $to, $branchId);
        $prevFrom = date('Y-m-01', (int)strtotime($from . ' -1 month'));
        $prev = self::totals($prevFrom, date('Y-m-t', (int)strtotime($prevFrom)), $branchId);
        return $out + ['month' => $month, 'from' => $from, 'to' => $to,
            'prev' => ['month' => substr($prevFrom, 0, 7), 'income' => $prev['income'], 'expense' => $prev['expense'], 'net' => $prev['net']]];
    }

    private static function totals(string $from, string $to, int $branchId): array
    {
        $income = [];
        $fees = Fees::ready() ? Fees::receivedTotals($from, $to, $branchId) : 0;
        if ($fees !== 0) {
            $income[] = ['head' => 'Fees received', 'paise' => $fees, 'from' => 'fees'];
        }
        // Plans and teachers' products are the whole site's: shown to an admin of every branch looking at every branch.
        if ($branchId === 0 && Branch::scope() === null) {
            if (Features::on('plans') && ($p = (int)(Revenue::summary($from, $to)['income'] ?? 0)) !== 0) {
                $income[] = ['head' => 'Plans sold', 'paise' => $p, 'from' => 'plans'];
            }
            if (($t = Revenue::tutorIncome($from, $to)) !== 0) {
                $income[] = ['head' => 'Teachers\' products sold', 'paise' => $t, 'from' => 'plans'];
            }
        }
        $expense = [];
        if (self::ready()) {
            foreach (Db::all('SELECT e.kind, c.name, SUM(e.amount_paise) AS paise FROM ledger_entries e JOIN ledger_categories c ON c.id = e.category_id
                               WHERE e.cancelled_at IS NULL AND e.entry_date BETWEEN ? AND ?' . self::scopeSql($branchId) . '
                               GROUP BY e.kind, c.id, c.name ORDER BY e.kind, c.sort_order, c.name', [$from, $to]) as $r) {
                $line = ['head' => (string)$r['name'], 'paise' => (int)$r['paise'], 'from' => 'book'];
                if ($r['kind'] === 'income') {
                    $income[] = $line;
                } else {
                    $expense[] = $line;
                }
            }
        }
        $in = (int)array_sum(array_column($income, 'paise'));
        $ex = (int)array_sum(array_column($expense, 'paise'));
        return ['income_lines' => $income, 'expense_lines' => $expense, 'income' => $in, 'expense' => $ex, 'net' => $in - $ex];
    }

    /** Send a bill after the page has checked who asks. */
    public static function sendBill(array $e, bool $download): void
    {
        if (empty($e['bill_path'])) {
            http_response_code(404);
            exit('This entry has no bill.');
        }
        Homework::send((string)$e['bill_path'], (string)$e['bill_name'], (string)$e['bill_ext'], !$download, self::DIR);
    }
}
