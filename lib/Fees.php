<?php

/**
 * Institute fees (Phase 6, migration 055). The only reader and writer of
 * fee_structures, student_fees, fee_installments, fee_payments and
 * fee_counters. Money is paise everywhere; only pages show rupees
 * (Plans::money()). Paid plans for users stay in lib/Plans.php.
 *
 * Rules kept here and nowhere else:
 * - a payment is never changed or deleted. A mistake is put right by a
 *   reversal: a new row with the negative amount, pointing at the one it
 *   undoes (once only), with a reason and its own receipt number;
 * - receipt numbers come from one counter taken under a lock, so they run
 *   in order with no gaps and never repeat;
 * - payments fill instalments in due-date order; a discount comes off the
 *   last instalments first;
 * - staff need the part money.fees and are kept to their branches;
 *   teachers never see fees; a student and their parents see their own.
 * - money paid online (migration 074, decisions F46, F47) is recorded only by
 *   payOnline(), which only Payments::markPaid() calls, after the gateway's
 *   signature and the amount are checked; a student or parent may pay the
 *   next instalment, everything overdue or the whole balance (payChoices()),
 *   never a sum of their own. Money that comes in is never refused: a sum
 *   past the balance (cash taken at the office meanwhile) is kept and listed
 *   for a refund (overpaid()).
 * - a late fee (migration 075, F48) is charged once per instalment by
 *   applyLateFees(), never changed or deleted; a waiver is its own row with a
 *   reason. Late fees are part of what is payable and are filled in date order
 *   with the instalments.
 * GST invoices wait (decision F15).
 */

declare(strict_types=1);

final class Fees
{
    public const METHODS = ['cash' => 'Cash', 'upi' => 'UPI', 'cheque' => 'Cheque', 'bank' => 'Bank transfer', 'card' => 'Card', 'other' => 'Other',
        'online' => 'Online (payment gateway)'];
    /** The choices a student or parent has when paying online (F46). */
    public const PAY_CHOICES = ['next' => 'Next instalment', 'overdue' => 'Everything overdue', 'all' => 'The whole balance'];
    public const MAX_INSTALLMENTS = 24;
    /** Days before a due date the reminder goes. */
    public const REMIND_BEFORE_DAYS = 3;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fee_counters'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('fees');
    }

    private static ?bool $onlineReady = null;

    /** Migration 074 has run. */
    public static function onlineReady(): bool
    {
        if (self::$onlineReady === null) {
            try {
                self::$onlineReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'student_fee_id'");
            } catch (PDOException $e) {
                self::$onlineReady = false;
            }
        }
        return self::$onlineReady;
    }

    /** Students and parents may pay online now: fees on, the switch on, a gateway set up. */
    public static function onlineOn(): bool
    {
        return self::on() && self::onlineReady() && Features::on('fees_online') && Payments::ready();
    }

    /** The ways the office records money by hand: every method but the gateway's. */
    public static function officeMethods(): array
    {
        return array_diff_key(self::METHODS, ['online' => 1]);
    }

    public static function money(int $paise): string
    {
        return ($paise < 0 ? '−' : '') . Plans::money(abs($paise));
    }

    /** Rupees as typed to paise, more than zero; null when not a sum. */
    public static function paise(string $rupees): ?int
    {
        $p = Plans::paise($rupees);
        return $p !== null && $p > 0 ? $p : null;
    }

    // ---- instalments from a form ---------------------------------------------------------

    /**
     * Instalment rows from the form's parallel lists (label[], due[], amount[])
     * that add up to $total. Empty rows are skipped.
     *
     * @return list<array{label:string,due_on:string,amount_paise:int}>
     */
    public static function parseInstallments(array $labels, array $dues, array $amounts, int $total): array
    {
        $out = [];
        foreach ($amounts as $i => $a) {
            $a = trim((string)$a);
            $label = trim((string)($labels[$i] ?? ''));
            $due = trim((string)($dues[$i] ?? ''));
            if ($a === '' && $label === '' && $due === '') {
                continue;
            }
            $p = self::paise($a);
            $d = DateTime::createFromFormat('!Y-m-d', $due);
            if ($p === null || !$d) {
                throw new InvalidArgumentException('Each instalment needs a due date and an amount in rupees.');
            }
            $out[] = ['label' => mb_substr($label !== '' ? $label : 'Instalment ' . (count($out) + 1), 0, 80), 'due_on' => $d->format('Y-m-d'), 'amount_paise' => $p];
        }
        if (!$out) {
            $out[] = ['label' => 'Full fee', 'due_on' => date('Y-m-d'), 'amount_paise' => $total];
        }
        if (count($out) > self::MAX_INSTALLMENTS) {
            throw new InvalidArgumentException('At most ' . self::MAX_INSTALLMENTS . ' instalments.');
        }
        $sum = array_sum(array_column($out, 'amount_paise'));
        if ($sum !== $total) {
            throw new InvalidArgumentException('The instalments add up to ' . self::money($sum) . ', not the total of ' . self::money($total) . '.');
        }
        usort($out, static fn($a, $b) => strcmp($a['due_on'], $b['due_on']));
        return $out;
    }

    // ---- structures (a batch's fees) -------------------------------------------------------

    /** The structures of batches the admin may see. */
    public static function structures(): array
    {
        return Db::all('SELECT fs.*, b.name AS batch_name,
                               (SELECT COUNT(*) FROM student_fees sf WHERE sf.structure_id = fs.id) AS applied
                          FROM fee_structures fs JOIN batches b ON b.id = fs.batch_id
                         WHERE 1=1' . Branch::andIn('b') . ' ORDER BY fs.is_active DESC, b.name, fs.title');
    }

    public static function structure(int $id): ?array
    {
        $s = $id > 0 ? Db::one('SELECT fs.*, b.name AS batch_name, b.branch_id FROM fee_structures fs JOIN batches b ON b.id = fs.batch_id WHERE fs.id = ?', [$id]) : null;
        if ($s) {
            $s['rows'] = json_decode((string)$s['installments'], true) ?: [];
        }
        return $s;
    }

    private static function batchAllowed(int $batchId): array
    {
        $b = Batch::find($batchId);
        if (!$b || !Branch::allows($b['branch_id'] !== null ? (int)$b['branch_id'] : null)) {
            throw new InvalidArgumentException('Choose one of your batches.');
        }
        return $b;
    }

    /** Make or change a batch's fee structure. Students' accounts already made keep their own figures. */
    public static function saveStructure(array $staff, array $in, ?int $id = null): int
    {
        $b = self::batchAllowed((int)($in['batch_id'] ?? 0));
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 120) {
            throw new InvalidArgumentException('Give the fee a title of up to 120 characters, for example "Annual fee 2026-27".');
        }
        $total = self::paise((string)($in['total'] ?? ''));
        if ($total === null) {
            throw new InvalidArgumentException('Give the total in rupees.');
        }
        $rows = self::parseInstallments((array)($in['label'] ?? []), (array)($in['due'] ?? []), (array)($in['amount'] ?? []), $total);
        $row = ['batch_id' => (int)$b['id'], 'title' => $title, 'total_paise' => $total, 'installments' => json_encode($rows), 'is_active' => empty($in['inactive']) ? 1 : 0];
        if (self::lateReady()) {
            $row += self::parseLateRule($in);
        }
        if ($id) {
            if (!self::structure($id)) {
                throw new InvalidArgumentException('That fee structure is not there.');
            }
            Db::update('fee_structures', $row, 'id = ?', [$id]);
        } else {
            $id = Db::insert('fee_structures', $row + ['created_by' => (int)$staff['id']]);
        }
        StaffAudit::log('fees.structure', $title . ' (' . $b['name'] . ')', ['total' => $total], $staff);
        return (int)$id;
    }

    /** Give every student now in the batch an account from the structure, once each. */
    public static function applyStructure(array $staff, int $id): int
    {
        $s = self::structure($id);
        if (!$s || !Branch::allows($s['branch_id'] !== null ? (int)$s['branch_id'] : null)) {
            throw new InvalidArgumentException('That fee structure is not one you can use.');
        }
        if (!(int)$s['is_active']) {
            throw new InvalidArgumentException('That fee structure is switched off.');
        }
        $students = Db::all('SELECT s.id FROM students s WHERE s.deleted_at IS NULL AND ' . Batch::memberSql('s') . '
                               AND NOT EXISTS (SELECT 1 FROM student_fees sf WHERE sf.student_id = s.id AND sf.structure_id = ?)', [(int)$s['batch_id'], $id]);
        foreach ($students as $st) {
            self::create((int)$st['id'], $s['title'], (int)$s['total_paise'], $s['rows'], (int)$staff['id'], $id, (int)$s['batch_id'],
                self::lateReady() ? array_intersect_key($s, array_flip(['late_grace_days', 'late_fee_paise', 'late_cap_paise'])) : []);
        }
        if ($students) {
            StaffAudit::log('fees.apply', $s['title'] . ' (' . $s['batch_name'] . ')', ['students' => count($students)], $staff);
        }
        return count($students);
    }

    /**
     * Give one student an account from a structure of their batch (an
     * admission), once: an account already made from it is returned.
     */
    public static function applyTo(array $staff, int $structureId, int $sid): int
    {
        $s = self::structure($structureId);
        if (!$s || !Branch::allows($s['branch_id'] !== null ? (int)$s['branch_id'] : null) || !(int)$s['is_active']) {
            throw new InvalidArgumentException('That fee structure is not one you can use.');
        }
        self::studentAllowed($sid);
        if (!in_array((int)$s['batch_id'], Batch::idsOf($sid), true)) {
            throw new InvalidArgumentException('That fee is for another batch.');
        }
        $have = (int)Db::value('SELECT id FROM student_fees WHERE student_id = ? AND structure_id = ?', [$sid, $structureId]);
        if ($have) {
            return $have;
        }
        $fid = self::create($sid, $s['title'], (int)$s['total_paise'], $s['rows'], (int)$staff['id'], $structureId, (int)$s['batch_id'],
            self::lateReady() ? array_intersect_key($s, array_flip(['late_grace_days', 'late_fee_paise', 'late_cap_paise'])) : []);
        StaffAudit::log('fees.apply', $s['title'] . ' (' . $s['batch_name'] . ')', ['students' => 1], $staff);
        return $fid;
    }

    private static function create(int $sid, string $title, int $total, array $rows, int $by, ?int $structure = null, ?int $batch = null, array $late = []): int
    {
        Db::begin();
        try {
            $fid = Db::insert('student_fees', ['student_id' => $sid, 'structure_id' => $structure, 'batch_id' => $batch, 'title' => $title, 'total_paise' => $total, 'created_by' => $by] + $late);
            foreach ($rows as $r) {
                Db::insert('fee_installments', ['student_fee_id' => $fid, 'label' => $r['label'], 'due_on' => $r['due_on'], 'amount_paise' => (int)$r['amount_paise']]);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        return $fid;
    }

    // ---- one student's accounts --------------------------------------------------------------

    private static function studentAllowed(int $sid): array
    {
        $s = Db::one('SELECT id, name, roll_no, branch_id FROM students WHERE id = ?', [$sid]);
        if (!$s || !Branch::allowsStudent($sid)) {
            throw new InvalidArgumentException('That student is not one you can see.');
        }
        return $s;
    }

    /** A fee written for one student by hand (a one-off, a fee not of a batch). */
    public static function addManual(array $staff, int $sid, array $in): int
    {
        self::studentAllowed($sid);
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 120) {
            throw new InvalidArgumentException('Give the fee a title of up to 120 characters.');
        }
        $total = self::paise((string)($in['total'] ?? ''));
        if ($total === null) {
            throw new InvalidArgumentException('Give the total in rupees.');
        }
        $rows = self::parseInstallments((array)($in['label'] ?? []), (array)($in['due'] ?? []), (array)($in['amount'] ?? []), $total);
        $fid = self::create($sid, $title, $total, $rows, (int)$staff['id']);
        StaffAudit::log('fees.create', $title . ' for student #' . $sid, ['total' => $total], $staff);
        return $fid;
    }

    public static function account(int $feeId): ?array
    {
        $f = $feeId > 0 ? Db::one('SELECT sf.*, s.name AS student_name, s.roll_no, b.name AS batch_name FROM student_fees sf
                                     JOIN students s ON s.id = sf.student_id LEFT JOIN batches b ON b.id = sf.batch_id WHERE sf.id = ?', [$feeId]) : null;
        return $f ? self::work($f) : null;
    }

    /** A student's accounts, worked out: instalments with what is paid of each, payments, totals. */
    public static function accountsOf(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        return array_map([self::class, 'work'], Db::all('SELECT sf.*, s.name AS student_name, s.roll_no, b.name AS batch_name FROM student_fees sf
                                                           JOIN students s ON s.id = sf.student_id LEFT JOIN batches b ON b.id = sf.batch_id
                                                          WHERE sf.student_id = ? ORDER BY sf.status, sf.created_at DESC', [$sid]));
    }

    /**
     * Fill in an account: payable after discount, paid, balance, each
     * instalment's state (paid, part, due, overdue) and what is overdue now.
     */
    private static function work(array $f): array
    {
        $inst = Db::all('SELECT * FROM fee_installments WHERE student_fee_id = ? ORDER BY due_on, id', [(int)$f['id']]);
        $pays = Db::all('SELECT p.*, au.display_name AS recorded_name FROM fee_payments p LEFT JOIN admin_users au ON au.id = p.recorded_by
                          WHERE p.student_fee_id = ? ORDER BY p.id', [(int)$f['id']]);
        $paid = (int)array_sum(array_column($pays, 'amount_paise'));
        // The discount comes off the last instalments first.
        $discount = min((int)$f['discount_paise'], (int)$f['total_paise']);
        for ($i = count($inst) - 1; $i >= 0 && $discount > 0; $i--) {
            $cut = min($discount, (int)$inst[$i]['amount_paise']);
            $inst[$i]['payable'] = (int)$inst[$i]['amount_paise'] - $cut;
            $discount -= $cut;
        }
        foreach ($inst as &$r) {
            $r['payable'] = $r['payable'] ?? (int)$r['amount_paise'];
        }
        unset($r);
        // Late fees (migration 075): each is due the day it is charged; a waived
        // one is nothing. Payments fill instalments and late fees together, in
        // date order, an instalment before a late fee of the same day.
        $late = [];
        if (self::lateReady()) {
            $labels = array_column($inst, 'label', 'id');
            $charges = Db::all('SELECT * FROM fee_charges WHERE student_fee_id = ? ORDER BY charged_on, id', [(int)$f['id']]);
            $waivers = [];
            foreach ($charges as $c) {
                if ($c['kind'] === 'waiver') {
                    $waivers[(int)$c['installment_id']] = $c;
                }
            }
            foreach ($charges as $c) {
                if ($c['kind'] === 'late') {
                    $w = $waivers[(int)$c['installment_id']] ?? null;
                    $late[] = $c + ['label' => 'Late fee: ' . ($labels[(int)$c['installment_id']] ?? 'instalment'), 'due_on' => $c['charged_on'],
                                    'payable' => $w ? 0 : (int)$c['amount_paise'], 'waived' => $w];
                }
            }
        }
        $order = [];
        foreach ($inst as $k => $r) {
            $order[] = ['i', $k, (string)$r['due_on'], 0];
        }
        foreach ($late as $k => $c) {
            $order[] = ['c', $k, (string)$c['charged_on'], 1];
        }
        usort($order, static fn($a, $b) => [$a[2], $a[3]] <=> [$b[2], $b[3]]);
        $left = $paid;
        $today = date('Y-m-d');
        $overdue = 0;
        $next = null;
        foreach ($order as [$t, $k]) {
            if ($t === 'i') {
                $r = &$inst[$k];
            } else {
                $r = &$late[$k];
            }
            $r['paid'] = min($left, $r['payable']);
            $left -= $r['paid'];
            $r['owed'] = $r['payable'] - $r['paid'];
            $r['state'] = $r['owed'] === 0 ? 'paid' : ($t === 'c' || $r['due_on'] < $today ? 'overdue' : ($r['paid'] > 0 ? 'part' : 'due'));
            if ($r['state'] === 'overdue') {
                $overdue += $r['owed'];
            }
            if ($r['owed'] > 0 && $next === null) {
                $next = $r;
            }
            unset($r);
        }
        $reversed = [];
        foreach ($pays as $p) {
            if ($p['reverses_id'] !== null) {
                $reversed[(int)$p['reverses_id']] = $p;
            }
        }
        foreach ($pays as &$p) {
            $p['reversed_by'] = $reversed[(int)$p['id']] ?? null;
        }
        unset($p);
        $lateTotal = (int)array_sum(array_column($late, 'payable'));
        $payable = (int)$f['total_paise'] - min((int)$f['discount_paise'], (int)$f['total_paise']) + $lateTotal;
        return $f + [
            'installments' => $inst, 'charges' => $late, 'late_total' => $lateTotal, 'payments' => $pays, 'payable' => $payable, 'paid' => $paid,
            'balance' => $payable - $paid, 'overdue' => $f['status'] === 'open' ? $overdue : 0, 'next' => $f['status'] === 'open' ? $next : null,
            'overpaid' => max(0, $paid - $payable),
        ];
    }

    /** A staff member's own access to one account. */
    private static function accountFor(array $staff, int $feeId): array
    {
        $f = self::account($feeId);
        if (!$f) {
            throw new InvalidArgumentException('That fee account is not there.');
        }
        self::studentAllowed((int)$f['student_id']);
        return $f;
    }

    /** Set an account's discount (a scholarship, a concession), with a word for the record. */
    public static function setDiscount(array $staff, int $feeId, string $rupees, string $note): void
    {
        $f = self::accountFor($staff, $feeId);
        $rupees = trim($rupees);
        $d = $rupees === '' || $rupees === '0' ? 0 : self::paise($rupees);
        if ($d === null || $d > (int)$f['total_paise']) {
            throw new InvalidArgumentException('The discount must be a sum in rupees, no more than the total.');
        }
        if ((int)$f['total_paise'] - $d < $f['paid']) {
            throw new InvalidArgumentException('That discount would leave less to pay than has been paid. Reverse a payment first.');
        }
        $note = mb_substr(trim($note), 0, 200);
        if ($d > 0 && $note === '') {
            throw new InvalidArgumentException('Say why the discount is given (scholarship, sibling, staff child...).');
        }
        Db::update('student_fees', ['discount_paise' => $d, 'discount_note' => $d > 0 ? $note : null], 'id = ?', [$feeId]);
        StaffAudit::log('fees.discount', $f['title'] . ' — ' . $f['student_name'], ['from' => (int)$f['discount_paise'], 'to' => $d, 'note' => $note], $staff);
    }

    /** Close an account (nothing more is asked for) or open it again. */
    public static function setOpen(array $staff, int $feeId, bool $open): void
    {
        $f = self::accountFor($staff, $feeId);
        Db::update('student_fees', ['status' => $open ? 'open' : 'closed'], 'id = ?', [$feeId]);
        StaffAudit::log('fees.' . ($open ? 'reopen' : 'close'), $f['title'] . ' — ' . $f['student_name'], [], $staff);
    }

    /** Delete an account made by mistake: only while nothing was ever paid on it. */
    public static function delete(array $staff, int $feeId): void
    {
        $f = self::accountFor($staff, $feeId);
        if ($f['payments']) {
            throw new InvalidArgumentException('Money has been recorded on this account, so it is kept. Close it instead.');
        }
        // An online payment started on it may still come in.
        if (self::onlineReady() && Db::value('SELECT 1 FROM payments WHERE student_fee_id = ? LIMIT 1', [$feeId])) {
            throw new InvalidArgumentException('An online payment was started on this account, so it is kept. Close it instead.');
        }
        Db::run('DELETE FROM student_fees WHERE id = ?', [$feeId]);
        StaffAudit::log('fees.delete', $f['title'] . ' — ' . $f['student_name'], ['total' => (int)$f['total_paise']], $staff);
    }

    // ---- money in ---------------------------------------------------------------------------------

    /** The next receipt number, under the counter's own lock. Inside the caller's transaction. */
    private static function nextReceipt(): string
    {
        Db::run("INSERT INTO fee_counters (name, value) VALUES ('receipt', LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE value = LAST_INSERT_ID(value + 1)");
        $n = (int)Db::value('SELECT LAST_INSERT_ID()');
        $prefix = preg_replace('/[^A-Za-z0-9\/-]/', '', (string)(get_setting('fee_receipt_prefix') ?: 'R-'));
        return $prefix . str_pad((string)$n, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Record money received on an account. Never more than the balance (a
     * mistyped extra zero is the usual slip).
     *
     * @return int the payment's id
     */
    public static function pay(array $staff, int $feeId, array $in): int
    {
        $f = self::accountFor($staff, $feeId);
        if ($f['status'] !== 'open') {
            throw new InvalidArgumentException('This account is closed. Open it again to record money on it.');
        }
        $amount = self::paise((string)($in['amount'] ?? ''));
        if ($amount === null) {
            throw new InvalidArgumentException('Give the amount received in rupees.');
        }
        if ($amount > $f['balance']) {
            throw new InvalidArgumentException('That is more than the ' . self::money($f['balance']) . ' still to pay.');
        }
        // Online money is recorded only by payOnline(), after the gateway's own check.
        $method = isset(self::officeMethods()[$in['method'] ?? '']) ? (string)$in['method'] : '';
        if ($method === '') {
            throw new InvalidArgumentException('Choose how it was paid.');
        }
        $on = DateTime::createFromFormat('!Y-m-d', (string)($in['paid_on'] ?? ''));
        if (!$on || $on->format('Y-m-d') > date('Y-m-d') || $on->format('Y-m-d') < date('Y-m-d', strtotime('-1 year'))) {
            throw new InvalidArgumentException('Choose the day it was paid: today or earlier, within a year.');
        }
        $ref = mb_substr(trim((string)($in['reference'] ?? '')), 0, 80);
        if (in_array($method, ['upi', 'cheque', 'bank', 'card'], true) && $ref === '') {
            throw new InvalidArgumentException('Give the reference: the UPI or bank transaction number, or the cheque number.');
        }
        Db::begin();
        try {
            // Two clerks at once must not both take the last balance: lock the account first.
            Db::value('SELECT id FROM student_fees WHERE id = ? FOR UPDATE', [$feeId]);
            $paid = (int)Db::value('SELECT COALESCE(SUM(amount_paise), 0) FROM fee_payments WHERE student_fee_id = ?', [$feeId]);
            if ($amount > $f['payable'] - $paid) {
                throw new InvalidArgumentException('That is more than is still to pay.');
            }
            $id = Db::insert('fee_payments', [
                'student_fee_id' => $feeId, 'student_id' => (int)$f['student_id'], 'receipt_no' => self::nextReceipt(),
                'amount_paise' => $amount, 'method' => $method, 'reference' => $ref !== '' ? $ref : null,
                'paid_on' => $on->format('Y-m-d'), 'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 255) ?: null, 'recorded_by' => (int)$staff['id'],
            ]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        StaffAudit::log('fees.pay', $f['title'] . ' — ' . $f['student_name'], ['paise' => $amount, 'method' => $method], $staff);
        return $id;
    }

    /** Undo a payment recorded by mistake: a reversal with a reason, once. */
    public static function reverse(array $staff, int $paymentId, string $reason): int
    {
        $p = Db::one('SELECT * FROM fee_payments WHERE id = ?', [$paymentId]);
        if (!$p || $p['reverses_id'] !== null || (int)$p['amount_paise'] <= 0) {
            throw new InvalidArgumentException('That payment cannot be reversed.');
        }
        $f = self::accountFor($staff, (int)$p['student_fee_id']);
        $reason = mb_substr(trim($reason), 0, 255);
        if ($reason === '') {
            throw new InvalidArgumentException('Say why the payment is reversed.');
        }
        Db::begin();
        try {
            if (Db::value('SELECT 1 FROM fee_payments WHERE reverses_id = ? FOR UPDATE', [$paymentId])) {
                throw new InvalidArgumentException('That payment is already reversed.');
            }
            $id = Db::insert('fee_payments', [
                'student_fee_id' => (int)$p['student_fee_id'], 'student_id' => (int)$p['student_id'], 'receipt_no' => self::nextReceipt(),
                'amount_paise' => -(int)$p['amount_paise'], 'method' => $p['method'], 'reference' => $p['receipt_no'],
                'paid_on' => date('Y-m-d'), 'note' => $reason, 'reverses_id' => $paymentId, 'recorded_by' => (int)$staff['id'],
            ]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        StaffAudit::log('fees.reverse', $f['title'] . ' — ' . $f['student_name'] . ' (' . $p['receipt_no'] . ')', ['paise' => (int)$p['amount_paise'], 'reason' => $reason], $staff);
        return $id;
    }

    // ---- late fees (migration 075, decision F48) -------------------------------------------------

    private static ?bool $lateReady = null;

    public static function lateReady(): bool
    {
        if (self::$lateReady === null) {
            try {
                self::$lateReady = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fee_charges'");
            } catch (PDOException $e) {
                self::$lateReady = false;
            }
        }
        return self::$lateReady;
    }

    /**
     * A late-fee rule as typed (late_fee and late_cap in rupees, late_days):
     * the three columns, all NULL when no late fee is asked for.
     */
    public static function parseLateRule(array $in): array
    {
        $none = ['late_grace_days' => null, 'late_fee_paise' => null, 'late_cap_paise' => null];
        if (trim((string)($in['late_fee'] ?? '')) === '') {
            return $none;
        }
        $fee = self::paise((string)$in['late_fee']);
        if ($fee === null) {
            throw new InvalidArgumentException('Give the late fee in rupees, or leave it empty for none.');
        }
        $days = trim((string)($in['late_days'] ?? '0'));
        if (!preg_match('/^\d{1,3}$/', $days) || (int)$days > 365) {
            throw new InvalidArgumentException('Give the days after the due date as a whole number, 0 to 365.');
        }
        $cap = null;
        if (trim((string)($in['late_cap'] ?? '')) !== '') {
            $cap = self::paise((string)$in['late_cap']);
            if ($cap === null || $cap < $fee) {
                throw new InvalidArgumentException('The most per account must be at least one late fee.');
            }
        }
        return ['late_grace_days' => (int)$days, 'late_fee_paise' => $fee, 'late_cap_paise' => $cap];
    }

    /** The rule in words, or '' for none. */
    public static function lateRuleText(array $f): string
    {
        if ((int)($f['late_fee_paise'] ?? 0) <= 0) {
            return '';
        }
        $days = (int)$f['late_grace_days'];
        return self::money((int)$f['late_fee_paise']) . ' on each instalment still unpaid '
            . ($days === 0 ? 'after its due date' : $days . ' day' . ($days === 1 ? '' : 's') . ' after its due date')
            . ((int)($f['late_cap_paise'] ?? 0) > 0 ? ', at most ' . self::money((int)$f['late_cap_paise']) . ' in all' : '');
    }

    /** Change one account's late-fee rule. Late fees already charged stay. */
    public static function setLateRule(array $staff, int $feeId, array $in): void
    {
        $f = self::accountFor($staff, $feeId);
        $rule = self::parseLateRule($in);
        Db::update('student_fees', $rule, 'id = ?', [$feeId]);
        StaffAudit::log('fees.late_rule', $f['title'] . ' — ' . $f['student_name'], ['rule' => self::lateRuleText($rule) ?: 'none'], $staff);
    }

    /**
     * Charge the late fees that are due (cron/mail.php, once a day is enough;
     * running it again charges nothing twice): on each open account with a
     * rule, each instalment still owed more than its days after the due date
     * gets one late fee, up to the account's most. Returns how many.
     */
    public static function applyLateFees(?string $today = null): int
    {
        if (!self::on() || !self::lateReady()) {
            return 0;
        }
        $today ??= date('Y-m-d');
        $n = 0;
        foreach (Db::all("SELECT id FROM student_fees WHERE status = 'open' AND late_fee_paise > 0") as $row) {
            $a = self::account((int)$row['id']);
            $grace = max(0, (int)$a['late_grace_days']);
            $fee = (int)$a['late_fee_paise'];
            $cap = (int)($a['late_cap_paise'] ?? 0) > 0 ? (int)$a['late_cap_paise'] : null;
            $has = array_flip(array_map('intval', array_column($a['charges'], 'installment_id')));
            $sofar = (int)array_sum(array_column($a['charges'], 'payable'));
            foreach ($a['installments'] as $i) {
                $lastDay = date('Y-m-d', (int)strtotime($i['due_on'] . ' +' . $grace . ' days'));
                if ($i['owed'] <= 0 || isset($has[(int)$i['id']]) || $lastDay >= $today) {
                    continue;
                }
                $amount = $cap === null ? $fee : min($fee, $cap - $sofar);
                if ($amount <= 0) {
                    break;
                }
                try {
                    Db::insert('fee_charges', ['student_fee_id' => (int)$a['id'], 'installment_id' => (int)$i['id'], 'kind' => 'late', 'amount_paise' => $amount,
                        'reason' => 'Not paid by ' . date('j M Y', (int)strtotime($lastDay)), 'charged_on' => $today]);
                    $sofar += $amount;
                    $n++;
                } catch (PDOException $e) {
                    if ($e->getCode() !== '23000') {
                        throw $e;
                    }
                }
            }
        }
        return $n;
    }

    /** Waive a late fee, with a reason: the same amount back, once. Never deleted. */
    public static function waive(array $staff, int $chargeId, string $reason): void
    {
        $c = self::lateReady() ? Db::one('SELECT * FROM fee_charges WHERE id = ?', [$chargeId]) : null;
        if (!$c || $c['kind'] !== 'late') {
            throw new InvalidArgumentException('That late fee is not there.');
        }
        $f = self::accountFor($staff, (int)$c['student_fee_id']);
        $reason = mb_substr(trim($reason), 0, 255);
        if ($reason === '') {
            throw new InvalidArgumentException('Say why the late fee is waived.');
        }
        try {
            Db::insert('fee_charges', ['student_fee_id' => (int)$c['student_fee_id'], 'installment_id' => (int)$c['installment_id'], 'kind' => 'waiver',
                'amount_paise' => -(int)$c['amount_paise'], 'reason' => $reason, 'charged_on' => date('Y-m-d'), 'created_by' => (int)$staff['id']]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new InvalidArgumentException('That late fee is already waived.');
            }
            throw $e;
        }
        StaffAudit::log('fees.waive', $f['title'] . ' — ' . $f['student_name'], ['paise' => (int)$c['amount_paise'], 'reason' => $reason], $staff);
    }

    // ---- money paid online (migration 074) ---------------------------------------------------------

    /**
     * What a student or parent may pay online on a worked-out account (F46):
     * [choice => paise], the next instalment, everything overdue and the whole
     * balance, each at least ₹1, a sum offered once (under its first name).
     */
    public static function payChoices(array $f): array
    {
        if ($f['status'] !== 'open' || $f['balance'] < 100) {
            return [];
        }
        $out = [];
        foreach (['next' => (int)($f['next']['owed'] ?? 0), 'overdue' => (int)$f['overdue'], 'all' => (int)$f['balance']] as $k => $paise) {
            if ($paise >= 100 && $paise <= $f['balance'] && !in_array($paise, $out, true)) {
                $out[$k] = $paise;
            }
        }
        return $out;
    }

    /**
     * Record money the gateway has confirmed. Called only by
     * Payments::markPaid(), after the signature and the amount are checked
     * and the payment row is claimed; never from a page. Never refused: the
     * money has been taken. Once per payment row (a unique key).
     *
     * @return int the fee payment's id
     */
    public static function payOnline(array $payment): int
    {
        Db::begin();
        try {
            $f = Db::one('SELECT * FROM student_fees WHERE id = ? FOR UPDATE', [(int)$payment['student_fee_id']]);
            if (!$f) {
                throw new RuntimeException('The fee account of payment ' . $payment['order_ref'] . ' is not there.');
            }
            $have = Db::value('SELECT id FROM fee_payments WHERE payment_id = ?', [(int)$payment['id']]);
            if ($have) {
                Db::commit();
                return (int)$have;
            }
            $by = ($payment['payer_kind'] ?? '') === 'parent' ? 'a parent' : 'the student';
            $id = Db::insert('fee_payments', [
                'student_fee_id' => (int)$f['id'], 'student_id' => (int)$f['student_id'], 'receipt_no' => self::nextReceipt(),
                'amount_paise' => (int)$payment['amount_paise'], 'method' => 'online',
                'reference' => mb_substr(Payments::GATEWAYS[$payment['gateway']] . ' ' . (string)$payment['gateway_payment_id'], 0, 80),
                'paid_on' => date('Y-m-d'), 'note' => mb_substr('Paid online by ' . $by . ', order ' . $payment['order_ref'], 0, 255),
                'recorded_by' => null, 'payment_id' => (int)$payment['id'],
            ]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        return $id;
    }

    /**
     * The office has refunded an online payment in the gateway's own
     * dashboard: reverse its fee payment (if not already) and mark the
     * payment refunded. The reason is required.
     */
    public static function refundOnline(array $staff, int $paymentRowId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('Say why, with the refund\'s reference from the payment company.');
        }
        $fp = Db::one('SELECT * FROM fee_payments WHERE payment_id = ?', [$paymentRowId]);
        if (!$fp) {
            throw new InvalidArgumentException('That online payment has no fee payment to refund.');
        }
        if (!Db::value('SELECT 1 FROM fee_payments WHERE reverses_id = ?', [(int)$fp['id']])) {
            self::reverse($staff, (int)$fp['id'], 'Refunded online: ' . $reason);
        }
        Payments::markRefunded($paymentRowId, $reason, (string)($staff['name'] ?? 'staff'));
    }

    /** Accounts that have received more than they owe (an online payment met cash at the office), for a refund. */
    public static function overpaid(): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT sf.id, sf.title, sf.student_id, s.name AS student_name, s.roll_no,
                               SUM(p.amount_paise) - (sf.total_paise - LEAST(sf.discount_paise, sf.total_paise)'
                               . (self::lateReady() ? ' + COALESCE((SELECT SUM(fc.amount_paise) FROM fee_charges fc WHERE fc.student_fee_id = sf.id), 0)' : '') . ') AS extra_paise
                          FROM student_fees sf JOIN students s ON s.id = sf.student_id JOIN fee_payments p ON p.student_fee_id = sf.id
                         WHERE 1=1' . Branch::andStudentIn('sf.student_id') . '
                         GROUP BY sf.id HAVING extra_paise > 0 ORDER BY sf.id DESC LIMIT 200');
    }

    /**
     * Online fee payments, newest first, for the admin (kept to their
     * branches); $status one of created, paid, failed, refunded, or '' for all.
     */
    public static function onlinePayments(string $status = ''): array
    {
        if (!self::onlineReady()) {
            return [];
        }
        $args = [];
        $sql = "SELECT pay.id, pay.order_ref, pay.amount_paise, pay.gateway, pay.mode, pay.gateway_payment_id, pay.status, pay.error, pay.note,
                       pay.created_at, pay.paid_at, pay.payer_kind, sf.id AS fee_id, sf.title, sf.student_id, s.name AS student_name, s.roll_no,
                       fp.id AS fee_payment_id, fp.receipt_no, (SELECT 1 FROM fee_payments r WHERE r.reverses_id = fp.id) AS reversed,
                       CASE WHEN pay.payer_kind = 'parent' THEN (SELECT par.name FROM parents par WHERE par.id = pay.payer_id) ELSE s.name END AS payer_name
                  FROM payments pay JOIN student_fees sf ON sf.id = pay.student_fee_id JOIN students s ON s.id = sf.student_id
                  LEFT JOIN fee_payments fp ON fp.payment_id = pay.id
                 WHERE 1=1" . Branch::andStudentIn('sf.student_id');
        if (in_array($status, ['created', 'paid', 'failed', 'refunded'], true)) {
            $sql .= ' AND pay.status = ?';
            $args[] = $status;
        }
        return Db::all($sql . ' ORDER BY pay.id DESC LIMIT 300', $args);
    }

    /**
     * A paid online payment that did not reach its fee account (an error on
     * the way): the office puts it there. Only a row the gateway confirmed
     * (status paid is set by Payments::markPaid() alone).
     */
    public static function recordMissing(array $staff, int $paymentRowId): int
    {
        $p = self::onlineReady() ? Db::one('SELECT * FROM payments WHERE id = ?', [$paymentRowId]) : null;
        if (!$p || empty($p['student_fee_id']) || $p['status'] !== 'paid') {
            throw new InvalidArgumentException('That is not a paid online fee payment.');
        }
        $f = self::accountFor($staff, (int)$p['student_fee_id']);
        if (Db::value('SELECT 1 FROM fee_payments WHERE payment_id = ?', [$paymentRowId])) {
            throw new InvalidArgumentException('It is already on the account.');
        }
        $id = self::payOnline($p);
        Db::update('payments', ['error' => null], 'id = ?', [$paymentRowId]);
        StaffAudit::log('fees.online_record', $f['title'] . ' — ' . $f['student_name'] . ' (' . $p['order_ref'] . ')', ['paise' => (int)$p['amount_paise']], $staff);
        return $id;
    }

    /** The fee payment an online payment gave, if any: id and receipt number. */
    public static function forPayment(int $paymentRowId): ?array
    {
        return self::onlineReady() ? Db::one('SELECT id, receipt_no, student_fee_id FROM fee_payments WHERE payment_id = ?', [$paymentRowId]) : null;
    }

    /** One payment with its account, student and the balance left after it, for a receipt. */
    public static function receipt(int $paymentId): ?array
    {
        $p = $paymentId > 0 ? Db::one('SELECT p.*, au.display_name AS recorded_name FROM fee_payments p LEFT JOIN admin_users au ON au.id = p.recorded_by WHERE p.id = ?', [$paymentId]) : null;
        if (!$p) {
            return null;
        }
        $f = self::account((int)$p['student_fee_id']);
        $upTo = (int)Db::value('SELECT COALESCE(SUM(amount_paise), 0) FROM fee_payments WHERE student_fee_id = ? AND id <= ?', [(int)$p['student_fee_id'], $paymentId]);
        $p['account'] = $f;
        $p['balance_after'] = $f['payable'] - $upTo;
        $p['reversal_of'] = $p['reverses_id'] ? Db::value('SELECT receipt_no FROM fee_payments WHERE id = ?', [(int)$p['reverses_id']]) : null;
        return $p;
    }

    /** "Two thousand five hundred rupees and fifty paise", in the Indian system (lakh, crore). */
    public static function words(int $paise): string
    {
        $rupees = intdiv(abs($paise), 100);
        $p = abs($paise) % 100;
        $out = ($rupees === 0 ? 'Zero' : ucfirst(self::indian($rupees))) . ' rupee' . ($rupees === 1 ? '' : 's');
        if ($p > 0) {
            $out .= ' and ' . self::indian($p) . ' paise';
        }
        return $out . ' only';
    }

    private static function indian(int $n): string
    {
        $ones = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
        $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
        $two = static fn(int $x): string => $x < 20 ? $ones[$x] : $tens[intdiv($x, 10)] . ($x % 10 ? '-' . $ones[$x % 10] : '');
        $parts = [];
        foreach ([[10000000, 'crore'], [100000, 'lakh'], [1000, 'thousand'], [100, 'hundred']] as [$unit, $name]) {
            if ($n >= $unit) {
                $q = intdiv($n, $unit);
                $parts[] = ($q >= 100 ? self::indian($q) : $two($q)) . ' ' . $name;
                $n %= $unit;
            }
        }
        if ($n > 0) {
            $parts[] = ($parts ? 'and ' : '') . $two($n);
        }
        return implode(' ', $parts);
    }

    // ---- lists ------------------------------------------------------------------------------------

    /**
     * Every open or closed account for the admin's list, kept to their
     * branches, worked out, with a filter: overdue, due (anything left), paid.
     */
    public static function overview(int $batchId = 0, string $state = '', string $q = ''): array
    {
        $sql = 'SELECT sf.id FROM student_fees sf JOIN students s ON s.id = sf.student_id WHERE 1=1' . Branch::andStudentIn('sf.student_id');
        $args = [];
        if ($batchId > 0) {
            $sql .= ' AND (sf.batch_id = ? OR ' . Batch::memberSql('s') . ')';
            array_push($args, $batchId, $batchId);
        }
        $q = trim($q);
        if ($q !== '') {
            $sql .= ' AND (s.name LIKE ? OR s.roll_no LIKE ? OR sf.title LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($args, $like, $like, $like);
        }
        $out = [];
        foreach (Db::all($sql . ' ORDER BY s.name, sf.id LIMIT 2000', $args) as $r) {
            $a = self::account((int)$r['id']);
            $keep = match ($state) {
                'overdue' => $a['overdue'] > 0,
                'due' => $a['status'] === 'open' && $a['balance'] > 0,
                'paid' => $a['balance'] <= 0,
                default => true,
            };
            if ($keep) {
                $out[] = $a;
            }
        }
        return $out;
    }

    /**
     * Fees long overdue (the at-risk list, lib/AtRisk.php): student id =>
     * what is still owed on open accounts from instalments and late fees
     * due $days or more days ago, and the oldest such day.
     *
     * @param list<int> $ids
     * @return array<int, array{owed:int,since:string}>
     */
    public static function longOverdue(array $ids, int $days): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || !self::ready()) {
            return [];
        }
        $cut = date('Y-m-d', strtotime('-' . max(0, $days) . ' days'));
        $out = [];
        // Only accounts with an instalment that old can owe anything that old.
        foreach (Db::all("SELECT DISTINCT sf.id FROM student_fees sf JOIN fee_installments fi ON fi.student_fee_id = sf.id
                           WHERE sf.status = 'open' AND fi.due_on <= ? AND sf.student_id IN (" . implode(',', $ids) . ')', [$cut]) as $r) {
            $a = self::account((int)$r['id']);
            if (!$a) {
                continue;
            }
            foreach (array_merge($a['installments'], $a['charges']) as $i) {
                if (($i['state'] ?? '') === 'overdue' && (int)$i['owed'] > 0 && (string)$i['due_on'] <= $cut) {
                    $sid = (int)$a['student_id'];
                    $out[$sid] ??= ['owed' => 0, 'since' => (string)$i['due_on']];
                    $out[$sid]['owed'] += (int)$i['owed'];
                    $out[$sid]['since'] = min($out[$sid]['since'], (string)$i['due_on']);
                }
            }
        }
        return $out;
    }

    /** Money received between two days, net of reversals, for the admin's day book. */
    public static function received(string $from, string $to): array
    {
        return Db::all('SELECT p.*, s.name AS student_name, s.roll_no, sf.title FROM fee_payments p
                          JOIN student_fees sf ON sf.id = p.student_fee_id JOIN students s ON s.id = p.student_id
                         WHERE p.paid_on BETWEEN ? AND ?' . Branch::andStudentIn('p.student_id') . ' ORDER BY p.paid_on, p.id', [$from, $to]);
    }

    /**
     * Fees received between two days, net of reversals, in the admin's
     * branches (or one of them): the income book's "Fees received" (lib/Ledger.php).
     */
    public static function receivedTotals(string $from, string $to, int $branchId = 0): int
    {
        $sql = 'SELECT COALESCE(SUM(p.amount_paise), 0) FROM fee_payments p WHERE p.paid_on BETWEEN ? AND ?' . Branch::andStudentIn('p.student_id');
        $args = [$from, $to];
        if ($branchId > 0) {
            $sql .= ' AND p.student_id IN (SELECT s_b.id FROM students s_b WHERE s_b.branch_id = ?)';
            $args[] = $branchId;
        }
        return (int)Db::value($sql, $args);
    }

    /** Whether a student has any fee account, for their menu. */
    public static function hasAny(int $sid): bool
    {
        return self::ready() && (bool)Db::value('SELECT 1 FROM student_fees WHERE student_id = ? LIMIT 1', [$sid]);
    }

    /** The student's own fees, for their download. Fee records are kept when an account is erased: they are the institute's accounts. */
    public static function export(int $sid): array
    {
        return array_map(static fn($a) => [
            'title' => $a['title'], 'total' => $a['total_paise'] / 100, 'discount' => $a['discount_paise'] / 100, 'paid' => $a['paid'] / 100,
            'payments' => array_map(static fn($p) => ['receipt' => $p['receipt_no'], 'amount' => $p['amount_paise'] / 100, 'paid_on' => $p['paid_on'], 'method' => $p['method']], $a['payments']),
            'late_fees' => array_map(static fn($c) => ['for' => $c['label'], 'amount' => $c['amount_paise'] / 100, 'charged_on' => $c['charged_on'], 'waived' => (bool)$c['waived']], $a['charges']),
        ], self::accountsOf($sid));
    }

    // ---- reminders ------------------------------------------------------------------------------------

    /**
     * Queue reminders (cron/mail.php): REMIND_BEFORE_DAYS before an
     * instalment's due date and the day after it, while money is owed on it,
     * to the student's email and each parent's. Once per instalment and stage.
     */
    public static function queueReminders(): int
    {
        if (!self::on()) {
            return 0;
        }
        $soon = date('Y-m-d', strtotime('+' . self::REMIND_BEFORE_DAYS . ' days'));
        $late = date('Y-m-d', strtotime('-1 day'));
        $n = 0;
        foreach (Db::all("SELECT DISTINCT fi.student_fee_id FROM fee_installments fi JOIN student_fees sf ON sf.id = fi.student_fee_id AND sf.status = 'open'
                           WHERE fi.due_on IN (?, ?)", [$soon, $late]) as $row) {
            $a = self::account((int)$row['student_fee_id']);
            foreach ($a['installments'] as $i) {
                if ($i['owed'] <= 0 || !in_array($i['due_on'], [$soon, $late], true)) {
                    continue;
                }
                $stage = $i['due_on'] === $soon ? 'soon' : 'late';
                // Warn of a late fee still to come (migration 075).
                $note = '';
                if ((int)($a['late_fee_paise'] ?? 0) > 0) {
                    $lastDay = date('Y-m-d', (int)strtotime($i['due_on'] . ' +' . max(0, (int)$a['late_grace_days']) . ' days'));
                    $room = (int)($a['late_cap_paise'] ?? 0) > 0 ? (int)$a['late_cap_paise'] - (int)$a['late_total'] : PHP_INT_MAX;
                    $lateAmount = min((int)$a['late_fee_paise'], $room);
                    if ($lastDay >= date('Y-m-d') && $lateAmount > 0) {
                        $note = 'If it is not paid by ' . date('j M Y', (int)strtotime($lastDay)) . ', a late fee of ' . self::money($lateAmount) . ' is added.';
                    }
                }
                $to = [];
                $email = (string)Db::value('SELECT email FROM students WHERE id = ? AND deleted_at IS NULL', [(int)$a['student_id']]);
                if ($email !== '') {
                    $to[] = [$email, (string)$a['student_name']];
                }
                foreach (Guardian::emailsOf((int)$a['student_id']) as $p) {
                    $to[] = [(string)$p['email'], (string)$p['name']];
                }
                foreach ($to as [$addr, $name]) {
                    if (Notify::feeReminder($addr, $name, (string)$a['student_name'], (string)$a['title'], (string)$i['label'], self::money($i['owed']), (string)$i['due_on'], $stage, 'fee:' . (int)$i['id'] . ':' . $stage, $note)) {
                        $n++;
                    }
                }
            }
        }
        return $n;
    }
}
