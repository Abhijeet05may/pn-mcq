<?php

/**
 * Staff authentication for the qbank and admin areas.
 *
 * Two roles:
 *   editor — question bank only (writes questions, never sees students)
 *   admin  — everything, including results and personal details
 *
 * Passwords are hashed with password_hash(); nothing is compared in
 * plain text. Failed attempts are throttled in the database, not the
 * session, so clearing cookies does not clear the lock. Every try is
 * also kept, for the super admin, in staff_logins (StaffLogin).
 */

declare(strict_types=1);

final class Auth
{
    /** Failures allowed inside the window before the lock bites. */
    private const MAX_FAILS = 5;

    /** The same, for one IP across every username, and one username across every IP. */
    private const MAX_FAILS_IP   = 10;
    private const MAX_FAILS_NAME = 25;

    /** Both how far back failures are counted and how long the lock lasts. */
    private const LOCK_WINDOW = StaffLogin::LOCK_MINUTES * 60;

    /** Which roles may open which area. */
    private const AREA_ROLES = [
        // A teacher reaches the bank only for parts opened under Control access (default: none).
        AREA_QBANK => [ROLE_EDITOR, ROLE_ADMIN, ROLE_SUPER, ROLE_TEACHER],
        AREA_ADMIN => [ROLE_ADMIN, ROLE_SUPER],
        AREA_SUPER => [ROLE_SUPER],
        AREA_TEACHER => [ROLE_TEACHER],
    ];

    /**
     * A valid bcrypt hash of a string nobody will type, used when the
     * username does not exist. Verifying against it costs the same as
     * a real check, so response time does not reveal which usernames
     * are real. The result is discarded either way — see the guard
     * below, which fails on a missing user regardless of the verify.
     */
    private const DUMMY_HASH =
    '$2y$12$C6UzMDM.H6dfI/f/IKcEe.3Ipl/6bXWpRPvzoiFAzEbFTM2CFMuBW';

    /** Staff sign-in (login.php) and the super admin's own (super/login.php). */
    public const STAFF_ROLES = [ROLE_EDITOR, ROLE_ADMIN, ROLE_TEACHER];
    public const SUPER_ROLES = [ROLE_SUPER];

    /** Set when the password was right but the account belongs at the other sign-in page. */
    private static ?string $wrongDoor = null;

    /** How the last attempt() ended, for the page's message; see outcome(). */
    private static string $outcome = '';

    /** Seconds left on an account lock found by the last attempt(). */
    private static int $accountLockLeft = 0;

    /** Why the email code could not be sent, for the page. */
    private static string $codeError = '';

    /** The session key of a sign-in waiting for its email code. */
    private const PENDING = 'staff_pending';

    /**
     * Every try is kept in staff_logins (StaffLogin), with its IP and
     * device, never its password.
     *
     * With 2-step on (StaffLogin::twoStepOn()) a right password signs
     * nobody in: it sends a code to the account's own email and returns
     * false with outcome() 'code'; verifyCode() finishes the sign-in.
     *
     * @param string[] $allowedRoles who may sign in through the calling page.
     *        A right password for another role signs nobody in and is not
     *        counted as a failure; wrongDoor() then says which role it was.
     * @param string $recovery a super admin's recovery code, at the super
     *        admin's page only: with the right password it signs in at
     *        once, past the email code and past this IP's lock.
     */
    public static function attempt(string $username, string $password, array $allowedRoles = [ROLE_EDITOR, ROLE_ADMIN, ROLE_SUPER], string $recovery = ''): bool
    {
        $username = trim($username);
        self::$wrongDoor = null;
        self::$outcome = 'failed';
        self::$accountLockLeft = 0;
        self::$codeError = '';
        $door = in_array(ROLE_EDITOR, $allowedRoles, true) ? 'staff' : 'super';
        unset($_SESSION[self::PENDING]);

        $user = Db::one(
            'SELECT id, username, password_hash, display_name, email, role, is_active, locked_until
               FROM admin_users
              WHERE username = ?',
            [$username]
        );
        $uid = $user ? (int)$user['id'] : null;

        // A recovery code is the way in when the email code cannot come,
        // or this IP is locked. Password and code are judged together and
        // the answer is the same whichever was wrong, so it tells a guesser
        // nothing; each wrong pair still counts towards the lock.
        if ($door === 'super' && trim($recovery) !== '') {
            $verified = password_verify($password, $user['password_hash'] ?? self::DUMMY_HASH);
            if ($user && $verified && (int)$user['is_active'] === 1 && $user['role'] === ROLE_SUPER
                && StaffLogin::useRecoveryCode((int)$user['id'], $recovery)) {
                self::finish($user, $door, 'With a recovery code; ' . StaffLogin::recoveryLeft((int)$user['id']) . ' left');
                return true;
            }
            StaffLogin::record($uid, $username, $verified ? 'wrong_code' : 'wrong_password', $door, 'With a recovery code');
            $user ? self::failed($user, $door) : self::recordFailure($username);
            return false;
        }

        // Locked accounts refuse even the right password, from anywhere,
        // until the time runs out or the super admin opens them. Checked
        // first, so the message names the super admin, not a wait.
        if ($user && (int)$user['is_active'] === 1 && ($until = StaffLogin::lockedUntil($user)) > 0) {
            StaffLogin::record($uid, $username, 'locked', $door, 'Account locked until ' . date('h:i A', $until));
            self::$outcome = 'account_locked';
            self::$accountLockLeft = $until - time();
            return false;
        }
        if (self::lockSecondsLeft($username) > 0) {
            StaffLogin::record($uid, $username, 'locked', $door, 'Too many wrong tries from this IP');
            self::$outcome = 'locked';
            return false;
        }

        $verified = password_verify($password, $user['password_hash'] ?? self::DUMMY_HASH);

        if (!$user) {
            StaffLogin::record(null, $username, 'no_account', $door);
            self::recordFailure($username);
            return false;
        }
        if (!$verified) {
            StaffLogin::record($uid, $username, 'wrong_password', $door);
            self::failed($user, $door);
            return false;
        }
        if ((int)$user['is_active'] !== 1) {
            StaffLogin::record($uid, $username, 'disabled', $door);
            self::recordFailure($username);
            return false;
        }

        // Super admin and staff sign in at different pages, so the page
        // that can take the site down is not one guess away from the
        // page every editor uses.
        if (!in_array($user['role'] ?: ROLE_EDITOR, $allowedRoles, true)) {
            self::$wrongDoor = $user['role'] ?: ROLE_EDITOR;
            StaffLogin::record($uid, $username, 'wrong_door', $door);
            self::$outcome = 'wrong_door';
            return false;
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            Db::update(
                'admin_users',
                ['password_hash' => password_hash($password, PASSWORD_DEFAULT)],
                'id = ?',
                [$user['id']]
            );
        }

        if (StaffLogin::twoStepOn()) {
            self::sendCode($user, $door);
            return false;
        }

        self::finish($user, $door);
        return true;
    }

    /**
     * How the last attempt() ended: 'signed_in', 'code' (waiting for the
     * email code), 'code_error' (it could not be sent; see codeError()),
     * 'failed', 'locked' (this IP), 'account_locked' or 'wrong_door'.
     */
    public static function outcome(): string
    {
        return self::$outcome;
    }

    public static function codeError(): string
    {
        return self::$codeError;
    }

    // ---- the email code ------------------------------------------------------------

    /**
     * The password was right: send the code to the account's own email
     * and remember, in this session only, whose sign-in is waiting.
     */
    private static function sendCode(array $user, string $door): void
    {
        $email = trim((string)($user['email'] ?? ''));
        if ($email === '') {
            StaffLogin::record((int)$user['id'], (string)$user['username'], 'no_email', $door, 'The account has no email');
            self::$outcome = 'code_error';
            self::$codeError = 'This account has no email for its sign-in code. Ask the super admin to add one on the Staff page.';
            return;
        }
        try {
            // A code sent a moment ago is still good: no second email.
            if (Otp::waitSeconds('email', $email, 'staff') === 0) {
                Otp::send('email', $email, 'staff');
            }
        } catch (RuntimeException $e) {
            StaffLogin::record((int)$user['id'], (string)$user['username'], 'no_email', $door, mb_substr(error_text($e), 0, 160));
            self::$outcome = 'code_error';
            self::$codeError = error_text($e);
            return;
        }
        // A new session id before anything about the sign-in is kept in it.
        session_regenerate_id(true);
        $_SESSION[self::PENDING] = ['id' => (int)$user['id'], 'door' => $door, 'at' => time()];
        StaffLogin::record((int)$user['id'], (string)$user['username'], 'code_sent', $door, 'To ' . StaffLogin::maskEmail($email));
        self::$outcome = 'code';
    }

    /**
     * The sign-in waiting for its code at this page, or null. It lasts as
     * long as the code does.
     *
     * @return array{id:int,door:string,at:int,email:string}|null
     */
    public static function pending(string $door): ?array
    {
        $p = $_SESSION[self::PENDING] ?? null;
        if (!is_array($p) || ($p['door'] ?? '') !== $door || (int)($p['at'] ?? 0) < time() - Otp::TTL) {
            return null;
        }
        $email = (string)Db::value('SELECT email FROM admin_users WHERE id = ? AND is_active = 1', [(int)$p['id']]);
        return $email !== '' ? $p + ['email' => $email] : null;
    }

    public static function cancelPending(): void
    {
        unset($_SESSION[self::PENDING]);
    }

    /**
     * The code typed at the second step; at the super admin's page a
     * recovery code is taken there too.
     *
     * @return string 'ok', 'wrong', 'expired' (start again), 'code_locked'
     *         (too many wrong tries for this code: start again),
     *         'account_locked' or 'locked' (this IP)
     */
    public static function verifyCode(string $code, string $door): string
    {
        $p = self::pending($door);
        $user = $p ? Db::one(
            'SELECT id, username, display_name, email, role, is_active, locked_until FROM admin_users WHERE id = ? AND is_active = 1',
            [(int)$p['id']]
        ) : null;
        if (!$user) {
            self::cancelPending();
            return 'expired';
        }
        if (StaffLogin::lockedUntil($user) > 0) {
            self::cancelPending();
            return 'account_locked';
        }

        if ($door === 'super' && StaffLogin::looksLikeRecovery($code)) {
            if (StaffLogin::useRecoveryCode((int)$user['id'], $code)) {
                self::finish($user, $door, 'With a recovery code; ' . StaffLogin::recoveryLeft((int)$user['id']) . ' left');
                return 'ok';
            }
            $result = 'wrong';
        } else {
            $result = Otp::check('email', (string)$user['email'], 'staff', $code);
            if ($result === 'ok') {
                self::finish($user, $door);
                return 'ok';
            }
            if (in_array($result, ['expired', 'none'], true)) {
                self::cancelPending();
                return 'expired';
            }
        }

        // Wrong: it counts towards the lock like a wrong password.
        StaffLogin::record((int)$user['id'], (string)$user['username'], 'wrong_code', $door);
        self::failed($user, $door);
        if (self::$outcome === 'account_locked' || self::$outcome === 'locked') {
            self::cancelPending();
            return self::$outcome;
        }
        if ($result === 'locked') {
            self::cancelPending();
            return 'code_locked';
        }
        return 'wrong';
    }

    /**
     * Another code to the same address, once a minute at most.
     *
     * @throws RuntimeException with a message for the page
     */
    public static function resendCode(string $door): void
    {
        $p = self::pending($door);
        if (!$p) {
            throw new RuntimeException('That sign-in has run out. Sign in again.');
        }
        Otp::send('email', $p['email'], 'staff');
        $_SESSION[self::PENDING]['at'] = time();
        $u = Db::one('SELECT id, username FROM admin_users WHERE id = ?', [(int)$p['id']]);
        StaffLogin::record((int)$p['id'], (string)($u['username'] ?? ''), 'code_sent', $door, 'Sent again to ' . StaffLogin::maskEmail($p['email']));
    }

    /** Minutes left on the account lock that stopped the last attempt(). */
    public static function accountLockMinutes(): int
    {
        return (int)ceil(self::$accountLockLeft / 60);
    }

    public static function wrongDoor(): ?string
    {
        return self::$wrongDoor;
    }

    /** The sign-in itself, once everything asked for has been given. */
    private static function finish(array $user, string $door, ?string $note = null): void
    {
        self::cancelPending();
        session_regenerate_id(true);
        $_SESSION['staff'] = [
            'id'   => (int)$user['id'],
            'name' => $user['display_name'] ?: $user['username'],
            'role' => $user['role'] ?: ROLE_EDITOR,
        ];
        SignInNews::arm('staff');
        self::clearFailures((string)$user['username']);

        Db::update(
            'admin_users',
            ['last_login_at' => date('Y-m-d H:i:s'), 'locked_until' => null],
            'id = ?',
            [$user['id']]
        );
        $row = StaffLogin::record((int)$user['id'], (string)$user['username'], 'ok', $door, $note);
        StaffLogin::signInAlert($user, $row, $door);
        self::$outcome = 'signed_in';
    }

    /**
     * A wrong password (or code) on a real account. An editor's or
     * admin's account locks at the fifth from anywhere; a super admin is
     * locked out of this IP only, by the throttle below.
     */
    private static function failed(array $user, string $door): void
    {
        $name = (string)$user['username'];
        $wasLocked = self::lockSecondsLeft($name) > 0;
        self::recordFailure($name);
        if (StaffLogin::lockIfDue($user, $door)) {
            self::$outcome = 'account_locked';
            self::$accountLockLeft = StaffLogin::LOCK_MINUTES * 60;
            return;
        }
        if (($left = self::lockSecondsLeft($name)) > 0) {
            // Recorded and emailed once, by the try that set it.
            if (!$wasLocked && ($user['role'] ?? '') === ROLE_SUPER) {
                StaffLogin::ipLocked($user, $door, time() + $left);
            }
            self::$outcome = 'locked';
        }
    }

    /** The sign-in page for a role: the super admin has their own. */
    public static function loginPathFor(?string $role): string
    {
        return $role === ROLE_SUPER ? 'super/login.php' : 'login.php';
    }

    public static function check(): bool
    {
        return isset($_SESSION['staff']['id']);
    }

    /**
     * Set for one request while an admin works in the teacher panel (2.7.0,
     * lib/Teaching.php): user() and role() then read as a teacher, so the
     * menu, the shared pages and every teacher check behave as for one.
     * Never kept in the session; the account stays an admin's.
     */
    private static bool $asTeacher = false;

    public static function user(): ?array
    {
        $u = $_SESSION['staff'] ?? null;
        return $u !== null && self::$asTeacher ? ['role' => ROLE_TEACHER, 'as_teacher' => true] + $u : $u;
    }

    public static function role(): ?string
    {
        return self::$asTeacher ? ROLE_TEACHER : ($_SESSION['staff']['role'] ?? null);
    }

    /** The account as it really is, even in the teacher panel. */
    public static function realUser(): ?array
    {
        return $_SESSION['staff'] ?? null;
    }

    public static function realRole(): ?string
    {
        return $_SESSION['staff']['role'] ?? null;
    }

    /** Whether this request is an admin working in the teacher panel. */
    public static function teaching(): bool
    {
        return self::$asTeacher;
    }

    /**
     * Read as a teacher for the rest of this request, when the admin may
     * teach (Teaching::allowed()). For a teacher page, and for the bell
     * asked from one. Returns whether it took.
     */
    public static function teachAs(): bool
    {
        if (self::realRole() === ROLE_ADMIN && Teaching::allowed()) {
            self::$asTeacher = true;
        }
        return self::$asTeacher;
    }

    /** True for anyone who may see results: an admin or the super admin. */
    public static function isAdmin(): bool
    {
        return in_array(self::role(), [ROLE_ADMIN, ROLE_SUPER], true);
    }

    public static function isSuper(): bool
    {
        return self::role() === ROLE_SUPER;
    }

    /** True when the signed-in user may open this area. */
    public static function canAccess(string $area): bool
    {
        $role = self::role();
        return $role !== null
            && in_array($role, self::AREA_ROLES[$area] ?? [], true);
    }

    /**
     * Put this at the top of every staff page:
     *     Auth::require(AREA_QBANK);
     *
     * Sends anonymous visitors to the shared sign-in page, and sends
     * an editor who wandered into admin/ back to the question bank
     * rather than looping them through a login they already passed.
     */
    public static function require(string $area): void
    {
        if (!self::check() || !self::refresh()) {
            $_SESSION['_after_login'] = self::pathInsideApp((string)($_SERVER['REQUEST_URI'] ?? ''));
            redirect($area === AREA_SUPER ? 'super/login.php' : 'login.php');
        }

        // An admin who teaches works in the teacher panel as a teacher (2.7.0).
        if ($area === AREA_TEACHER && self::realRole() === ROLE_ADMIN && !self::teachAs()) {
            flash(Teaching::mayTeach()
                ? 'You teach no batch yet. Open a batch and press "I will teach this batch".'
                : 'Teaching batches is locked for you under Control access.', 'error');
            redirect(self::homeFor(ROLE_ADMIN));
        }

        if (!self::canAccess($area)) {
            flash($area === AREA_SUPER
                ? 'That area is for the super admin only.'
                : ($area === AREA_TEACHER ? 'That area is for teachers.' : 'That area needs an administrator account.'), 'error');
            redirect(self::homeFor(self::role()));
        }

        // Which parts of the area this editor or admin may open (migration
        // 041): one check here, so no page can forget it.
        StaffAccess::guardPage();
        // Opened at another role's address (an old link): go to this one's own.
        RoleUrl::canonicalise();
    }

    /**
     * REQUEST_URI already carries the folder the app lives in, and
     * redirect() adds it again. Stored as it arrives, the address after
     * sign-in comes out as /pn-mcq/pn-mcq/... whenever the app is not
     * at the top of the domain.
     */
    private static function pathInsideApp(string $uri): ?string
    {
        if (BASE_URL !== '' && str_starts_with($uri, BASE_URL . '/')) {
            $uri = substr($uri, strlen(BASE_URL));
        }
        $uri = ltrim($uri, '/');
        return $uri === '' ? null : $uri;
    }

    /**
     * Re-read the account on every request.
     *
     * The session carries the role from the moment of sign-in. Without
     * this, disabling an account or demoting someone to editor has no
     * effect until their session happens to expire — which is exactly
     * the wrong behaviour on the day you need to remove someone's
     * access. One indexed lookup per page is a fair price.
     *
     * @return bool false when the account has gone or been disabled
     */
    private static function refresh(): bool
    {
        $id = (int)($_SESSION['staff']['id'] ?? 0);
        if ($id === 0) {
            return false;
        }

        $row = Db::one(
            'SELECT username, display_name, role
               FROM admin_users
              WHERE id = ? AND is_active = 1',
            [$id]
        );

        if (!$row) {
            self::logout();
            return false;
        }

        $_SESSION['staff']['name'] = $row['display_name'] ?: $row['username'];
        $_SESSION['staff']['role'] = $row['role'] ?: ROLE_EDITOR;
        return true;
    }

    /** Where a given role lands after signing in. */
    public static function homeFor(?string $role): string
    {
        // An editor whose question bank is locked lands on the first part open to them.
        return StaffAccess::homeFor($role);
    }

    public static function logout(): void
    {
        unset($_SESSION['staff']);
        session_regenerate_id(true);
    }

    // ---- throttling ------------------------------------------------

    /**
     * Seconds until sign-in is allowed again, or 0 when it is allowed
     * now.
     *
     * Three counts, because one is not enough. The tight limit is on
     * the username and IP together — somebody guessing at one account
     * from one machine. A username on its own gets a much looser one:
     * at five, anybody who knew the name "admin" could keep the real
     * admin locked out from anywhere, for as long as they liked. The
     * IP on its own sits in between, for one machine working through
     * several accounts.
     *
     * A super admin's username is never locked on its own, from every IP:
     * that would let anyone keep the owner out. Editors and admins have
     * the account lock as well (StaffLogin), which the super admin opens.
     */
    public static function lockSecondsLeft(string $username): int
    {
        $name = trim($username);
        $ip   = client_ip();
        $nameLimit = Db::value('SELECT 1 FROM admin_users WHERE username = ? AND role = ?', [$name, ROLE_SUPER])
            ? PHP_INT_MAX : self::MAX_FAILS_NAME;

        $row = Db::one(
            'SELECT COALESCE(SUM(username = ? AND ip_address = ?), 0) AS pair_fails,
                    COALESCE(SUM(username = ?), 0)   AS name_fails,
                    COALESCE(SUM(ip_address = ?), 0) AS ip_fails,
                    MAX(attempted_at) AS last_attempt
               FROM login_attempts
              WHERE (username = ? OR ip_address = ?)
                AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)',
            [$name, $ip, $name, $ip, $name, $ip, self::LOCK_WINDOW]
        );

        $locked = (int)($row['pair_fails'] ?? 0) >= self::MAX_FAILS
            || (int)($row['ip_fails'] ?? 0)   >= self::MAX_FAILS_IP
            || (int)($row['name_fails'] ?? 0) >= $nameLimit;

        if (!$locked) {
            return 0;
        }

        $last = strtotime((string)$row['last_attempt']);
        return $last ? max(0, ($last + self::LOCK_WINDOW) - time()) : 0;
    }

    private static function recordFailure(string $username): void
    {
        Db::insert('login_attempts', [
            'username'   => $username,
            'ip_address' => client_ip(),
        ]);

        // Rows older than the window can never affect a decision, so
        // clear them occasionally rather than running a scheduled job
        // this app has no way to schedule.
        if (random_int(1, 50) === 1) {
            Db::run(
                'DELETE FROM login_attempts
                  WHERE attempted_at < DATE_SUB(NOW(), INTERVAL ? SECOND)',
                [self::LOCK_WINDOW * 4]
            );
        }
    }

    /**
     * Clear this username's failures after a correct password.
     *
     * The IP's other failures stay: someone guessing their way through
     * several accounts should not be able to reset the count by
     * signing in successfully to one of them.
     */
    private static function clearFailures(string $username): void
    {
        Db::run('DELETE FROM login_attempts WHERE username = ?', [trim($username)]);
    }
}
