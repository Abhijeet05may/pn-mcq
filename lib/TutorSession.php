<?php
/**
 * A teacher user's signed-in devices and sign-in history (migration 094,
 * 1.81.0; owner's request: track the IP of each sign-in, show it, and no more
 * than two devices at once). The only reader and writer of tutor_sessions and
 * tutor_logins.
 *
 * - A device is a session: a SHA-256 of the session id, never the id, with
 *   the sign-in IP (`client_ip()`), the IP last seen and the way in.
 * - At most `limit()` devices (setting tutor_devices, default 2). Past it,
 *   Tutor::signIn() signs nothing out by itself: the teacher chooses which
 *   device goes (tutor/devices_choose.php). A device unseen for IDLE_DAYS
 *   frees its place.
 * - Every page asks `still()`: a browser whose device was signed out
 *   elsewhere is signed out there too.
 * - Sign-ins are kept for Privacy::LOGIN_RECORD_DAYS (Retention); both
 *   tables go with the account (foreign keys).
 */
final class TutorSession
{
    public const DEFAULT_LIMIT = 2;
    public const IDLE_DAYS = 30;
    /** How long a sign-in waits on the device page before it must start again. */
    public const PICK_SECONDS = 600;
    /** last_seen_at and last_ip are written at most this often, not on every page. */
    private const TOUCH_SECONDS = 300;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tutor_sessions'");
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Devices a teacher may be signed in on at once (super admin, Tutors > The usual limits). */
    public static function limit(): int
    {
        $v = get_setting('tutor_devices');
        return $v === null || $v === '' ? self::DEFAULT_LIMIT : max(1, min(10, (int)$v));
    }

    private static function hash(): string
    {
        return hash('sha256', (string)session_id());
    }

    private static function pruneIdle(int $tutorId): void
    {
        Db::run('DELETE FROM tutor_sessions WHERE tutor_id = ? AND last_seen_at < NOW() - INTERVAL ' . self::IDLE_DAYS . ' DAY', [$tutorId]);
    }

    /** Would signing in here go past the limit? This browser, already listed, never does. */
    public static function full(int $tutorId): bool
    {
        if (!self::ready()) {
            return false;
        }
        self::pruneIdle($tutorId);
        if (Db::value('SELECT 1 FROM tutor_sessions WHERE tutor_id = ? AND session_hash = ?', [$tutorId, self::hash()])) {
            return false;
        }
        return (int)Db::value('SELECT COUNT(*) FROM tutor_sessions WHERE tutor_id = ?', [$tutorId]) >= self::limit();
    }

    /**
     * Note this sign-in: the device (this session) and a line of history, with
     * the IP, the browser and the way in ('code', 'google', 'signup').
     */
    public static function record(int $tutorId, string $method): void
    {
        if (!self::ready()) {
            return;
        }
        $ip = client_ip() ?: null;
        $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160);
        $method = mb_substr($method, 0, 12);
        try {
            Db::run('INSERT INTO tutor_sessions (tutor_id, session_hash, device, ip_address, last_ip, method) VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE tutor_id = VALUES(tutor_id), device = VALUES(device), ip_address = VALUES(ip_address),
                                             last_ip = VALUES(last_ip), method = VALUES(method), created_at = NOW(), last_seen_at = NOW()',
                [$tutorId, self::hash(), $ua, $ip, $ip, $method]);
            Db::insert('tutor_logins', ['tutor_id' => $tutorId, 'ip_address' => $ip, 'device' => $ua, 'method' => $method]);
        } catch (Throwable $e) {
            error_log('TutorSession::record: ' . $e->getMessage());
        }
    }

    /**
     * Is this browser still one of their devices? A device signed out from
     * another one, or by the super admin, is not. Only a browser that signed
     * in before 094 ($known false: its session carries no device mark) is
     * taken on as a device rather than signed out, and only while the
     * account has room.
     */
    public static function still(int $tutorId, bool $known = true): bool
    {
        if (!self::ready()) {
            return true;
        }
        try {
            $row = Db::one('SELECT id, last_seen_at, last_ip FROM tutor_sessions WHERE session_hash = ? AND tutor_id = ?', [self::hash(), $tutorId]);
            if (!$row) {
                if (!$known && !self::full($tutorId)) {
                    self::record($tutorId, 'before');
                    return true;
                }
                return false;
            }
            $ip = client_ip() ?: null;
            if (time() - (int)strtotime((string)$row['last_seen_at']) > self::TOUCH_SECONDS || ($ip !== null && $ip !== $row['last_ip'])) {
                Db::run('UPDATE tutor_sessions SET last_seen_at = NOW(), last_ip = ? WHERE id = ?', [$ip, (int)$row['id']]);
            }
        } catch (Throwable $e) {
            error_log('TutorSession::still: ' . $e->getMessage());
        }
        return true;
    }

    /**
     * Their devices, newest sign-in first, each with a readable name and
     * whether it is the browser asking.
     */
    public static function devices(int $tutorId): array
    {
        if (!self::ready()) {
            return [];
        }
        self::pruneIdle($tutorId);
        $mine = self::hash();
        $rows = Db::all('SELECT id, device, ip_address, last_ip, method, created_at, last_seen_at, session_hash
                           FROM tutor_sessions WHERE tutor_id = ? ORDER BY created_at DESC, id DESC', [$tutorId]);
        foreach ($rows as &$r) {
            $r['label'] = Access::deviceLabel((string)$r['device']);
            $r['this'] = hash_equals((string)$r['session_hash'], $mine);
            unset($r['session_hash']);
        }
        unset($r);
        return $rows;
    }

    /** Sign one of their devices out (never another teacher's). True when it was there. */
    public static function signOutDevice(int $tutorId, int $rowId): bool
    {
        return self::ready() && Db::run('DELETE FROM tutor_sessions WHERE id = ? AND tutor_id = ?', [$rowId, $tutorId])->rowCount() > 0;
    }

    /** Sign every device out but this browser. Returns how many. */
    public static function signOutOthers(int $tutorId): int
    {
        return self::ready() ? Db::run('DELETE FROM tutor_sessions WHERE tutor_id = ? AND session_hash <> ?', [$tutorId, self::hash()])->rowCount() : 0;
    }

    /** Sign every device out (the super admin's button). Returns how many. */
    public static function signOutAll(int $tutorId): int
    {
        return self::ready() ? Db::run('DELETE FROM tutor_sessions WHERE tutor_id = ?', [$tutorId])->rowCount() : 0;
    }

    /** This browser signs out: its device is no longer listed. */
    public static function forget(): void
    {
        if (self::ready()) {
            try {
                Db::run('DELETE FROM tutor_sessions WHERE session_hash = ?', [self::hash()]);
            } catch (Throwable $e) {
                error_log('TutorSession::forget: ' . $e->getMessage());
            }
        }
    }

    /** The latest sign-ins, newest first, with a readable device name. */
    public static function history(int $tutorId, int $limit = 20): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = Db::all('SELECT ip_address, device, method, created_at FROM tutor_logins WHERE tutor_id = ? ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)), [$tutorId]);
        foreach ($rows as &$r) {
            $r['label'] = Access::deviceLabel((string)$r['device']);
        }
        unset($r);
        return $rows;
    }

    /** How a teacher signed in, in words. */
    public static function methodLabel(?string $m): string
    {
        return match ((string)$m) {
            'code' => 'Email code',
            'google' => 'Google',
            'signup' => 'New account',
            'before' => 'Signed in before devices were kept',
            default => (string)$m,
        };
    }

    /** For the data download: their sign-ins and devices, without session hashes. */
    public static function export(int $tutorId): array
    {
        if (!self::ready()) {
            return [];
        }
        return [
            'devices' => array_map(static fn($r) => array_diff_key($r, ['id' => 1, 'this' => 1]), self::devices($tutorId)),
            'sign_ins' => Db::all('SELECT ip_address, device, method, created_at FROM tutor_logins WHERE tutor_id = ? ORDER BY id', [$tutorId]),
        ];
    }

    /** From Retention: sign-ins past Privacy::LOGIN_RECORD_DAYS. */
    public static function purgeOld(): int
    {
        return self::ready() ? Db::run('DELETE FROM tutor_logins WHERE created_at < NOW() - INTERVAL ' . (int)Privacy::LOGIN_RECORD_DAYS . ' DAY')->rowCount() : 0;
    }
}
