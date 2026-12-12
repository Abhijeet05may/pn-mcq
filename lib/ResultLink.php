<?php

/**
 * A guest's link back to a finished paper (migration 022, owner's
 * request: it lasts until the guest deletes it).
 *
 * The link alone opens nothing: the visitor types the name and the email
 * or mobile on the paper, as a guest identifies themselves anywhere else
 * on the site. A match brings back that guest's sitting (the same session
 * details the guest form made) and shows the result page as it was. Five
 * wrong answers lock the link for half an hour.
 *
 * Only for a guest who gave an email or a mobile: with a name alone there
 * is nothing to check against. Never for an account (its results are on
 * its dashboard) or while the institute hides results.
 */

declare(strict_types=1);

final class ResultLink
{
    public const MAX_FAILS = 5;
    public const LOCK_MINUTES = 30;

    /**
     * The paper's link, made the first time it is asked for; the email
     * with it is queued once. Null when this paper gets none.
     */
    public static function ensure(array $attempt): ?string
    {
        if (!empty($attempt['student_id']) || $attempt['status'] === 'in_progress'
            || get_setting('show_result_to_student') !== '1'
            || (trim((string)$attempt['email']) === '' && strlen(self::digits((string)$attempt['phone'])) < 10)) {
            return null;
        }
        $row = Db::one('SELECT * FROM result_links WHERE attempt_id = ?', [(int)$attempt['id']]);
        if ($row) {
            if ($row['revoked_at'] !== null) {
                return null;
            }
            $token = Secret::decrypt((string)$row['token_enc']);
            return $token ? self::url($token) : null;
        }
        $token = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        Db::run('INSERT IGNORE INTO result_links (attempt_id, token_hash, token_enc) VALUES (?, ?, ?)',
            [(int)$attempt['id'], hash('sha256', $token), Secret::encrypt($token)]);
        $url = self::url($token);
        if (trim((string)$attempt['email']) !== '') {
            Notify::queue((string)$attempt['email'], 'result_link', 'Your result: ' . Attempt::title($attempt), [
                'Hello ' . $attempt['student_name'] . ',',
                'Your test "' . Attempt::title($attempt) . '" is marked. ' . Attempt::scoreLine($attempt),
                'Open your result, with every answer and its solution, from this link at any time:',
                'To open it, type the name and the email or mobile number you used on the test. Keep this email: anyone with the link still needs those details.',
            ], ['Open my result', $url], 'result:' . (int)$attempt['id']);
        }
        return $url;
    }

    public static function url(string $token): string
    {
        return Notify::siteUrl('r.php?t=' . rawurlencode($token));
    }

    /** The live link row for a token, with its paper, or null. */
    public static function find(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token)) {
            return null;
        }
        return Db::one(
            'SELECT l.*, a.student_name, a.phone, a.email, a.email_verified, a.phone_verified, a.consent_id, a.student_id, a.status
               FROM result_links l JOIN quiz_attempts a ON a.id = l.attempt_id
              WHERE l.token_hash = ? AND l.revoked_at IS NULL',
            [hash('sha256', $token)]
        );
    }

    public static function lockedMinutes(array $link): int
    {
        $until = $link['locked_until'] ? strtotime((string)$link['locked_until']) : 0;
        return $until > time() ? (int)ceil(($until - time()) / 60) : 0;
    }

    /**
     * Do the name and the email or mobile match the paper? A wrong pair
     * counts towards the lock.
     *
     * @return string|null "email" or "phone" for the detail that matched, null for no match
     */
    public static function check(array $link, string $name, string $contact): ?string
    {
        if (self::lockedMinutes($link) > 0) {
            return null;
        }
        $norm = static fn(string $s): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s) ?? ''));
        $contact = trim($contact);
        $by = null;
        if ($norm($name) !== '' && $norm($name) === $norm((string)$link['student_name'])) {
            if (str_contains($contact, '@')) {
                $by = mb_strtolower($contact) === mb_strtolower(trim((string)$link['email'])) && trim((string)$link['email']) !== '' ? 'email' : null;
            } else {
                $mine = self::digits((string)$link['phone']);
                $by = strlen($mine) >= 10 && substr(self::digits($contact), -10) === substr($mine, -10) ? 'phone' : null;
            }
        }
        if ($by === null) {
            $fails = (int)$link['fail_count'] + 1;
            Db::run('UPDATE result_links SET fail_count = ?, locked_until = ? WHERE id = ?', [
                $fails >= self::MAX_FAILS ? 0 : $fails,
                $fails >= self::MAX_FAILS ? date('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60) : null,
                (int)$link['id'],
            ]);
            return null;
        }
        Db::run('UPDATE result_links SET fail_count = 0, locked_until = NULL, open_count = open_count + 1, last_opened_at = NOW() WHERE id = ?', [(int)$link['id']]);
        return $by;
    }

    /**
     * The guest's sitting as the guest form left it, so the result page
     * opens for them. The email counts as confirmed when it is what they
     * typed: the link went to that inbox.
     */
    public static function restore(array $link, string $by): void
    {
        session_regenerate_id(true);
        $_SESSION['student'] = [
            'name'           => (string)$link['student_name'],
            'phone'          => (string)($link['phone'] ?? ''),
            'email'          => (string)($link['email'] ?? ''),
            'email_verified' => !empty($link['email_verified']) || $by === 'email',
            'consent_id'     => $link['consent_id'] !== null ? (int)$link['consent_id'] : null,
            // Lets Student::requireStudent() open this result with guests closed.
            'from_link'      => (int)$link['attempt_id'],
        ];
        $_SESSION['attempt_id'] = (int)$link['attempt_id'];
    }

    /**
     * The guest deletes their own details, from their result page: every
     * paper with the same phone (or email, or name) loses who sat it, as
     * Guest::forget() does for staff, and every link of theirs dies.
     *
     * @return int papers changed
     */
    public static function forgetGuest(array $student): int
    {
        $phone = substr(self::digits((string)($student['phone'] ?? '')), -10);
        $email = mb_strtolower(trim((string)($student['email'] ?? '')));
        $key = strlen($phone) === 10 ? 'p:' . $phone : ($email !== '' ? 'e:' . $email : 'n:' . mb_strtolower(trim((string)$student['name'])));
        // Guest::forget() also ends their links.
        if ($email !== '') {
            Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$email]);
        }
        return Guest::forget($key);
    }

    private static function digits(string $s): string
    {
        return preg_replace('/\D+/', '', $s) ?? '';
    }
}
