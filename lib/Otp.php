<?php

/**
 * One-time codes, sent by email (and by SMS once a provider is set up),
 * for a guest proving their email, a student signing up, signing in
 * without a password, resetting it, or proving an address on their
 * profile.
 *
 * Only a keyed hash of each code is stored (HMAC with APP_KEY), never
 * the code, and it is never written to a log. Only the newest code for
 * an address and purpose works; it lasts TTL seconds and dies after
 * MAX_TRIES wrong guesses. Sending is limited per address (a minute
 * between codes, a few a day) and per IP, so the form cannot be used to
 * flood someone's inbox or run up SMS costs.
 *
 * Callers word their own pages; nothing here says whether an account
 * exists for an address.
 */

declare(strict_types=1);

final class Otp
{
    public const TTL            = 600;
    public const MAX_TRIES      = 5;
    public const RESEND_SECONDS = 60;
    public const PER_TARGET_DAY = 8;
    public const PER_IP_HOUR    = 30;

    /** Staff sign in with a code every time (StaffLogin), so more a day. */
    public const PER_TARGET_DAY_STAFF = 30;

    public const PURPOSES = ['guest', 'signup', 'login', 'reset', 'verify', 'staff', 'parent', 'tutor', 'admission'];

    /** How an address is compared: an email in lower case, a phone by its last ten digits. */
    public static function normalise(string $channel, string $target): string
    {
        if ($channel === 'phone') {
            $d = preg_replace('/\D+/', '', $target) ?? '';
            return strlen($d) >= 10 ? substr($d, -10) : '';
        }
        $e = mb_strtolower(trim($target));
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : '';
    }

    /** Can codes go out on this channel at all? */
    public static function available(string $channel): bool
    {
        return $channel === 'phone' ? Sms::configured() : Mailer::configured();
    }

    /**
     * Seconds before another code may be sent to this address for this
     * purpose. For staff a code already used does not hold up the next:
     * they sign in with a code every time, and one who signs out and in
     * again within the minute must still get a code.
     */
    public static function waitSeconds(string $channel, string $target, string $purpose): int
    {
        $last = Db::value(
            'SELECT MAX(created_at) FROM otp_codes WHERE channel = ? AND target = ? AND purpose = ?'
            . ($purpose === 'staff' ? ' AND used_at IS NULL' : ''),
            [$channel, self::normalise($channel, $target), $purpose]
        );
        return $last ? max(0, strtotime((string)$last) + self::RESEND_SECONDS - time()) : 0;
    }

    /**
     * Make a code, store its hash and send it.
     *
     * @throws RuntimeException with a message safe to show the student
     */
    public static function send(string $channel, string $target, string $purpose): void
    {
        self::guardArgs($channel, $purpose);
        $to = self::normalise($channel, $target);
        if ($to === '') {
            throw new RuntimeException($channel === 'phone' ? 'Enter a ten-digit mobile number.' : 'Enter a valid email address.');
        }
        if (!self::available($channel)) {
            throw new RuntimeException($channel === 'phone'
                ? 'Codes by SMS are not available yet. Use your email instead.'
                : 'Codes by email are not available right now. Please try again later or contact the institute.');
        }
        if (($wait = self::waitSeconds($channel, $to, $purpose)) > 0) {
            throw new RuntimeException("A code was just sent. You can ask for another in $wait seconds.");
        }
        $staff = $purpose === 'staff';
        $today = (int)Db::value(
            'SELECT COUNT(*) FROM otp_codes WHERE channel = ? AND target = ? AND (purpose = ?) = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)',
            [$channel, $to, 'staff', $staff ? 1 : 0]
        );
        if ($today >= ($staff ? self::PER_TARGET_DAY_STAFF : self::PER_TARGET_DAY)) {
            throw new RuntimeException('Too many codes have been sent to this address today. Please try again tomorrow.');
        }
        $ip = client_ip();
        $hour = (int)Db::value(
            'SELECT COUNT(*) FROM otp_codes WHERE ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)',
            [$ip]
        );
        if ($hour >= self::PER_IP_HOUR) {
            throw new RuntimeException('Too many codes have been asked for from this network. Please wait an hour and try again.');
        }

        self::cleanup();
        $code = (string)random_int(100000, 999999);
        // Only the newest code for this address and purpose works.
        Db::run('UPDATE otp_codes SET expires_at = NOW() WHERE channel = ? AND target = ? AND purpose = ? AND used_at IS NULL AND expires_at > NOW()',
            [$channel, $to, $purpose]);
        $id = Db::insert('otp_codes', [
            'channel'    => $channel,
            'target'     => $to,
            'purpose'    => $purpose,
            'code_hash'  => self::hash($channel, $to, $purpose, $code),
            'expires_at' => date('Y-m-d H:i:s', time() + self::TTL),
            'ip_address' => $ip,
        ]);
        try {
            $channel === 'phone' ? Sms::sendCode($to, $code) : self::email($to, $code, $purpose);
        } catch (RuntimeException $e) {
            // Not sent, so it must not count against the limits or block a retry.
            Db::run('DELETE FROM otp_codes WHERE id = ?', [$id]);
            error_log('OTP not sent by ' . $channel . ': ' . $e->getMessage());
            throw new RuntimeException($channel === 'phone'
                ? 'The SMS could not be sent just now. Please try again in a minute.'
                : 'The email could not be sent just now. Please check the address and try again in a minute.');
        }
    }

    /**
     * Check a typed code.
     *
     * @return string 'ok', 'wrong', 'expired', 'locked' or 'none'
     */
    public static function check(string $channel, string $target, string $purpose, string $code): string
    {
        self::guardArgs($channel, $purpose);
        $to = self::normalise($channel, $target);
        $row = $to === '' ? null : Db::one(
            'SELECT * FROM otp_codes WHERE channel = ? AND target = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1',
            [$channel, $to, $purpose]
        );
        if (!$row) {
            return 'none';
        }
        if (strtotime((string)$row['expires_at']) <= time()) {
            return 'expired';
        }
        if ((int)$row['tries'] >= self::MAX_TRIES) {
            return 'locked';
        }
        $code = preg_replace('/\D+/', '', $code) ?? '';
        if (strlen($code) === 6 && hash_equals((string)$row['code_hash'], self::hash($channel, $to, $purpose, $code))) {
            // Used once only, even by two requests at the same moment.
            $won = Db::run('UPDATE otp_codes SET used_at = NOW() WHERE id = ? AND used_at IS NULL', [(int)$row['id']])->rowCount();
            return $won === 1 ? 'ok' : 'none';
        }
        Db::run('UPDATE otp_codes SET tries = tries + 1 WHERE id = ?', [(int)$row['id']]);
        return (int)$row['tries'] + 1 >= self::MAX_TRIES ? 'locked' : 'wrong';
    }

    /** What to tell the student about a result of check(). */
    public static function message(string $result): string
    {
        return match ($result) {
            'ok'      => 'Done.',
            'wrong'   => 'That code is not right. Check it and try again.',
            'expired' => 'That code has run out. Ask for a new one.',
            'locked'  => 'Too many wrong tries for this code. Ask for a new one.',
            default   => 'There is no code waiting for this address. Ask for a new one.',
        };
    }

    // ---- inside ---------------------------------------------------------

    private static function hash(string $channel, string $to, string $purpose, string $code): string
    {
        return hash_hmac('sha256', "$channel|$to|$purpose|$code", APP_KEY);
    }

    private static function guardArgs(string $channel, string $purpose): void
    {
        if (!in_array($channel, ['email', 'phone'], true) || !in_array($purpose, self::PURPOSES, true)) {
            throw new InvalidArgumentException('Unknown code channel or purpose.');
        }
    }

    private static function email(string $to, string $code, string $purpose): void
    {
        $brand = brand_name();
        $why = match ($purpose) {
            'guest'  => 'to start a test',
            'signup' => 'to create your account',
            'login'  => 'to sign in',
            'reset'  => 'to set a new password',
            'staff'  => 'to sign in to the staff area',
            'parent' => 'to sign in as a parent',
            'tutor'  => 'to sign in as a teacher',
            'admission' => 'to send your admission form',
            default  => 'to confirm this email address',
        };
        $mins = (int)(self::TTL / 60);
        $text = "Your code $why on $brand is:\n\n    $code\n\n"
            . "It works for $mins minutes. If you did not ask for it, ignore this email; nothing happens without the code.\n\n— $brand";
        $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#1f2937;max-width:460px">'
            . '<p>Your code ' . e($why) . ' on <strong>' . e($brand) . '</strong> is:</p>'
            . '<p style="font-size:30px;font-weight:700;letter-spacing:6px;margin:16px 0">' . e($code) . '</p>'
            . '<p>It works for ' . $mins . ' minutes. If you did not ask for it, ignore this email; nothing happens without the code.</p>'
            . '<p style="color:#6b7280">— ' . e($brand) . '</p></div>';
        // Logged for the Email log without the code: a kept code is a key.
        Notify::sendNow($to, 'signin_code', "$code is your $brand code", $text, $html, [
            'subject' => "Code $why on $brand",
            'text'    => "A six-digit code $why was sent to this address. The code itself is never kept.",
        ]);
    }

    /** Rows older than a day serve no limit any more. Now and then is enough. */
    private static function cleanup(): void
    {
        if (random_int(1, 20) === 1) {
            Db::run('DELETE FROM otp_codes WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
        }
    }
}
