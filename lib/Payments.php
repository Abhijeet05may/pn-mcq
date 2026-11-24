<?php

/**
 * Online payment for plans (migration 026), teacher users' products
 * (migration 065) and institute fees (migration 074), through Razorpay or
 * PayU, as the admin sets on admin/payment_settings.php. A fee payment's row
 * has student_fee_id and the payer, and no student_id or plan_id, so every
 * reader of plan payments leaves it out.
 *
 * The student pays on the gateway's own page: Razorpay through a Payment
 * Link (we redirect to it), PayU through its hosted form (we post to it).
 * No gateway script runs on our pages, and no card, UPI or bank detail
 * ever reaches us.
 *
 * A plan starts only after the server has checked the gateway's own
 * signature: on the student's way back (pay/return.php) or from the
 * gateway's webhook (pay/webhook.php), whichever comes first. markPaid()
 * locks the row, checks the amount, and starts the plan once; the second
 * arrival finds it paid and does nothing. The browser's word is never
 * taken for anything.
 */

declare(strict_types=1);

final class Payments
{
    public const GATEWAYS = ['razorpay' => 'Razorpay', 'payu' => 'PayU'];
    /**
     * Our order references: OR + yymmdd + 8 hex, the same on every
     * client's copy. Payments made before 1.7.1 began "PN" (this
     * institute's initials) and are still found.
     */
    public const REF_PREFIX = 'OR';
    private const REF_PATTERN = '/^(OR|PN)\d{6}[0-9A-F]{8}$/';
    private const RAZORPAY_API = 'https://api.razorpay.com/v1';
    private const PAYU_URL = ['test' => 'https://test.payu.in/_payment', 'live' => 'https://secure.payu.in/_payment'];

    // ---- settings ---------------------------------------------------------------------

    public static function gateway(): ?string
    {
        $g = (string)get_setting('pay_gateway');
        return isset(self::GATEWAYS[$g]) ? $g : null;
    }

    public static function mode(): string
    {
        return get_setting('pay_mode') === 'live' ? 'live' : 'test';
    }

    /** The saved keys for a gateway (secrets decrypted), for this machine only. */
    public static function keys(string $gateway): array
    {
        return $gateway === 'razorpay'
            ? ['key_id' => trim((string)get_setting('rzp_key_id')), 'key_secret' => (string)Secret::setting('rzp_key_secret'),
               'webhook_secret' => (string)Secret::setting('rzp_webhook_secret')]
            : ['key' => trim((string)get_setting('payu_key')), 'salt' => (string)Secret::setting('payu_salt')];
    }

    /** Can a student pay now? A gateway chosen, its keys saved, and curl for Razorpay. */
    public static function ready(): bool
    {
        $g = self::gateway();
        if ($g === null) {
            return false;
        }
        $k = self::keys($g);
        return $g === 'razorpay'
            ? $k['key_id'] !== '' && $k['key_secret'] !== '' && function_exists('curl_init')
            : $k['key'] !== '' && $k['salt'] !== '';
    }

    /** Where the gateway's webhook is to be pointed, shown on the settings page. */
    public static function webhookUrl(string $gateway): string
    {
        return Notify::siteUrl('pay/webhook.php?g=' . $gateway);
    }

    public static function returnUrl(string $gateway): string
    {
        return Notify::siteUrl('pay/return.php?g=' . $gateway);
    }

    // ---- paying ------------------------------------------------------------------------------

    /**
     * Start paying for a plan.
     *
     * @return array{kind:string,url?:string,action?:string,fields?:array,payment?:int,purchase?:int}
     *   "redirect" to url (Razorpay), "form": post fields to action (PayU),
     *   or "free": a coupon left nothing to pay and the plan has started
     * @throws RuntimeException with a message for the student
     */
    public static function start(int $studentId, int $planId, string $phone = '', string $coupon = ''): array
    {
        $g = self::gateway();
        $s = Db::one('SELECT * FROM students WHERE id = ? AND is_active = 1 AND deleted_at IS NULL', [$studentId]);
        if (!$s || Student::type($s) !== Student::TYPE_USER) {
            throw new RuntimeException('Plans are for personal accounts. An institute student needs none.');
        }
        $plan = Plans::find($planId);
        if (!$plan || !(int)$plan['is_active']) {
            throw new RuntimeException('That plan is not on sale now.');
        }
        $email = trim((string)$s['email']);
        if ($email === '') {
            throw new RuntimeException('Add an email to your account first: the receipt is sent to it.');
        }
        $amount = Plans::price($plan);
        $couponRow = null;
        if (trim($coupon) !== '') {
            $applied = Coupons::apply($coupon, $plan, $studentId);
            $couponRow = $applied['coupon'];
            // A gateway takes at least ₹1: a few paise left are rounded up to it.
            $amount = $applied['price'] === 0 ? 0 : max(100, $applied['price']);
        }
        // Nothing to pay: the plan starts now, with no gateway.
        if ($amount === 0) {
            $purchase = Plans::grant($studentId, $planId, 'payment', 0, null, 'Coupon ' . $couponRow['code'], 'coupon');
            Coupons::recordUse((int)$couponRow['id'], $studentId, null, $purchase, Plans::price($plan));
            return ['kind' => 'free', 'purchase' => $purchase];
        }
        if ($g === null || !self::ready()) {
            throw new RuntimeException('Online payment is not open yet. Please ask the institute.');
        }
        $ref = self::REF_PREFIX . date('ymd') . strtoupper(bin2hex(random_bytes(4)));
        $id = Db::insert('payments', [
            'order_ref' => $ref, 'student_id' => $studentId, 'plan_id' => $planId,
            'list_paise' => (int)$plan['price_paise'], 'amount_paise' => $amount,
            'coupon_id' => $couponRow ? (int)$couponRow['id'] : null,
            'gateway' => $g, 'mode' => self::mode(),
        ]);
        return self::openGateway($id, $ref, $amount, $plan['name'] . ' · ' . (int)$plan['days'] . ' days', (string)$plan['name'],
            (string)$s['name'], $email, $phone !== '' ? $phone : (string)$s['phone'], 'Student');
    }

    /**
     * Start paying for a teacher user's product (lib/TutorShop.php, migration
     * 065): the same gateways and return page as a plan. An offer code for
     * products (migration 083) lowers the price; one that leaves nothing to
     * pay starts the product at once ("free").
     *
     * @return array{kind:string,url?:string,action?:string,fields?:array,payment?:int,purchase?:int}
     * @throws RuntimeException with a message for the teacher
     */
    public static function startTutor(int $tutorId, int $productId, string $phone = '', string $coupon = ''): array
    {
        if (!TutorShop::payReady()) {
            throw new RuntimeException('Run the database update first.');
        }
        $t = Tutor::find($tutorId);
        if (!$t || $t['status'] !== 'active') {
            throw new RuntimeException('This teacher account is not open.');
        }
        $p = TutorShop::product($productId);
        if (!$p || !(int)$p['is_active']) {
            throw new RuntimeException('That product is not on sale now.');
        }
        // An offer code for products (migration 083, F82), checked again here.
        $couponRow = null;
        $amount = (int)$p['price_paise'];
        if (trim($coupon) !== '') {
            $applied = Coupons::applyProduct($coupon, $p, $tutorId);
            $couponRow = $applied['coupon'];
            $amount = $applied['price'];
        }
        // Nothing to pay: the product starts now, with no payment row.
        if ($couponRow !== null && $amount === 0) {
            $purchase = TutorShop::grant($tutorId, $productId, 'coupon', 0, null, 'Code ' . $couponRow['code']);
            Coupons::recordTutorUse((int)$couponRow['id'], $tutorId, null, (int)$p['price_paise']);
            return ['kind' => 'free', 'purchase' => $purchase];
        }
        $g = self::gateway();
        if ($g === null || !self::ready()) {
            throw new RuntimeException('Online payment is not open yet. Please write to the institute.');
        }
        $ref = self::REF_PREFIX . date('ymd') . strtoupper(bin2hex(random_bytes(4)));
        $id = Db::insert('payments', [
            'order_ref' => $ref, 'student_id' => null, 'plan_id' => null, 'tutor_id' => $tutorId, 'product_id' => $productId,
            'list_paise' => (int)$p['price_paise'], 'amount_paise' => $amount, 'coupon_id' => $couponRow ? (int)$couponRow['id'] : null,
            'gateway' => $g, 'mode' => self::mode(),
        ]);
        return self::openGateway($id, $ref, $amount, $p['name'] . ' · ' . (int)$p['days'] . ' days', (string)$p['name'],
            (string)$t['name'], (string)$t['email'], $phone !== '' ? $phone : (string)$t['phone'], 'Teacher');
    }

    /**
     * Start paying institute fees online (migration 074, F46, F47): the
     * student, or a parent of theirs, pays one of Fees::payChoices() on one
     * account. The amount is fixed here, never taken from the browser, and
     * no charge is added (the institute bears the gateway's fee).
     *
     * @param string $payerKind 'student' or 'parent'
     * @return array{kind:string,url?:string,action?:string,fields?:array,payment?:int}
     * @throws RuntimeException with a message for the payer
     */
    public static function startFee(string $payerKind, int $payerId, int $feeId, string $choice, string $phone = ''): array
    {
        if (!Fees::onlineOn()) {
            throw new RuntimeException('Paying fees online is not open. Please pay at the institute office.');
        }
        $f = Fees::account($feeId);
        if (!$f) {
            throw new RuntimeException('That fee account is not there.');
        }
        if ($payerKind === 'student') {
            $payer = Db::one('SELECT name, email, phone FROM students WHERE id = ? AND is_active = 1 AND deleted_at IS NULL', [$payerId]);
            if (!$payer || (int)$f['student_id'] !== $payerId) {
                throw new RuntimeException('That fee account is not yours.');
            }
        } elseif ($payerKind === 'parent') {
            $payer = Guardian::find($payerId);
            if (!$payer || !(int)$payer['is_active'] || !Guardian::child($payerId, (int)$f['student_id'])) {
                throw new RuntimeException('That fee account is not your child\'s.');
            }
        } else {
            throw new RuntimeException('Sign in to pay.');
        }
        if ($f['status'] !== 'open') {
            throw new RuntimeException('This fee account is closed. Please ask the institute office.');
        }
        $choices = Fees::payChoices($f);
        if (!isset($choices[$choice])) {
            throw new RuntimeException('Choose what to pay: the next instalment, everything overdue or the whole balance.');
        }
        $email = trim((string)$payer['email']);
        if ($email === '') {
            throw new RuntimeException('Add an email to your account first: the receipt is sent to it.');
        }
        $g = (string)self::gateway();
        $amount = $choices[$choice];
        $ref = self::REF_PREFIX . date('ymd') . strtoupper(bin2hex(random_bytes(4)));
        $id = Db::insert('payments', [
            'order_ref' => $ref, 'student_id' => null, 'plan_id' => null, 'student_fee_id' => $feeId,
            'payer_kind' => $payerKind, 'payer_id' => $payerId,
            'list_paise' => $amount, 'amount_paise' => $amount, 'coupon_id' => null,
            'gateway' => $g, 'mode' => self::mode(),
        ]);
        return self::openGateway($id, $ref, $amount, 'Fees: ' . $f['title'] . ' · ' . $f['student_name'], 'Fees',
            (string)$payer['name'], $email, $phone !== '' ? $phone : (string)($payer['phone'] ?? ''), $payerKind === 'parent' ? 'Parent' : 'Student');
    }

    /** Open the gateway for a payment row already made: Razorpay's link, or PayU's form. */
    private static function openGateway(int $id, string $ref, int $amount, string $description, string $product,
                                        string $name, string $email, string $phone, string $fallbackName): array
    {
        $g = (string)self::gateway();
        try {
            if ($g === 'razorpay') {
                $k = self::keys('razorpay');
                $digits = preg_replace('/\D/', '', $phone);
                $link = self::razorpay('POST', '/payment_links', [
                    'amount' => $amount, 'currency' => 'INR', 'accept_partial' => false,
                    'reference_id' => $ref, 'description' => mb_substr($description, 0, 200),
                    'customer' => array_filter(['name' => $name, 'email' => $email,
                        'contact' => preg_match('/^\d{10}$/', (string)$digits) ? '+91' . $digits : null]),
                    'notify' => ['sms' => false, 'email' => false], 'reminder_enable' => false,
                    'callback_url' => self::returnUrl('razorpay'), 'callback_method' => 'get',
                    'expire_by' => time() + 30 * 60,
                ], $k);
                if (empty($link['id']) || empty($link['short_url'])) {
                    throw new RuntimeException('The payment page could not be opened.');
                }
                Db::update('payments', ['gateway_ref' => mb_substr((string)$link['id'], 0, 80)], 'id = ?', [$id]);
                return ['kind' => 'redirect', 'url' => (string)$link['short_url'], 'payment' => $id];
            }

            // PayU: its form, posted from the student's browser.
            $k = self::keys('payu');
            $phone = preg_replace('/\D/', '', $phone);
            if (!preg_match('/^[6-9]\d{9}$/', (string)$phone)) {
                throw new RuntimeException('Type your 10-digit mobile number: PayU asks for one.');
            }
            $f = [
                'key' => $k['key'], 'txnid' => $ref, 'amount' => number_format($amount / 100, 2, '.', ''),
                'productinfo' => trim(preg_replace('/[^A-Za-z0-9 +\-]/', '', $product) ?: 'Plan'),
                'firstname' => trim(preg_replace('/[^\p{L} ]/u', '', explode(' ', trim($name))[0]) ?: $fallbackName),
                'email' => $email, 'phone' => $phone,
                'surl' => self::returnUrl('payu'), 'furl' => self::returnUrl('payu'),
                'udf1' => (string)$id, 'udf2' => '', 'udf3' => '', 'udf4' => '', 'udf5' => '',
            ];
            $f['hash'] = self::payuRequestHash($f, $k['salt']);
            return ['kind' => 'form', 'action' => (string)(PAY_CRED['payu_url'] ?? self::PAYU_URL[self::mode()]), 'fields' => $f, 'payment' => $id];
        } catch (RuntimeException $e) {
            Db::update('payments', ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 255)], 'id = ?', [$id]);
            throw $e;
        }
    }

    /** One call to Razorpay's API, with the key pair; the decoded answer. */
    private static function razorpay(string $method, string $path, ?array $body, array $k): array
    {
        $c = curl_init(rtrim((string)(PAY_CRED['razorpay_api'] ?? self::RAZORPAY_API), '/') . $path);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERPWD => $k['key_id'] . ':' . $k['key_secret'],
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        if ($body !== null) {
            curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $err = curl_error($c);
        curl_close($c);
        if ($raw === false) {
            error_log('Razorpay: ' . $err);
            throw new RuntimeException('Razorpay could not be reached. Please try again in a minute.');
        }
        $j = json_decode((string)$raw, true);
        if ($code >= 400 || !is_array($j)) {
            // Razorpay's own words, for staff; never the keys.
            $why = is_array($j) ? (string)($j['error']['description'] ?? 'error ' . $code) : 'error ' . $code;
            error_log('Razorpay ' . $path . ': ' . $why);
            throw new RuntimeException($code === 401 ? 'The Razorpay keys were not accepted. The admin should check them.' : 'Razorpay could not open the payment: ' . mb_substr($why, 0, 120));
        }
        return $j;
    }

    public static function payuRequestHash(array $f, string $salt): string
    {
        return hash('sha512', implode('|', [$f['key'], $f['txnid'], $f['amount'], $f['productinfo'], $f['firstname'], $f['email'],
            $f['udf1'], $f['udf2'], $f['udf3'], $f['udf4'], $f['udf5'], '', '', '', '', '', $salt]));
    }

    public static function payuResponseHash(array $p, string $salt): string
    {
        $s = implode('|', [$salt, (string)($p['status'] ?? ''), '', '', '', '', '', (string)($p['udf5'] ?? ''), (string)($p['udf4'] ?? ''),
            (string)($p['udf3'] ?? ''), (string)($p['udf2'] ?? ''), (string)($p['udf1'] ?? ''), (string)($p['email'] ?? ''),
            (string)($p['firstname'] ?? ''), (string)($p['productinfo'] ?? ''), (string)($p['amount'] ?? ''), (string)($p['txnid'] ?? ''),
            (string)($p['key'] ?? '')]);
        if (!empty($p['additionalCharges'])) {
            $s = $p['additionalCharges'] . '|' . $s;
        }
        return hash('sha512', $s);
    }

    // ---- coming back --------------------------------------------------------------------------

    /**
     * The student back from Razorpay (GET). Signature: HMAC-SHA256 of
     * link id | reference | status | payment id, with the key secret.
     *
     * @return array|null the payment row, or null for a request that is not ours
     */
    public static function razorpayReturn(array $q): ?array
    {
        $need = ['razorpay_payment_id', 'razorpay_payment_link_id', 'razorpay_payment_link_reference_id', 'razorpay_payment_link_status', 'razorpay_signature'];
        foreach ($need as $n) {
            if (!isset($q[$n]) || !is_string($q[$n])) {
                return null;
            }
        }
        $k = self::keys('razorpay');
        $want = hash_hmac('sha256', $q['razorpay_payment_link_id'] . '|' . $q['razorpay_payment_link_reference_id'] . '|'
            . $q['razorpay_payment_link_status'] . '|' . $q['razorpay_payment_id'], $k['key_secret']);
        if ($k['key_secret'] === '' || !hash_equals($want, $q['razorpay_signature'])) {
            error_log('Razorpay return: signature does not match for ' . substr($q['razorpay_payment_link_reference_id'], 0, 40));
            return null;
        }
        $p = self::byRef($q['razorpay_payment_link_reference_id']);
        if (!$p || $p['gateway'] !== 'razorpay' || ($p['gateway_ref'] !== null && $p['gateway_ref'] !== $q['razorpay_payment_link_id'])) {
            return null;
        }
        if ($q['razorpay_payment_link_status'] === 'paid') {
            self::markPaid($p['order_ref'], $q['razorpay_payment_id'], (int)$p['amount_paise'], 'razorpay');
        } else {
            self::markFailed($p['order_ref'], 'Razorpay: ' . $q['razorpay_payment_link_status']);
        }
        return self::byRef($p['order_ref']);
    }

    /** Razorpay's webhook: the body signed with the webhook secret. */
    public static function razorpayWebhook(string $body, string $signature): bool
    {
        $secret = self::keys('razorpay')['webhook_secret'];
        if ($secret === '' || !hash_equals(hash_hmac('sha256', $body, $secret), $signature)) {
            return false;
        }
        $j = json_decode($body, true);
        if (($j['event'] ?? '') !== 'payment_link.paid') {
            return true;    // Not one we act on; Razorpay need not send it again.
        }
        $ref = (string)($j['payload']['payment_link']['entity']['reference_id'] ?? '');
        $pid = (string)($j['payload']['payment']['entity']['id'] ?? '');
        $amount = (int)($j['payload']['payment']['entity']['amount'] ?? -1);
        if ($ref !== '' && $pid !== '') {
            self::markPaid($ref, $pid, $amount, 'razorpay');
        }
        return true;
    }

    /**
     * PayU's answer, posted by the student's browser (return) or by PayU
     * (webhook): the same fields, with PayU's reverse hash.
     *
     * @return array|null the payment row, or null when the hash does not check out
     */
    public static function payuResult(array $post): ?array
    {
        $k = self::keys('payu');
        if ($k['salt'] === '' || ($post['key'] ?? '') !== $k['key'] || !is_string($post['hash'] ?? null)
            || !hash_equals(self::payuResponseHash($post, $k['salt']), strtolower($post['hash']))) {
            error_log('PayU: hash does not match for ' . substr((string)($post['txnid'] ?? ''), 0, 40));
            return null;
        }
        $p = self::byRef((string)$post['txnid']);
        if (!$p || $p['gateway'] !== 'payu') {
            return null;
        }
        if (($post['status'] ?? '') === 'success') {
            self::markPaid($p['order_ref'], (string)($post['mihpayid'] ?? $post['txnid']), (int)round((float)$post['amount'] * 100), 'payu');
        } else {
            self::markFailed($p['order_ref'], 'PayU: ' . mb_substr((string)($post['error_Message'] ?? $post['status'] ?? 'failed'), 0, 120));
        }
        return self::byRef($p['order_ref']);
    }

    // ---- the record -----------------------------------------------------------------------------

    public static function byRef(string $ref): ?array
    {
        if (!preg_match(self::REF_PATTERN, $ref)) {
            return null;
        }
        // A teacher user's payment has a product, not a plan (migration 065); plan_name carries its name.
        if (TutorShop::payReady()) {
            return Db::one('SELECT pay.*, COALESCE(p.name, tp.name) AS plan_name FROM payments pay LEFT JOIN plans p ON p.id = pay.plan_id
                              LEFT JOIN tutor_products tp ON tp.id = pay.product_id WHERE pay.order_ref = ?', [$ref]);
        }
        return Db::one('SELECT pay.*, p.name AS plan_name FROM payments pay JOIN plans p ON p.id = pay.plan_id WHERE pay.order_ref = ?', [$ref]);
    }

    /**
     * The gateway has confirmed the money: start the plan, once. The row is
     * locked so a return and a webhook arriving together start one plan.
     *
     * @return int|null the purchase id, or null when refused (amount, unknown)
     */
    public static function markPaid(string $ref, string $gatewayPaymentId, int $amountPaise, string $gateway): ?int
    {
        Db::begin();
        try {
            $p = Db::one('SELECT * FROM payments WHERE order_ref = ? FOR UPDATE', [$ref]);
            if (!$p || $p['gateway'] !== $gateway) {
                Db::rollback();
                return null;
            }
            if ($p['status'] === 'paid') {
                Db::commit();
                return self::outcome($p);
            }
            if ($amountPaise !== (int)$p['amount_paise']) {
                Db::update('payments', ['error' => 'Amount ' . $amountPaise . ' paise does not match ' . $p['amount_paise']], 'id = ?', [(int)$p['id']]);
                Db::commit();
                error_log('Payment ' . $ref . ': amount mismatch, plan not started');
                return null;
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }

        // The plan and the row's status together: Plans::grant() has its own
        // transaction, so the "paid" mark is guarded by the row's state.
        $claimed = Db::run("UPDATE payments SET status = 'paid', gateway_payment_id = ?, paid_at = NOW(), error = NULL WHERE id = ? AND status <> 'paid'",
            [mb_substr($gatewayPaymentId, 0, 80), (int)$p['id']])->rowCount();
        if ($claimed === 0) {
            return self::outcome($p);
        }
        // Institute fees (migration 074): the money goes on the fee account with the
        // next receipt number. It is never refused, since it has been taken; if it
        // cannot be recorded the row says so and the office records it.
        if (!empty($p['student_fee_id'])) {
            $p['gateway_payment_id'] = $gatewayPaymentId;
            try {
                $fp = Fees::payOnline($p);
            } catch (Throwable $e) {
                Db::update('payments', ['error' => mb_substr('Paid, but not yet on the fee account: ' . error_text($e), 0, 255)], 'id = ?', [(int)$p['id']]);
                error_log('Fee payment ' . $ref . ': ' . $e->getMessage());
                return null;
            }
            self::feeReceipt((int)$p['id'], $fp);
            return $fp;
        }
        // A teacher user's product: its purchase points back at the payment
        // (payments.purchase_id stays a plan purchase's).
        if (!empty($p['tutor_id'])) {
            $purchase = TutorShop::grant((int)$p['tutor_id'], (int)$p['product_id'], 'payment', (int)$p['amount_paise'], (int)$p['id'], 'Ref ' . $ref);
            if ($p['coupon_id'] !== null) {
                Coupons::recordTutorUse((int)$p['coupon_id'], (int)$p['tutor_id'], (int)$p['id'], (int)$p['list_paise'] - (int)$p['amount_paise']);
            }
            self::tutorReceipt((int)$p['id']);
            return $purchase;
        }
        $purchase = Plans::grant((int)$p['student_id'], (int)$p['plan_id'], 'payment', (int)$p['amount_paise'], (int)$p['id'], 'Ref ' . $ref, 'online payment');
        Db::update('payments', ['purchase_id' => $purchase], 'id = ?', [(int)$p['id']]);
        if ($p['coupon_id'] !== null) {
            Coupons::recordUse((int)$p['coupon_id'], (int)$p['student_id'], (int)$p['id'], $purchase, (int)$p['list_paise'] - (int)$p['amount_paise']);
        }
        self::receipt((int)$p['id']);
        return $purchase;
    }

    /** What a payment already paid gave: the fee payment, the teacher's purchase or the plan purchase. */
    private static function outcome(array $p): ?int
    {
        if (!empty($p['student_fee_id'])) {
            $id = (int)Db::value('SELECT id FROM fee_payments WHERE payment_id = ?', [(int)$p['id']]);
            return $id ?: null;
        }
        if (!empty($p['tutor_id'])) {
            return (int)Db::value('SELECT id FROM tutor_purchases WHERE payment_id = ?', [(int)$p['id']]);
        }
        return (int)Db::value('SELECT purchase_id FROM payments WHERE id = ?', [(int)$p['id']]);
    }

    public static function markFailed(string $ref, string $why): void
    {
        Db::run("UPDATE payments SET status = 'failed', error = ? WHERE order_ref = ? AND status = 'created'", [mb_substr($why, 0, 255), $ref]);
    }

    /** The receipt by email: essential, so never stopped. */
    private static function receipt(int $paymentId): void
    {
        try {
            $r = Db::one('SELECT pay.*, p.name AS plan_name, s.name, s.email, pp.ends_at FROM payments pay
                            JOIN plans p ON p.id = pay.plan_id JOIN students s ON s.id = pay.student_id
                            LEFT JOIN plan_purchases pp ON pp.id = pay.purchase_id WHERE pay.id = ?', [$paymentId]);
            if (!$r || trim((string)$r['email']) === '') {
                return;
            }
            Notify::queue((string)$r['email'], 'receipt', 'Payment received: ' . $r['plan_name'], [
                'Hello ' . $r['name'] . ',',
                'We have received ' . Plans::money((int)$r['amount_paise']) . ' for ' . $r['plan_name'] . '. Your plan is on until '
                    . date('j M Y, g:i a', strtotime((string)$r['ends_at'])) . '.',
                'Payment reference: ' . $r['order_ref'] . ($r['gateway_payment_id'] ? ' (' . self::GATEWAYS[$r['gateway']] . ' ' . $r['gateway_payment_id'] . ')' : '') . '.',
                'Keep this email as your receipt. If you were charged twice, write to us within 7 days with this reference.',
            ], ['Go to my dashboard', Notify::siteUrl('student/home.php')], 'pay:' . $paymentId);
        } catch (Throwable $e) {
            error_log('receipt email: ' . $e->getMessage());
        }
    }

    /** A teacher user's receipt by email: essential, so never stopped. */
    private static function tutorReceipt(int $paymentId): void
    {
        try {
            $r = Db::one('SELECT pay.*, tp.name AS product_name, t.name, t.email, u.starts_on, u.ends_on FROM payments pay
                            JOIN tutor_products tp ON tp.id = pay.product_id JOIN tutors t ON t.id = pay.tutor_id
                            LEFT JOIN tutor_purchases u ON u.payment_id = pay.id WHERE pay.id = ?', [$paymentId]);
            if (!$r || trim((string)$r['email']) === '') {
                return;
            }
            Notify::queue((string)$r['email'], 'receipt', 'Payment received: ' . $r['product_name'], [
                'Hello ' . $r['name'] . ',',
                'We have received ' . Plans::money((int)$r['amount_paise']) . ' for ' . $r['product_name'] . '. It runs from '
                    . date('j M Y', strtotime((string)$r['starts_on'])) . ' to ' . date('j M Y', strtotime((string)$r['ends_on'])) . '.',
                'Payment reference: ' . $r['order_ref'] . ($r['gateway_payment_id'] ? ' (' . self::GATEWAYS[$r['gateway']] . ' ' . $r['gateway_payment_id'] . ')' : '') . '.',
                'Keep this email as your receipt. If you were charged twice, write to us within 7 days with this reference.',
            ], ['Go to my papers', Notify::siteUrl('tutor/index.php')], 'pay:' . $paymentId);
        } catch (Throwable $e) {
            error_log('receipt email: ' . $e->getMessage());
        }
    }

    /**
     * Fees paid online: the receipt by email to whoever paid and to the
     * student (essential, so never stopped). The receipt itself prints from
     * the fees page.
     */
    private static function feeReceipt(int $paymentId, int $feePaymentId): void
    {
        try {
            $pay = Db::one('SELECT * FROM payments WHERE id = ?', [$paymentId]);
            $r = Fees::receipt($feePaymentId);
            if (!$pay || !$r || !$r['account']) {
                return;
            }
            $f = $r['account'];
            $to = [];
            if ($pay['payer_kind'] === 'parent' && ($par = Guardian::find((int)$pay['payer_id']))) {
                $to[] = [(string)$par['name'], (string)$par['email'], 'parent/index.php?child=' . (int)$f['student_id']];
            }
            $st = Db::one('SELECT name, email FROM students WHERE id = ?', [(int)$f['student_id']]);
            if ($st && trim((string)$st['email']) !== '') {
                $to[] = [(string)$st['name'], (string)$st['email'], 'student/fees.php'];
            }
            $after = (int)$r['balance_after'];
            foreach ($to as [$name, $email, $link]) {
                Notify::queue($email, 'receipt', 'Fees received: ' . Fees::money((int)$pay['amount_paise']), [
                    'Hello ' . $name . ',',
                    'We have received ' . Fees::money((int)$pay['amount_paise']) . ' towards ' . $f['title'] . ' for ' . $f['student_name'] . '. Receipt number ' . $r['receipt_no'] . '.',
                    $after > 0 ? 'Still to pay on this account: ' . Fees::money($after) . '.'
                        : ($after < 0 ? 'This is ' . Fees::money(-$after) . ' more than was due; the institute office will return it.' : 'Nothing more is due on this account.'),
                    'Payment reference: ' . $pay['order_ref'] . ' (' . self::GATEWAYS[$pay['gateway']] . ' ' . $pay['gateway_payment_id'] . '). The receipt prints from the fees page.',
                ], ['See the receipt', Notify::siteUrl($link)], 'pay:' . $paymentId);
            }
        } catch (Throwable $e) {
            error_log('fee receipt email: ' . $e->getMessage());
        }
    }

    /** Staff note a refund made in the gateway's own dashboard (the plan is ended separately). */
    public static function markRefunded(int $paymentId, string $note, string $by): void
    {
        Db::run("UPDATE payments SET status = 'refunded', note = ? WHERE id = ? AND status = 'paid'",
            [mb_substr(trim($note) . ' · ' . $by, 0, 255), $paymentId]);
    }
}
