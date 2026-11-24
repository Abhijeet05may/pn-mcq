<?php

/**
 * Offer codes at checkout and redeem codes for a free plan (migration 027).
 *
 * A coupon takes a percentage or an amount off, for chosen plans or all,
 * between dates, a number of times in all and per student; it is checked
 * when typed and again when the payment is made, and a use counts only
 * when the payment is paid. One that brings the price to nothing starts
 * the plan with no payment.
 *
 * Since migration 083 a coupon is for plans (the admin's, admin/coupons.php)
 * or for teacher users' products (the super admin's, super/tutor_products.php,
 * decision F82): for_kind keeps them apart, so a plan code never prices a
 * product and the other way round. A teacher's use is counted by tutor_id.
 *
 * A redeem code gives one plan once. Only its hash is kept; the codes are
 * shown once, to the admin who made them. Ten wrong tries a day lock a
 * student out of typing codes (login_attempts, "redeem:<id>").
 */

declare(strict_types=1);

final class Coupons
{
    public const MAX_REDEEM_FAILS = 10;

    // ---- coupons ------------------------------------------------------------------------

    private static ?bool $kindReady = null;

    /** Migration 083: codes for teacher products. */
    public static function kindReady(): bool
    {
        if (self::$kindReady === null) {
            try {
                self::$kindReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'coupons' AND COLUMN_NAME = 'for_kind'");
            } catch (PDOException $e) {
                self::$kindReady = false;
            }
        }
        return self::$kindReady;
    }

    /** SQL limiting coupons (alias) to one kind; nothing before migration 083, when every code is a plan's. */
    public static function kindSql(string $kind, string $alias = 'coupons'): string
    {
        return self::kindReady() ? ' AND ' . preg_replace('/[^a-z0-9_]/i', '', $alias) . '.for_kind = ' . ($kind === 'products' ? "'products'" : "'plans'") : '';
    }

    public static function normalise(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    /**
     * The price of a plan with a coupon, or why the coupon does not apply.
     *
     * @return array{coupon:array,price:int,saved:int}
     * @throws RuntimeException with a message for the student
     */
    public static function apply(string $code, array $plan, int $studentId): array
    {
        if (!Features::on('coupons')) {
            throw new RuntimeException('Offer codes are not available.');
        }
        $code = self::normalise($code);
        $c = $code !== '' ? Db::one('SELECT * FROM coupons WHERE code = ?' . self::kindSql('plans'), [$code]) : null;
        if (!$c || !(int)$c['is_active']) {
            throw new RuntimeException('That code is not one of ours. Check it and type it again.');
        }
        if ($c['starts_at'] !== null && strtotime((string)$c['starts_at']) > time()) {
            throw new RuntimeException('That code starts on ' . date('j M Y', strtotime((string)$c['starts_at'])) . '.');
        }
        if ($c['ends_at'] !== null && strtotime((string)$c['ends_at']) < time()) {
            throw new RuntimeException('That code has ended.');
        }
        $plans = $c['plan_ids'] ? array_map('intval', explode(',', (string)$c['plan_ids'])) : [];
        if ($plans && !in_array((int)$plan['id'], $plans, true)) {
            throw new RuntimeException('That code is not for this plan.');
        }
        if ($c['max_uses'] !== null && (int)Db::value('SELECT COUNT(*) FROM coupon_uses WHERE coupon_id = ?', [(int)$c['id']]) >= (int)$c['max_uses']) {
            throw new RuntimeException('That code has been used up.');
        }
        if ((int)Db::value('SELECT COUNT(*) FROM coupon_uses WHERE coupon_id = ? AND student_id = ?', [(int)$c['id'], $studentId]) >= max(1, (int)$c['per_student'])) {
            throw new RuntimeException('You have already used that code.');
        }
        $base = Plans::price($plan);
        $off = $c['kind'] === 'percent' ? intdiv($base * min(100, max(0, (int)$c['value'])), 100) : min($base, max(0, (int)$c['value']));
        return ['coupon' => $c, 'price' => $base - $off, 'saved' => $off];
    }

    /**
     * The price of a teacher user's product with an offer code (migration
     * 083, F82), or why the code does not apply. Checked when typed and again
     * when the payment is made; a use counts only once the money is paid.
     *
     * @return array{coupon:array,price:int,saved:int}
     * @throws RuntimeException with a message for the teacher
     */
    public static function applyProduct(string $code, array $product, int $tutorId): array
    {
        if (!Features::on('coupons') || !self::kindReady()) {
            throw new RuntimeException('Offer codes are not available.');
        }
        $code = self::normalise($code);
        $c = $code !== '' ? Db::one('SELECT * FROM coupons WHERE code = ?' . self::kindSql('products'), [$code]) : null;
        if (!$c || !(int)$c['is_active']) {
            throw new RuntimeException('That code is not one of ours. Check it and type it again.');
        }
        if ($c['starts_at'] !== null && strtotime((string)$c['starts_at']) > time()) {
            throw new RuntimeException('That code starts on ' . date('j M Y', strtotime((string)$c['starts_at'])) . '.');
        }
        if ($c['ends_at'] !== null && strtotime((string)$c['ends_at']) < time()) {
            throw new RuntimeException('That code has ended.');
        }
        $products = $c['product_ids'] ? array_map('intval', explode(',', (string)$c['product_ids'])) : [];
        if ($products && !in_array((int)$product['id'], $products, true)) {
            throw new RuntimeException('That code is not for this product.');
        }
        if ($c['max_uses'] !== null && (int)Db::value('SELECT COUNT(*) FROM coupon_uses WHERE coupon_id = ?', [(int)$c['id']]) >= (int)$c['max_uses']) {
            throw new RuntimeException('That code has been used up.');
        }
        if ((int)Db::value('SELECT COUNT(*) FROM coupon_uses WHERE coupon_id = ? AND tutor_id = ?', [(int)$c['id'], $tutorId]) >= max(1, (int)$c['per_student'])) {
            throw new RuntimeException('You have already used that code.');
        }
        $base = (int)$product['price_paise'];
        $off = $c['kind'] === 'percent' ? intdiv($base * min(100, max(0, (int)$c['value'])), 100) : min($base, max(0, (int)$c['value']));
        return ['coupon' => $c, 'price' => $base - $off, 'saved' => $off];
    }

    /** A teacher's use, recorded once its payment is paid (or the product given at nothing to pay). */
    public static function recordTutorUse(int $couponId, int $tutorId, ?int $paymentId, int $savedPaise): void
    {
        if ($paymentId !== null && Db::value('SELECT 1 FROM coupon_uses WHERE payment_id = ?', [$paymentId])) {
            return;
        }
        Db::insert('coupon_uses', ['coupon_id' => $couponId, 'student_id' => null, 'tutor_id' => $tutorId, 'payment_id' => $paymentId,
            'purchase_id' => null, 'saved_paise' => max(0, $savedPaise)]);
    }

    /** A use, recorded once its payment is paid (or the plan given, at nothing to pay). */
    public static function recordUse(int $couponId, int $studentId, ?int $paymentId, ?int $purchaseId, int $savedPaise): void
    {
        if ($paymentId !== null && Db::value('SELECT 1 FROM coupon_uses WHERE payment_id = ?', [$paymentId])) {
            return;
        }
        Db::insert('coupon_uses', ['coupon_id' => $couponId, 'student_id' => $studentId, 'payment_id' => $paymentId,
            'purchase_id' => $purchaseId, 'saved_paise' => max(0, $savedPaise)]);
    }

    /**
     * Add or change a coupon from the admin's form.
     *
     * @throws RuntimeException with a message for the admin
     */
    public static function save(int $id, array $in, string $by): int
    {
        $code = self::normalise((string)($in['code'] ?? ''));
        if (strlen($code) < 4 || strlen($code) > 30) {
            throw new RuntimeException('A code is 4 to 30 letters and digits, for example DIWALI25.');
        }
        $kind = ($in['kind'] ?? '') === 'flat' ? 'flat' : 'percent';
        if ($kind === 'percent') {
            $value = (int)($in['value'] ?? 0);
            if ($value < 1 || $value > 100) {
                throw new RuntimeException('A percentage off is between 1 and 100.');
            }
        } else {
            $value = Plans::paise((string)($in['value'] ?? '')) ?? 0;
            if ($value < 100) {
                throw new RuntimeException('An amount off is in rupees, at least ₹1.');
            }
        }
        $date = static fn(string $k, string $time): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in[$k] ?? '')) ? $in[$k] . ' ' . $time : null;
        $plans = array_values(array_unique(array_filter(array_map('intval', (array)($in['plan_ids'] ?? [])))));
        $forProducts = ($in['for_kind'] ?? '') === 'products';
        $products = array_values(array_unique(array_filter(array_map('intval', (array)($in['product_ids'] ?? [])))));
        $max = trim((string)($in['max_uses'] ?? ''));
        $data = [
            'code' => $code, 'kind' => $kind, 'value' => $value,
            'plan_ids' => !$forProducts && $plans ? implode(',', $plans) : null,
            'starts_at' => $date('starts', '00:00:00'), 'ends_at' => $date('ends', '23:59:59'),
            'max_uses' => $max === '' ? null : max(1, (int)$max),
            'per_student' => max(1, min(100, (int)($in['per_student'] ?? 1))),
            'is_active' => !empty($in['is_active']) ? 1 : 0,
            'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 255) ?: null,
        ];
        if (self::kindReady()) {
            $data['for_kind'] = $forProducts ? 'products' : 'plans';
            $data['product_ids'] = $forProducts && $products ? implode(',', $products) : null;
            // A code is changed only as the kind it was made: the admin's plan page never edits a product code.
            if ($id > 0 && !Db::value('SELECT 1 FROM coupons WHERE id = ?' . self::kindSql($forProducts ? 'products' : 'plans'), [$id])) {
                throw new RuntimeException('That code is not one you can change here.');
            }
        }
        try {
            if ($id > 0) {
                Db::update('coupons', $data, 'id = ?', [$id]);
                return $id;
            }
            return Db::insert('coupons', $data + ['created_by' => mb_substr($by, 0, 120)]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new RuntimeException('The code ' . $code . ' is already in use.');
            }
            throw $e;
        }
    }

    // ---- redeem codes ------------------------------------------------------------------------

    /**
     * Make $count codes for one plan. The codes are returned once and
     * only their hashes are kept.
     *
     * @return string[] the codes, "ABCD-EFGH-JKLM"
     */
    public static function makeRedeem(int $planId, int $count, ?int $days, string $label, ?string $expires, string $by): array
    {
        if (!Plans::find($planId)) {
            throw new RuntimeException('Choose a plan.');
        }
        $count = max(1, min(500, $count));
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // no 0/O, 1/I: read off a slip
        $out = [];
        while (count($out) < $count) {
            $raw = '';
            for ($i = 0; $i < 12; $i++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $stmt = Db::run('INSERT IGNORE INTO redeem_codes (code_hash, code_hint, plan_id, days, batch_label, expires_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [hash('sha256', $raw), substr($raw, -4), $planId, $days, mb_substr(trim($label), 0, 80) ?: null, $expires, mb_substr($by, 0, 120)]);
            if ($stmt->rowCount() > 0) {
                $out[] = implode('-', str_split($raw, 4));
            }
        }
        return $out;
    }

    /**
     * The offer code a student typed on the redeem page by mistake, or null.
     * A redeem code with the same letters wins, so this never hides one.
     */
    public static function offerInstead(string $code): ?string
    {
        $raw = self::normalise($code);
        if ($raw === '' || Db::value('SELECT 1 FROM redeem_codes WHERE code_hash = ?', [hash('sha256', $raw)])) {
            return null;
        }
        return Db::value('SELECT 1 FROM coupons WHERE code = ?' . self::kindSql('plans'), [$raw]) ? $raw : null;
    }

    /** Wrong codes typed today by this student. */
    public static function redeemFails(int $studentId): int
    {
        return (int)Db::value('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND attempted_at >= NOW() - INTERVAL 1 DAY', ['redeem:' . $studentId]);
    }

    /**
     * A student types a redeem code: its plan starts (days left on the
     * current one added, as for any plan).
     *
     * @return array the plan
     * @throws RuntimeException with a message for the student
     */
    public static function redeem(int $studentId, string $code): array
    {
        if (self::redeemFails($studentId) >= self::MAX_REDEEM_FAILS) {
            throw new RuntimeException('Too many wrong codes today. Try again tomorrow, or ask the institute.');
        }
        $raw = self::normalise($code);
        Db::begin();
        try {
            $r = strlen($raw) === 12 ? Db::one('SELECT * FROM redeem_codes WHERE code_hash = ? FOR UPDATE', [hash('sha256', $raw)]) : null;
            $why = match (true) {
                $r === null => 'That code is not one of ours. Check it and type it again.',
                $r['revoked_at'] !== null => 'That code has been cancelled. Please ask the institute.',
                $r['used_at'] !== null => 'That code has already been used.',
                $r['expires_at'] !== null && strtotime((string)$r['expires_at']) < time() => 'That code has expired.',
                default => null,
            };
            if ($why !== null) {
                Db::rollback();
                if ($r === null) {
                    Db::insert('login_attempts', ['username' => 'redeem:' . $studentId, 'ip_address' => client_ip()]);
                }
                throw new RuntimeException($why);
            }
            Db::run('UPDATE redeem_codes SET used_by = ?, used_at = NOW() WHERE id = ?', [$studentId, (int)$r['id']]);
            Db::commit();
        } catch (RuntimeException $e) {
            if (Db::pdo()->inTransaction()) {
                Db::rollback();
            }
            throw $e;
        }
        $plan = Plans::find((int)$r['plan_id']);
        Plans::grant($studentId, (int)$r['plan_id'], 'redeem', 0, null, 'Code …' . $r['code_hint'], 'redeem code', $r['days'] !== null ? (int)$r['days'] : null);
        return $plan;
    }
}
