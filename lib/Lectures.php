<?php

/**
 * Recorded lectures (Phase 8, migration 057, decision F2). The only reader
 * and writer of lectures. A lecture is an unlisted YouTube video (no account
 * needed) or a video on a host (lib/VideoHost.php: Bunny Stream, VdoCipher),
 * never a file on this server.
 *
 * - Staff with the part academic.lectures add one for a batch of theirs (kept
 *   to their branches) or for every institute student; a Zoom recording adds
 *   itself to its class's batch (Zoom::recordingCompleted(), once per
 *   recording, source_ref).
 * - A student watches one only while it is published, the feature is on, and
 *   it is for a batch they are in now or for every institute student
 *   (canWatch(), nowhere else). The player's address is made for each view
 *   (embed()): a Bunny link that runs out, a VdoCipher one-time code with the
 *   student's name drawn on the video. The page also lays the name over the
 *   player. None of this stops a screen recording; it makes a copy traceable.
 */

declare(strict_types=1);

final class Lectures
{
    public const PROVIDERS = ['youtube' => 'YouTube (unlisted)', 'bunny' => 'Bunny Stream', 'vdocipher' => 'VdoCipher'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lectures'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('videos');
    }

    /** The hosts a lecture may be added on now: YouTube always, a host once its keys are saved. */
    public static function providers(): array
    {
        return array_filter(self::PROVIDERS, static fn($p, $k) => $k === 'youtube' || VideoHost::configured($k), ARRAY_FILTER_USE_BOTH);
    }

    /** The video's id on its host, from what staff pasted (a link or the id). */
    public static function parseRef(string $provider, string $in): string
    {
        $in = trim($in);
        if ($provider === 'youtube') {
            if (preg_match('~^[A-Za-z0-9_-]{11}$~', $in)) {
                return $in;
            }
            if (preg_match('~(?:youtu\.be/|youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/))([A-Za-z0-9_-]{11})~', $in, $m)) {
                return $m[1];
            }
            throw new InvalidArgumentException('Paste the YouTube link of the video (set it to Unlisted on YouTube).');
        }
        if ($provider === 'bunny') {
            if (preg_match('~([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})~i', $in, $m)) {
                return strtolower($m[1]);
            }
            throw new InvalidArgumentException('Paste the Bunny Stream video id (it looks like 1a2b3c4d-....).');
        }
        if ($provider === 'vdocipher') {
            if (preg_match('~\b([0-9a-f]{32})\b~i', $in, $m)) {
                return strtolower($m[1]);
            }
            throw new InvalidArgumentException('Paste the VdoCipher video id (32 letters and digits).');
        }
        throw new InvalidArgumentException('Choose where the video is.');
    }

    /** Add a lecture. */
    public static function add(array $staff, array $in): int
    {
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 160) {
            throw new InvalidArgumentException('Give the lecture a title of up to 160 characters.');
        }
        $provider = (string)($in['provider'] ?? '');
        if (!isset(self::providers()[$provider])) {
            throw new InvalidArgumentException('Choose where the video is.');
        }
        $ref = self::parseRef($provider, (string)($in['video'] ?? ''));
        $batch = (int)($in['batch_id'] ?? 0);
        if ($batch > 0) {
            $b = Batch::find($batch);
            if (!$b || !Branch::allows($b['branch_id'] !== null ? (int)$b['branch_id'] : null)) {
                throw new InvalidArgumentException('Choose one of your batches.');
            }
        } elseif (Branch::scope() !== null) {
            throw new InvalidArgumentException('Choose one of your batches.');
        }
        $chapter = (int)($in['chapter_id'] ?? 0);
        if ($chapter > 0 && !Db::value('SELECT 1 FROM chapters WHERE id = ?', [$chapter])) {
            $chapter = 0;
        }
        return Db::insert('lectures', ['title' => $title, 'provider' => $provider, 'video_ref' => $ref, 'batch_id' => $batch ?: null,
            'chapter_id' => $chapter ?: null, 'created_by' => (int)$staff['id']]);
    }

    public static function hasSource(string $ref): bool
    {
        return (bool)Db::value('SELECT 1 FROM lectures WHERE source_ref = ?', [$ref]);
    }

    /** A Zoom recording, fetched by Bunny, as a lecture of its class's batch. */
    public static function fromRecording(array $session, string $guid, string $ref, string $title): int
    {
        return Db::insert('lectures', ['title' => mb_substr($title, 0, 160), 'provider' => 'bunny', 'video_ref' => $guid, 'batch_id' => (int)$session['batch_id'],
            'chapter_id' => $session['chapter_id'] ?? null, 'session_id' => (int)$session['id'], 'source_ref' => $ref]);
    }

    public static function find(int $id): ?array
    {
        return $id > 0 ? (Db::one('SELECT l.*, b.name AS batch_name, b.branch_id, c.name AS chapter_name FROM lectures l LEFT JOIN batches b ON b.id = l.batch_id
                                    LEFT JOIN chapters c ON c.id = l.chapter_id WHERE l.id = ?', [$id]) ?: null) : null;
    }

    /** Every lecture for the admin, kept to their branches. */
    public static function forAdmin(): array
    {
        $scope = Branch::scope();
        $where = $scope === null ? '' : ' WHERE b.branch_id IN (' . implode(',', array_map('intval', $scope)) . ')';
        return Db::all('SELECT l.*, b.name AS batch_name, c.name AS chapter_name, au.display_name AS added_by FROM lectures l
                          LEFT JOIN batches b ON b.id = l.batch_id LEFT JOIN chapters c ON c.id = l.chapter_id LEFT JOIN admin_users au ON au.id = l.created_by'
            . $where . ' ORDER BY l.created_at DESC LIMIT 500');
    }

    private static function own(int $id): array
    {
        $l = self::find($id);
        $scope = Branch::scope();
        if (!$l || ($scope !== null && !in_array((int)($l['branch_id'] ?? 0), $scope, true))) {
            throw new InvalidArgumentException('That lecture is not one you can change.');
        }
        return $l;
    }

    public static function setShown(int $id, bool $shown): void
    {
        self::own($id);
        Db::update('lectures', ['status' => $shown ? 'published' : 'hidden'], 'id = ?', [$id]);
    }

    public static function delete(int $id): void
    {
        self::own($id);
        Db::run('DELETE FROM lectures WHERE id = ?', [$id]);
    }

    /** Whether this signed-in student may watch it now. */
    public static function canWatch(array $l, int $sid): bool
    {
        if (!self::on() || $l['status'] !== 'published' || $sid <= 0) {
            return false;
        }
        if ($l['batch_id'] === null) {
            return Student::type(Db::one('SELECT * FROM students WHERE id = ?', [$sid]) ?? []) === Student::TYPE_STUDENT;
        }
        return in_array((int)$l['batch_id'], Batch::idsOf($sid), true);
    }

    /** The lectures a student may watch, newest first. */
    public static function forStudent(int $sid): array
    {
        if (!self::on() || $sid <= 0) {
            return [];
        }
        $batches = Batch::idsOf($sid) ?: [0];
        $all = Student::type(Db::one('SELECT * FROM students WHERE id = ?', [$sid]) ?? []) === Student::TYPE_STUDENT;
        return Db::all("SELECT l.*, b.name AS batch_name, c.name AS chapter_name FROM lectures l LEFT JOIN batches b ON b.id = l.batch_id
                         LEFT JOIN chapters c ON c.id = l.chapter_id
                        WHERE l.status = 'published' AND (l.batch_id IN (" . implode(',', array_map('intval', $batches)) . ')' . ($all ? ' OR l.batch_id IS NULL' : '') . ')
                        ORDER BY l.created_at DESC LIMIT 300');
    }

    /**
     * The player's address for one view by one student.
     *
     * @throws RuntimeException when the host does not answer
     */
    public static function embed(array $l, string $mark): string
    {
        return match ($l['provider']) {
            'youtube' => 'https://www.youtube-nocookie.com/embed/' . rawurlencode((string)$l['video_ref']) . '?rel=0&modestbranding=1',
            'bunny' => VideoHost::bunnyEmbed((string)$l['video_ref']),
            'vdocipher' => VideoHost::vdoPlayer((string)$l['video_ref'], $mark),
            default => throw new RuntimeException('Unknown video host.'),
        };
    }
}
