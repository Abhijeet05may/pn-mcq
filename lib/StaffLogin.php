<?php

/**
 * Every staff sign-in, kept: who tried, from which IP and device, and how
 * it went; the account lock; the emails to the super admin's own
 * address; and the email code (2-step) with the super admin's recovery
 * codes. The only reader and writer of staff_logins, staff_log_purges and
 * staff_recovery_codes (migration 039).
 *
 * Owner's request (Nov 2026). Rules:
 * - No password is ever stored, right or wrong. A wrong password is
 *   mostly the right one mistyped, or the person's password somewhere
 *   else; kept, the log and every backup would be a list of them.
 * - The history is never emptied by a schedule. The super admin deletes
 *   it from super/staff_logins.php, and each deletion is recorded in
 *   staff_log_purges, which nothing in the app deletes from: someone who
 *   got in and wiped their tracks still leaves that line.
 * - Five wrong tries (password or code) lock an editor's or admin's
 *   account for LOCK_MINUTES, from any IP; only the super admin opens it
 *   sooner. A super admin account is locked from the failing IP only
 *   (Auth's own throttle), so nobody can keep the owner out by typing
 *   their username from elsewhere.
 * - Emails go to the address set on the page (setting staff_alert_email)
 *   at every sign-in and at every lock, after the page has been sent, so
 *   a slow mail server never holds up a sign-in. Unknown usernames are
 *   summed up at most once an hour by cron/mail.php, so an attack does
 *   not become hundreds of emails.
 */

declare(strict_types=1);

final class StaffLogin
{
    public const LOCK_FAILS   = 5;
    public const LOCK_MINUTES = 30;
    public const PER_PAGE     = 50;

    /** The tries that count towards a lock. */
    public const FAILURES = ['wrong_password', 'wrong_code'];

    /** What each result is called on the page and in emails, and its colour. */
    public const RESULTS = [
        'ok'             => ['Signed in', 'ok'],
        'code_sent'      => ['Password right, code sent', 'info'],
        'wrong_password' => ['Wrong password', 'bad'],
        'wrong_code'     => ['Wrong code', 'bad'],
        'no_account'     => ['No such account', 'bad'],
        'disabled'       => ['Account switched off', 'warn'],
        'wrong_door'     => ['Wrong sign-in page', 'warn'],
        'locked'         => ['Refused: locked', 'warn'],
        'lock_set'       => ['Locked', 'bad'],
        'unlocked'       => ['Unlocked', 'info'],
        'no_email'       => ['Code could not be sent', 'warn'],
    ];

    /** Settings. */
    private const ALERT_TO     = 'staff_alert_email';
    private const DIGEST_AT    = 'staff_digest_sent_at';
    private const DIGEST_UNTIL = 'staff_digest_last_id';
    private const TWO_STEP     = 'staff_2step';
    public const ALERT_TESTED  = 'staff_alert_tested_at';

    /** Recovery codes made at once, and their letters (none that read alike). */
    public const RECOVERY_COUNT = 10;
    private const RECOVERY_CHARS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    // ---- the email code (2-step) ----------------------------------------------------

    /**
     * Is a code by email asked for after the password? Off until the super
     * admin switches it on; 'staff_2step' => false in the credentials file
     * switches it off whatever the setting says, the way back in for
     * whoever holds the server when mail is broken and no recovery code is
     * left.
     */
    public static function twoStepOn(): bool
    {
        return !self::offByServer() && get_setting(self::TWO_STEP) === '1';
    }

    /**
     * 'staff_2step' => false in the credentials file. Asked through
     * defined(): a config.php from before 1.10.0 left on the server must
     * not stop every staff sign-in, the super admin's included.
     */
    public static function offByServer(): bool
    {
        return defined('STAFF_2STEP_OFF') && STAFF_2STEP_OFF;
    }

    /**
     * What stops 2-step being switched on, so nobody is shut out on the
     * day it starts: mail must work and have reached the super admin,
     * every active account needs an email, and the super admin switching
     * it on needs recovery codes.
     *
     * @return string[] empty when it may be switched on
     */
    public static function twoStepBlockers(int $superId): array
    {
        $out = [];
        if (self::offByServer()) {
            $out[] = 'The credentials file switches it off (\'staff_2step\' => false). Remove that line first.';
        }
        if (!Mailer::configured()) {
            $out[] = 'Email is not set up yet (Sign-in & email).';
        } elseif (self::mailIsFileOnly()) {
            $out[] = 'Email is only written to a file on the server, not sent (Sign-in & email). Choose SMTP there.';
        }
        if (self::alertEmail() === '' || !(int)get_setting(self::ALERT_TESTED)) {
            $out[] = 'Save your email above and send yourself a test.';
        }
        $missing = self::withoutEmail();
        if ($missing) {
            $out[] = count($missing) . ' active ' . (count($missing) === 1 ? 'account has' : 'accounts have') . ' no email for the code: '
                . implode(', ', array_map(static fn($a) => (string)$a['username'], $missing)) . '.';
        }
        if (self::recoveryLeft($superId) === 0) {
            $out[] = 'Make your recovery codes and keep them somewhere safe.';
        }
        return $out;
    }

    /** @return string|null an error, or null when done */
    public static function setTwoStep(bool $on, int $superId): ?string
    {
        if ($on && ($b = self::twoStepBlockers($superId))) {
            return 'Not yet: ' . $b[0];
        }
        set_setting(self::TWO_STEP, $on ? '1' : '0');
        return null;
    }

    /**
     * Mail kept on the server (the "file" driver, chosen on Sign-in & email
     * or the default on a development machine): nothing reaches an inbox,
     * so a test proves nothing and codes would shut everyone out.
     */
    public static function mailIsFileOnly(): bool
    {
        return Mailer::config()['driver'] === 'file';
    }

    /** Active accounts with no email to send the code to. */
    public static function withoutEmail(): array
    {
        return Db::all("SELECT id, username, display_name, role FROM admin_users
                         WHERE is_active = 1 AND (email IS NULL OR email = '') ORDER BY username");
    }

    /** "ab•••@gmail.com", so the page says where the code went without printing the address. */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($local, 0, min(2, mb_strlen($local))) . '•••@' . $domain;
    }

    /**
     * New recovery codes for a super admin; the old unused ones stop
     * working. Only a keyed hash is stored: the codes are shown once.
     *
     * @return string[] the codes, "ABCD-EFGH-JK"
     */
    public static function makeRecoveryCodes(int $userId): array
    {
        Db::run('DELETE FROM staff_recovery_codes WHERE admin_user_id = ? AND used_at IS NULL', [$userId]);
        $codes = [];
        $n = strlen(self::RECOVERY_CHARS);
        for ($i = 0; $i < self::RECOVERY_COUNT; $i++) {
            $raw = '';
            for ($j = 0; $j < 10; $j++) {
                $raw .= self::RECOVERY_CHARS[random_int(0, $n - 1)];
            }
            $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 2);
            Db::insert('staff_recovery_codes', ['admin_user_id' => $userId, 'code_hash' => self::recoveryHash($userId, $raw)]);
        }
        return $codes;
    }

    public static function recoveryLeft(int $userId): int
    {
        return (int)Db::value('SELECT COUNT(*) FROM staff_recovery_codes WHERE admin_user_id = ? AND used_at IS NULL', [$userId]);
    }

    /** True once, for an unused code of this account; spaces, dashes and case do not matter. */
    public static function useRecoveryCode(int $userId, string $code): bool
    {
        $raw = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if (strlen($raw) !== 10) {
            return false;
        }
        $id = (int)Db::value(
            'SELECT id FROM staff_recovery_codes WHERE admin_user_id = ? AND code_hash = ? AND used_at IS NULL',
            [$userId, self::recoveryHash($userId, $raw)]
        );
        // Used once only, even by two requests at the same moment.
        return $id > 0 && Db::run('UPDATE staff_recovery_codes SET used_at = NOW(), used_ip = ? WHERE id = ? AND used_at IS NULL',
            [client_ip(), $id])->rowCount() === 1;
    }

    /** Does this look like a recovery code rather than the six-digit email code? */
    public static function looksLikeRecovery(string $code): bool
    {
        return strlen(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '') === 10;
    }

    private static function recoveryHash(int $userId, string $raw): string
    {
        return hash_hmac('sha256', "staff-recovery|$userId|$raw", APP_KEY);
    }

    // ---- writing -------------------------------------------------------------------

    /**
     * One row. The IP and device are the request's own.
     *
     * @return array{id:int,new_ip:bool,ip:string,device:string,at:string}
     */
    public static function record(?int $userId, string $username, string $result, ?string $door, ?string $note = null): array
    {
        $ip = client_ip();
        $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $new = $result === 'ok' && $userId !== null && self::isNewIp($userId, $ip);
        $at = date('Y-m-d H:i:s');
        $id = Db::insert('staff_logins', [
            'admin_user_id'  => $userId,
            'username_tried' => mb_substr(trim($username), 0, 60),
            'result'         => $result,
            'door'           => $door,
            'ip_address'     => $ip,
            'user_agent'     => $ua !== '' ? $ua : null,
            'new_ip'         => $new ? 1 : 0,
            'note'           => $note !== null ? mb_substr($note, 0, 160) : null,
            'created_at'     => $at,
        ]);
        return ['id' => $id, 'new_ip' => $new, 'ip' => $ip, 'device' => self::device($ua), 'at' => $at];
    }

    /** True when the account has never signed in from this IP before. */
    public static function isNewIp(int $userId, string $ip): bool
    {
        return !Db::value(
            "SELECT 1 FROM staff_logins WHERE admin_user_id = ? AND ip_address = ? AND result = 'ok' LIMIT 1",
            [$userId, $ip]
        );
    }

    /**
     * Wrong passwords and codes since the account last signed in, was
     * locked or was unlocked, within the lock's own length: a wrong try
     * last month does not count towards today's lock.
     */
    public static function failuresSince(int $userId): int
    {
        // By id, not time: a wrong try in the same second as the sign-in
        // before it must still count.
        $since = (int)Db::value(
            "SELECT COALESCE(MAX(id), 0) FROM staff_logins
              WHERE admin_user_id = ? AND result IN ('ok', 'lock_set', 'unlocked')",
            [$userId]
        );
        $window = date('Y-m-d H:i:s', time() - self::LOCK_MINUTES * 60);
        return (int)Db::value(
            "SELECT COUNT(*) FROM staff_logins
              WHERE admin_user_id = ? AND result IN ('wrong_password', 'wrong_code')
                AND id > ? AND created_at >= ?",
            [$userId, $since, $window]
        );
    }

    /** When the account's lock ends, or 0 when it is not locked. */
    public static function lockedUntil(array $user): int
    {
        $t = !empty($user['locked_until']) ? (int)strtotime((string)$user['locked_until']) : 0;
        return $t > time() ? $t : 0;
    }

    /**
     * After a wrong try on an editor's or admin's account: lock it at the
     * fifth. Returns true when this try set the lock.
     */
    public static function lockIfDue(array $user, string $door): bool
    {
        if (($user['role'] ?? '') === ROLE_SUPER || self::failuresSince((int)$user['id']) < self::LOCK_FAILS) {
            return false;
        }
        $until = time() + self::LOCK_MINUTES * 60;
        Db::update('admin_users', ['locked_until' => date('Y-m-d H:i:s', $until)], 'id = ?', [(int)$user['id']]);
        self::record((int)$user['id'], (string)$user['username'], 'lock_set', $door,
            self::LOCK_FAILS . ' wrong tries; locked for ' . self::LOCK_MINUTES . ' minutes');
        self::lockAlert($user, 'account', $until);
        return true;
    }

    /** A super admin's sign-in has just been locked from this IP (Auth's throttle). */
    public static function ipLocked(array $user, string $door, int $until): void
    {
        self::record((int)$user['id'], (string)$user['username'], 'lock_set', $door,
            'Locked from this IP for ' . self::LOCK_MINUTES . ' minutes');
        self::lockAlert($user, 'ip', $until);
    }

    /**
     * The super admin opens a locked account at once. Also clears the
     * failed tries behind Auth's IP throttle for this username, so the
     * person can try again from where they were.
     */
    public static function unlock(int $userId, array $by): bool
    {
        $user = Db::one('SELECT id, username FROM admin_users WHERE id = ?', [$userId]);
        if (!$user) {
            return false;
        }
        Db::update('admin_users', ['locked_until' => null], 'id = ?', [$userId]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', [(string)$user['username']]);
        self::record($userId, (string)$user['username'], 'unlocked', null, 'By ' . (string)($by['name'] ?? 'the super admin'));
        return true;
    }

    // ---- emails --------------------------------------------------------------------

    public static function alertEmail(): string
    {
        return trim((string)get_setting(self::ALERT_TO));
    }

    /** @return string|null an error to show, or null when saved */
    public static function setAlertEmail(string $email): ?string
    {
        $email = mb_strtolower(trim($email));
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $email))) {
            return 'That is not an email address.';
        }
        set_setting(self::ALERT_TO, $email);
        return null;
    }

    /** Every sign-in, the super admin's own too. */
    public static function signInAlert(array $user, array $row, string $door): void
    {
        $name = (string)($user['display_name'] ?: $user['username']);
        $role = self::roleLabel((string)$user['role']);
        $subject = ($row['new_ip'] ? 'New IP: ' : '') . $name . ' (' . $role . ') signed in to ' . brand_name();
        $lines = [
            $name . ' (' . $role . ', username ' . $user['username'] . ') signed in.',
            'When: ' . self::when((string)$row['at']),
            'IP address: ' . ($row['ip'] !== '' ? $row['ip'] : 'not known'),
            'Device: ' . $row['device'],
            'Sign-in page: ' . ($door === 'super' ? 'super admin (super/login.php)' : 'staff (login.php)'),
        ];
        if ($row['new_ip']) {
            $lines[] = 'This account has not signed in from this IP address before. If this was not them, switch the account off on the Staff page and change its password.';
        }
        self::sendLater($subject, $lines, (int)$user['id'], 'slog:' . $row['id']);
    }

    /** @param string $scope 'account' (any IP) or 'ip' (a super admin, this IP only) */
    public static function lockAlert(array $user, string $scope, int $until): void
    {
        $name = (string)($user['display_name'] ?: $user['username']);
        $ip = client_ip();
        $subject = 'Locked: ' . $name . ' after ' . self::LOCK_FAILS . ' wrong tries on ' . brand_name();
        $lines = [
            $name . ' (' . self::roleLabel((string)$user['role']) . ', username ' . $user['username'] . ') was locked after ' . self::LOCK_FAILS . ' wrong passwords or codes.',
            'When: ' . self::when(date('Y-m-d H:i:s')),
            'Last try from IP: ' . ($ip !== '' ? $ip : 'not known'),
            'Device: ' . self::device((string)($_SERVER['HTTP_USER_AGENT'] ?? '')),
            $scope === 'ip'
                ? 'Sign-in from that IP is refused until ' . date('h:i A', $until) . '. Other places can still sign in.'
                : 'The account cannot sign in from anywhere until ' . date('h:i A', $until) . '. You can unlock it sooner on Staff security.',
        ];
        self::sendLater($subject, $lines, (int)$user['id'], 'slock:' . $user['id'] . ':' . $until);
    }

    /**
     * Tries with usernames that belong to no account, summed up in one
     * email at most once an hour. From cron/mail.php.
     *
     * @return int tries reported
     */
    public static function queueUnknownDigest(): int
    {
        $to = self::alertEmail();
        if ($to === '') {
            return 0;
        }
        $last = (int)get_setting(self::DIGEST_AT);
        if ($last > time() - 3600) {
            return 0;
        }
        $from = (int)get_setting(self::DIGEST_UNTIL);
        $rows = Db::all(
            "SELECT id, username_tried, ip_address, created_at FROM staff_logins
              WHERE result = 'no_account' AND id > ? ORDER BY id LIMIT 500",
            [$from]
        );
        if (!$rows) {
            return 0;
        }
        $names = [];
        foreach ($rows as $r) {
            $k = $r['username_tried'] . ' from ' . ($r['ip_address'] ?: 'unknown IP');
            $names[$k] = ($names[$k] ?? 0) + 1;
        }
        arsort($names);
        $lines = [count($rows) . ' sign-in ' . (count($rows) === 1 ? 'try' : 'tries') . ' used a username that belongs to no account, between '
            . self::when((string)$rows[0]['created_at']) . ' and ' . self::when((string)end($rows)['created_at']) . '.'];
        foreach (array_slice($names, 0, 15, true) as $k => $n) {
            $lines[] = '"' . $k . '": ' . $n . ($n === 1 ? ' try' : ' tries');
        }
        if (count($names) > 15) {
            $lines[] = 'And ' . (count($names) - 15) . ' more. The full list is on Staff security, under Unknown names.';
        }
        $lines[] = 'Nobody signed in with these. Many tries from one IP usually mean someone is guessing.';
        $button = Notify::canLink() ? ['Open Staff security', Notify::siteUrl('super/staff_logins.php?tab=unknown')] : null;
        Notify::queue($to, 'staff_alert', 'Sign-in tries with unknown usernames on ' . brand_name(), $lines, $button, 'sunknown:' . (int)end($rows)['id']);
        set_setting(self::DIGEST_AT, (string)time());
        set_setting(self::DIGEST_UNTIL, (string)end($rows)['id']);
        return count($rows);
    }

    /**
     * Sent once the page has gone to the browser. When sending fails the
     * email goes to the queue, which cron/mail.php retries.
     */
    private static function sendLater(string $subject, array $lines, int $userId, string $ref): void
    {
        $to = self::alertEmail();
        if ($to === '') {
            return;
        }
        $link = Notify::canLink() ? Notify::siteUrl('super/staff_logins.php?u=' . $userId) : null;
        $send = static function () use ($to, $subject, $lines, $link, $ref): void {
            $text = implode("\n\n", $lines) . ($link ? "\n\nStaff security: $link" : '') . "\n\n— " . brand_name();
            $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#1f2937;max-width:560px">';
            foreach ($lines as $l) {
                $html .= '<p style="margin:0 0 10px">' . e($l) . '</p>';
            }
            if ($link) {
                $html .= '<p style="margin:16px 0"><a href="' . e($link) . '" style="display:inline-block;padding:10px 16px;background:#4338ca;color:#fff;border-radius:8px;text-decoration:none">Open Staff security</a></p>';
            }
            $html .= '<p style="color:#6b7280">— ' . e(brand_name()) . '</p></div>';
            try {
                Mailer::send($to, $subject, $text, $html);
            } catch (Throwable $e) {
                error_log('Staff alert not sent, queued: ' . $e->getMessage());
                Notify::queue($to, 'staff_alert', $subject, $lines, $link ? ['Open Staff security', $link] : null, $ref);
            }
        };
        if (PHP_SAPI === 'cli') {
            $send();
            return;
        }
        register_shutdown_function(static function () use ($send): void {
            // Hand the page over first; the session goes too, or the next
            // page would wait for its lock until the mail was sent.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            try {
                $send();
            } catch (Throwable $e) {
                error_log('Staff alert failed: ' . $e->getMessage());
            }
        });
    }

    // ---- reading -------------------------------------------------------------------

    /** Every staff account with its figures, super admins first. */
    public static function accounts(): array
    {
        $rows = Db::all(
            "SELECT u.id, u.username, u.display_name, u.role, u.is_active, u.email, u.locked_until, u.created_at,
                    s.signins, s.last_ok, s.fails30, s.ips, s.total
               FROM admin_users u
               LEFT JOIN (
                    SELECT admin_user_id,
                           SUM(result = 'ok') AS signins,
                           MAX(CASE WHEN result = 'ok' THEN created_at END) AS last_ok,
                           SUM(result IN ('wrong_password', 'wrong_code') AND created_at >= NOW() - INTERVAL 30 DAY) AS fails30,
                           COUNT(DISTINCT CASE WHEN result = 'ok' THEN ip_address END) AS ips,
                           COUNT(*) AS total
                      FROM staff_logins WHERE admin_user_id IS NOT NULL GROUP BY admin_user_id
               ) s ON s.admin_user_id = u.id
              ORDER BY FIELD(u.role, 'superadmin', 'admin', 'editor'), u.is_active DESC, u.username"
        );
        foreach ($rows as &$r) {
            $r['last_ip'] = $r['last_ok'] ? (string)Db::value(
                "SELECT ip_address FROM staff_logins WHERE admin_user_id = ? AND result = 'ok' ORDER BY id DESC LIMIT 1",
                [(int)$r['id']]
            ) : '';
        }
        return $rows;
    }

    /** The last sign-in of each account, for the Admins page: [id => [at, ip]]. */
    public static function lastSignIns(): array
    {
        $out = [];
        foreach (Db::all(
            "SELECT l.admin_user_id, l.created_at, l.ip_address FROM staff_logins l
               JOIN (SELECT admin_user_id, MAX(id) AS id FROM staff_logins WHERE result = 'ok' AND admin_user_id IS NOT NULL GROUP BY admin_user_id) m
                 ON m.id = l.id"
        ) as $r) {
            $out[(int)$r['admin_user_id']] = ['at' => (string)$r['created_at'], 'ip' => (string)$r['ip_address']];
        }
        return $out;
    }

    /**
     * One page of history.
     *
     * @param int|string $who an account id, 'unknown' (usernames that are no
     *        account) or 'any' (every row; with an IP, who was tried from it)
     * @param array{result?:string,ip?:string,from?:string,to?:string} $f
     * @return array{rows:array,total:int}
     */
    public static function history(int|string $who, array $f, int $page): array
    {
        [$where, $p] = self::where($who, $f);
        $total = (int)Db::value("SELECT COUNT(*) FROM staff_logins WHERE $where", $p);
        $off = max(0, ($page - 1) * self::PER_PAGE);
        $rows = Db::all(
            "SELECT * FROM staff_logins WHERE $where ORDER BY id DESC LIMIT " . self::PER_PAGE . " OFFSET $off",
            $p
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /** Tries with usernames that belong to no account. */
    public static function unknownCount(): int
    {
        return (int)Db::value('SELECT COUNT(*) FROM staff_logins WHERE admin_user_id IS NULL');
    }

    /** For the dashboard: the last 24 hours, and who is locked now. */
    public static function lastDay(): array
    {
        $r = Db::one(
            "SELECT COALESCE(SUM(result = 'ok'), 0) AS ok,
                    COALESCE(SUM(result IN ('wrong_password', 'wrong_code', 'no_account')), 0) AS failed,
                    COUNT(DISTINCT CASE WHEN result IN ('wrong_password', 'wrong_code', 'no_account') THEN ip_address END) AS fail_ips
               FROM staff_logins WHERE created_at >= NOW() - INTERVAL 1 DAY"
        ) ?: [];
        $locked = Db::all(
            'SELECT id, username, display_name, role, locked_until FROM admin_users WHERE locked_until > NOW() ORDER BY locked_until'
        );
        return ['ok' => (int)($r['ok'] ?? 0), 'failed' => (int)($r['failed'] ?? 0), 'fail_ips' => (int)($r['fail_ips'] ?? 0), 'locked' => $locked];
    }

    /** Deletions so far, newest first. */
    public static function purges(): array
    {
        return Db::all('SELECT * FROM staff_log_purges ORDER BY id DESC LIMIT 100');
    }

    /**
     * Delete history: one account's, the unknown names', or everyone's;
     * all of it, or what is older than a day. Recorded, always.
     *
     * @param int|string $who an account id, 'unknown' or 'all'
     */
    public static function purge(int|string $who, ?string $before, array $by): int
    {
        if ($before !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $before)) {
            throw new RuntimeException('Choose a date to delete before.');
        }
        $where = ['1=1'];
        $p = [];
        if ($who === 'unknown') {
            $where[] = 'admin_user_id IS NULL';
            $scope = 'Unknown usernames';
        } elseif ($who === 'all') {
            $scope = 'Every account';
        } else {
            $user = Db::one('SELECT username FROM admin_users WHERE id = ?', [(int)$who]);
            if (!$user) {
                throw new RuntimeException('That account no longer exists.');
            }
            $where[] = 'admin_user_id = ?';
            $p[] = (int)$who;
            $scope = 'Account ' . $user['username'];
        }
        if ($before !== null) {
            $where[] = 'created_at < ?';
            $p[] = $before . ' 00:00:00';
            $scope .= ', before ' . date('d M Y', (int)strtotime($before));
        } else {
            $scope .= ', all of it';
        }
        $n = Db::run('DELETE FROM staff_logins WHERE ' . implode(' AND ', $where), $p)->rowCount();
        Db::insert('staff_log_purges', [
            'by_admin_id'  => (int)($by['id'] ?? 0) ?: null,
            'by_name'      => mb_substr((string)($by['name'] ?? 'Unknown'), 0, 120),
            'scope'        => mb_substr($scope, 0, 255),
            'rows_deleted' => $n,
            'ip_address'   => client_ip(),
        ]);
        return $n;
    }

    // ---- small helpers -------------------------------------------------------------

    /** "Chrome on Android" from a user agent; good enough to tell devices apart. */
    public static function device(?string $ua): string
    {
        $ua = (string)$ua;
        if ($ua === '') {
            return 'Not known';
        }
        $browser = match (true) {
            str_contains($ua, 'Edg/')                                   => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera')     => 'Opera',
            str_contains($ua, 'SamsungBrowser')                        => 'Samsung Internet',
            str_contains($ua, 'Firefox/')                              => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari/')                               => 'Safari',
            str_contains($ua, 'curl/')                                 => 'curl (a script)',
            default                                                    => 'Another browser',
        };
        $os = match (true) {
            str_contains($ua, 'Android')                                 => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad')     => 'iPhone or iPad',
            str_contains($ua, 'Windows')                                 => 'Windows',
            str_contains($ua, 'Mac OS')                                  => 'Mac',
            str_contains($ua, 'CrOS')                                    => 'Chromebook',
            str_contains($ua, 'Linux')                                   => 'Linux',
            default                                                      => '',
        };
        return $os !== '' ? "$browser on $os" : $browser;
    }

    public static function roleLabel(string $role): string
    {
        return match ($role) {
            ROLE_SUPER => 'Super admin',
            ROLE_ADMIN => 'Admin',
            default    => 'Editor',
        };
    }

    /** "17 Nov 2026, 09:41:07 PM IST" */
    public static function when(string $at): string
    {
        $t = (int)strtotime($at);
        return date('d M Y, h:i:s A', $t) . ' ' . date('T', $t);
    }

    /** @return array{0:string,1:array} */
    private static function where(int|string $who, array $f): array
    {
        $w = [];
        $p = [];
        if ($who === 'unknown') {
            $w[] = 'admin_user_id IS NULL';
        } elseif ($who === 'any') {
            $w[] = '1=1';
        } else {
            $w[] = 'admin_user_id = ?';
            $p[] = (int)$who;
        }
        if (!empty($f['result']) && isset(self::RESULTS[$f['result']])) {
            $w[] = 'result = ?';
            $p[] = $f['result'];
        } elseif (($f['result'] ?? '') === 'failed') {
            $w[] = "result IN ('wrong_password', 'wrong_code', 'no_account', 'locked', 'lock_set')";
        }
        if (!empty($f['ip'])) {
            $w[] = 'ip_address = ?';
            $p[] = (string)$f['ip'];
        }
        if (!empty($f['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['from'])) {
            $w[] = 'created_at >= ?';
            $p[] = $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['to'])) {
            $w[] = 'created_at <= ?';
            $p[] = $f['to'] . ' 23:59:59';
        }
        return [implode(' AND ', $w), $p];
    }
}
