<?php

/**
 * Answering a student's doubt, from the admin's Doubts page or a teacher's
 * (Phase 1.2, migration 044). One writer, so the answerer is always kept
 * by account and the student is told the same way.
 *
 * Who answered is for staff: the admin's page shows it and counts it;
 * the student sees "Teacher" and the email names nobody.
 */

declare(strict_types=1);

final class Doubts
{
    /** Save a reply and tell the student. Returns true when an email was queued. */
    public static function answer(int $doubtId, string $reply, array $staff): bool
    {
        $reply = trim($reply);
        if ($reply === '') {
            throw new InvalidArgumentException('Write a reply first.');
        }
        $row = [
            'reply'      => mb_substr($reply, 0, 4000),
            'status'     => 'answered',
            'replied_by' => mb_substr((string)($staff['name'] ?? 'Staff'), 0, 120),
            'replied_at' => date('Y-m-d H:i:s'),
        ];
        if (self::hasAnswererColumn()) {
            $row['replied_by_id'] = isset($staff['id']) ? (int)$staff['id'] : null;
        }
        Db::update('doubts', $row, 'id = ?', [$doubtId]);
        return Notify::doubtAnswered($doubtId);
    }

    /**
     * Who answered how many in the last $days days, and how fast (hours
     * from asking to the reply), most first. For the admin only.
     */
    public static function byAnswerer(int $days = 30): array
    {
        if (!self::hasAnswererColumn()) {
            return [];
        }
        return Db::all(
            "SELECT u.id, COALESCE(NULLIF(u.display_name, ''), u.username) AS name, u.role,
                    COUNT(*) AS answered,
                    AVG(TIMESTAMPDIFF(MINUTE, d.created_at, d.replied_at)) / 60 AS avg_hours
               FROM doubts d JOIN admin_users u ON u.id = d.replied_by_id
              WHERE d.replied_at >= NOW() - INTERVAL " . max(1, min(366, $days)) . " DAY
              GROUP BY u.id, name, u.role
              ORDER BY answered DESC, name",
        );
    }

    /** The name of who answered: the account's name now, else the text kept before migration 044. */
    public static function answererName(array $doubt): string
    {
        if (!empty($doubt['replied_by_id'])) {
            $n = Db::value("SELECT COALESCE(NULLIF(display_name, ''), username) FROM admin_users WHERE id = ?", [(int)$doubt['replied_by_id']]);
            if ($n) {
                return (string)$n;
            }
        }
        return (string)($doubt['replied_by'] ?: 'Staff');
    }

    private static ?bool $col = null;

    private static function hasAnswererColumn(): bool
    {
        if (self::$col === null) {
            try {
                self::$col = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'doubts' AND COLUMN_NAME = 'replied_by_id'");
            } catch (PDOException $e) {
                self::$col = false;
            }
        }
        return self::$col;
    }
}
