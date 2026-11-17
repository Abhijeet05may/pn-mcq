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
        AREA_QBANK => [ROLE_EDITOR, ROLE_ADMIN, ROLE_SUPER],
        AREA_ADMIN => [ROLE_ADMIN, ROLE_SUPER],
        AREA_SUPER => [ROLE_SUPER],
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
    public const STAFF_ROLES = [ROLE_EDITOR, ROLE_ADMIN];
    public const SUPER_ROLES = [ROLE_SUPER];

    /** Set when the password was right but the account belongs at the other sign-in page. */
    private static ?string $wrongDoor = null;

    /** How the last attempt() ended, for the page's message; see outcome(). */
    private static string $outcome = '';

    /** Seconds left on an account lock found by the last attempt(). */
    private static int $accountLockLeft = 0;

    /**
     * Every try is kept in staff_logins (StaffLogin), with its IP and
     * device, never its password.
     *
     * @param string[] $allowedRoles who may sign in through the calling page.
     *        A right password for another role signs nobody in and is not
     *        counted as a failure; wrongDoor() then says which role it was.
     */
    public static function attempt(string $username, string $password, array $allowedRoles = [ROLE_EDITOR, ROLE_ADMIN, ROLE_SUPER]): bool
    {
        $username = trim($username);
        self::$wrongDoor = null;
        self::$outcome = 'failed';
        self::$accountLockLeft = 0;
        $door = in_array(ROLE_EDITOR, $allowedRoles, true) ? 'staff' : 'super';

        $user = Db::one(
            'SELECT id, username, password_hash, display_name, email, role, is_active, locked_until
               FROM admin_users
              WHERE username = ?',
            [$username]
        );
        $uid = $user ? (int)$user['id'] : null;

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

        self::finish($user, $door);
        return true;
    }

    /**
     * How the last attempt() ended: 'signed_in', 'failed', 'locked' (this
     * IP), 'account_locked' or 'wrong_door'.
     */
    public static function outcome(): string
    {
        return self::$outcome;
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
    private static function finish(array $user, string $door): void
    {
        session_regenerate_id(true);
        $_SESSION['staff'] = [
            'id'   => (int)$user['id'],
            'name' => $user['display_name'] ?: $user['username'],
            'role' => $user['role'] ?: ROLE_EDITOR,
        ];
        self::clearFailures((string)$user['username']);

        Db::update(
            'admin_users',
            ['last_login_at' => date('Y-m-d H:i:s'), 'locked_until' => null],
            'id = ?',
            [$user['id']]
        );
        $row = StaffLogin::record((int)$user['id'], (string)$user['username'], 'ok', $door);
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
        self::recordFailure((string)$user['username']);
        if (StaffLogin::lockIfDue($user, $door)) {
            self::$outcome = 'account_locked';
            self::$accountLockLeft = StaffLogin::LOCK_MINUTES * 60;
            return;
        }
        if (($user['role'] ?? '') === ROLE_SUPER && ($left = self::lockSecondsLeft((string)$user['username'])) > 0) {
            StaffLogin::ipLocked($user, $door, time() + $left);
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

    public static function user(): ?array
    {
        return $_SESSION['staff'] ?? null;
    }

    public static function role(): ?string
    {
        return $_SESSION['staff']['role'] ?? null;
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

        if (!self::canAccess($area)) {
            flash($area === AREA_SUPER
                ? 'That area is for the super admin only.'
                : 'That area needs an administrator account.', 'error');
            redirect(self::homeFor(self::role()));
        }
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
        return match ($role) {
            ROLE_SUPER => 'super/index.php',
            ROLE_ADMIN => 'admin/dashboard.php',
            default    => 'qbank/questions.php',
        };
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
