<?php

/**
 * Recorded lectures (Phase 8, migration 057, decision F2; teachers' lectures
 * and how much was watched, Phase 16, migration 081, F73-F76). The only reader
 * and writer of lectures and lecture_views. A lecture is an unlisted YouTube
 * video (no account needed) or a video on a host (lib/VideoHost.php: Bunny
 * Stream, VdoCipher), never a file on this server.
 *
 * - Staff with the part academic.lectures add one for a batch of theirs (kept
 *   to their branches) or for every student; a Zoom recording adds
 *   itself to its class's batch (Zoom::recordingCompleted(), once per
 *   recording, source_ref).
 * - A teacher adds one only for a batch they are on duty in (part
 *   teach.lectures). It waits ('pending') until an admin of its branch
 *   approves it or sends it back with a reason (review()), unless the teacher
 *   holds teach.lectures_publish. A teacher deletes only their own lecture
 *   that is not approved.
 * - A student watches one only while it is published, the feature is on, and
 *   it is for a batch they are in now, or for every student and their
 *   Feature access value "lectures" allows it (institute students yes, free
 *   users no, a paid plan only once the admin ticks it; owner's choice of
 *   4 Dec 2026) (canWatch(), nowhere else). The player's address is made for each view
 *   (embed()): a Bunny link that runs out, a VdoCipher one-time code with the
 *   student's name drawn on the video. The page also lays the name over the
 *   player. None of this stops a screen recording; it makes a copy traceable.
 * - How much was watched: the page listens to the player (YouTube's and
 *   Bunny's own message interfaces; VdoCipher has none without its script, so
 *   there only "opened" is known) and sends each ten-second piece played
 *   through (save()). Skipping ahead marks nothing, and one save takes no more
 *   pieces than the time since the last one allows at double speed. 90% of
 *   the pieces is "watched". A study aid for the student and their teachers:
 *   marking never reads it, and parents do not see it (F76).
 */

declare(strict_types=1);

final class Lectures
{
    public const PROVIDERS = ['youtube' => 'YouTube (unlisted)', 'bunny' => 'Bunny Stream', 'vdocipher' => 'VdoCipher'];
    /** Seconds in one piece of a video. */
    public const PIECE = 10;
    /** The longest video whose pieces are counted: six hours. */
    public const MAX_PIECES = 2160;
    /** Share of the pieces that counts as watched (F75). */
    public const DONE_AT = 90;
    /** The fastest playback a save may claim, so a forged save cannot mark a whole video at once. */
    public const SPEED = 2;

    private static ?bool $ready = null;
    private static ?bool $viewsReady = null;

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

    /** Migration 081: review and lecture_views. */
    public static function viewsReady(): bool
    {
        if (self::$viewsReady === null) {
            try {
                self::$viewsReady = self::ready() && (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lecture_views'");
            } catch (PDOException $e) {
                self::$viewsReady = false;
            }
        }
        return self::$viewsReady;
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

    /** Whether the page can tell how much of a video on this host was played. */
    public static function measured(string $provider): bool
    {
        return $provider === 'youtube' || $provider === 'bunny';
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

    /** Title, host and video id from a form, checked. */
    private static function fields(array $in): array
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
        $chapter = (int)($in['chapter_id'] ?? 0);
        if ($chapter > 0 && !Db::value('SELECT 1 FROM chapters WHERE id = ?', [$chapter])) {
            $chapter = 0;
        }
        return ['title' => $title, 'provider' => $provider, 'video_ref' => $ref, 'chapter_id' => $chapter ?: null];
    }

    /** Add a lecture (an admin: published at once). */
    public static function add(array $staff, array $in): int
    {
        $row = self::fields($in);
        $batch = (int)($in['batch_id'] ?? 0);
        if ($batch > 0) {
            $b = Batch::find($batch);
            if (!$b || !Branch::allows($b['branch_id'] !== null ? (int)$b['branch_id'] : null)) {
                throw new InvalidArgumentException('Choose one of your batches.');
            }
        } elseif (Branch::scope() !== null) {
            throw new InvalidArgumentException('Choose one of your batches.');
        }
        return Db::insert('lectures', $row + ['batch_id' => $batch ?: null, 'created_by' => (int)$staff['id']]);
    }

    /**
     * A teacher's lecture for a batch they are on duty in: waiting for review
     * unless they may publish without it (F73).
     */
    public static function teacherAdd(array $staff, array $in, bool $direct): int
    {
        $row = self::fields($in);
        $tid = (int)$staff['id'];
        $batch = (int)($in['batch_id'] ?? 0);
        if ($batch <= 0 || !Teacher::hasBatch($tid, $batch)) {
            throw new InvalidArgumentException('Choose one of your batches.');
        }
        $id = Db::insert('lectures', $row + ['batch_id' => $batch, 'created_by' => $tid, 'status' => $direct ? 'published' : 'pending']);
        StaffAudit::log('lecture.add', $row['title'] . ' (' . ($direct ? 'published' : 'waiting for review') . ')', ['lecture' => $id], $staff);
        return $id;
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
        return $id > 0 ? (Db::one('SELECT l.*, b.name AS batch_name, b.branch_id, c.name AS chapter_name,
                                          COALESCE(NULLIF(au.display_name, \'\'), au.username) AS added_by, au.role AS added_role
                                     FROM lectures l LEFT JOIN batches b ON b.id = l.batch_id
                                     LEFT JOIN chapters c ON c.id = l.chapter_id LEFT JOIN admin_users au ON au.id = l.created_by
                                    WHERE l.id = ?', [$id]) ?: null) : null;
    }

    /** How many opened and how many watched each lecture: columns for a list query. */
    private static function countsSql(): string
    {
        return self::viewsReady()
            ? ', (SELECT COUNT(*) FROM lecture_views v WHERE v.lecture_id = l.id) AS opened, (SELECT COUNT(*) FROM lecture_views v WHERE v.lecture_id = l.id AND v.completed_at IS NOT NULL) AS watched'
            : ', 0 AS opened, 0 AS watched';
    }

    /** Every lecture for the admin, kept to their branches; waiting ones first. */
    public static function forAdmin(): array
    {
        $scope = Branch::scope();
        $where = $scope === null ? '' : ' WHERE b.branch_id IN (' . implode(',', array_map('intval', $scope)) . ')';
        return Db::all('SELECT l.*, b.name AS batch_name, c.name AS chapter_name, COALESCE(NULLIF(au.display_name, \'\'), au.username) AS added_by, au.role AS added_role'
            . self::countsSql() . ' FROM lectures l
                          LEFT JOIN batches b ON b.id = l.batch_id LEFT JOIN chapters c ON c.id = l.chapter_id LEFT JOIN admin_users au ON au.id = l.created_by'
            . $where . " ORDER BY l.status = 'pending' DESC, l.created_at DESC LIMIT 500");
    }

    /** Lectures waiting for review in the admin's branches (the bell). */
    public static function pendingCount(): array
    {
        if (!self::viewsReady()) {
            return ['n' => 0, 'at' => null];
        }
        return Db::one("SELECT COUNT(*) AS n, MAX(l.created_at) AS at FROM lectures l LEFT JOIN batches b ON b.id = l.batch_id
                         WHERE l.status = 'pending'" . Branch::andIn('b')) ?: ['n' => 0, 'at' => null];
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

    /** One lecture an admin may open (kept to their branches), or null. */
    public static function forAdminOne(int $id): ?array
    {
        try {
            return self::own($id);
        } catch (InvalidArgumentException $e) {
            return null;
        }
    }

    public static function setShown(int $id, bool $shown): void
    {
        $l = self::own($id);
        if (!in_array($l['status'], ['published', 'hidden'], true)) {
            throw new InvalidArgumentException('Approve or send back a waiting lecture first.');
        }
        Db::update('lectures', ['status' => $shown ? 'published' : 'hidden'], 'id = ?', [$id]);
    }

    /** Approve a teacher's lecture, or send it back with what should change. */
    public static function review(int $id, bool $approve, string $note, array $staff): void
    {
        $l = self::own($id);
        if ($l['status'] !== 'pending') {
            throw new InvalidArgumentException('That lecture is not waiting for review.');
        }
        $note = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $note)), 0, 500);
        if (!$approve && mb_strlen($note) < 3) {
            throw new InvalidArgumentException('Say what should change, so the teacher can fix it.');
        }
        Db::update('lectures', ['status' => $approve ? 'published' : 'rejected', 'review_note' => $approve ? null : $note,
            'reviewed_by' => (int)($staff['id'] ?? 0) ?: null, 'reviewed_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        StaffAudit::log($approve ? 'lecture.approve' : 'lecture.reject', (string)$l['title'], $approve ? [] : ['note' => $note], $staff);
    }

    public static function delete(int $id): void
    {
        self::own($id);
        self::remove($id);
    }

    private static function remove(int $id): void
    {
        if (self::viewsReady()) {
            Db::run('DELETE FROM lecture_views WHERE lecture_id = ?', [$id]);
        }
        Db::run('DELETE FROM lectures WHERE id = ?', [$id]);
    }

    // ---- a teacher -----------------------------------------------------------------------

    /** The batches a teacher is on duty in, as "?"-free ids. */
    private static function teacherBatchIds(int $tid): array
    {
        return array_map(static fn($b) => (int)$b['id'], Batch::ofTeacher($tid)) ?: [0];
    }

    /**
     * What a teacher sees: their own lectures (any state) and the published
     * or hidden ones of the batches they are on duty in.
     */
    public static function forTeacher(int $tid): array
    {
        if (!self::viewsReady()) {
            return [];
        }
        $ids = implode(',', self::teacherBatchIds($tid));
        return Db::all('SELECT l.*, b.name AS batch_name, c.name AS chapter_name, COALESCE(NULLIF(au.display_name, \'\'), au.username) AS added_by'
            . self::countsSql() . " FROM lectures l
                          JOIN batches b ON b.id = l.batch_id LEFT JOIN chapters c ON c.id = l.chapter_id LEFT JOIN admin_users au ON au.id = l.created_by
                         WHERE l.created_by = ? OR (l.batch_id IN ($ids) AND l.status IN ('published','hidden'))
                         ORDER BY l.created_at DESC LIMIT 500", [$tid]);
    }

    /** One lecture a teacher may open, or null. */
    public static function forTeacherOne(int $id, int $tid): ?array
    {
        $l = self::find($id);
        if (!$l || $l['batch_id'] === null) {
            return null;
        }
        $mine = (int)$l['created_by'] === $tid;
        $theirs = in_array((int)$l['batch_id'], self::teacherBatchIds($tid), true) && in_array($l['status'], ['published', 'hidden'], true);
        return ($mine || $theirs) ? $l : null;
    }

    /** A teacher deletes their own lecture while it is not approved. */
    public static function deleteOwn(int $id, array $staff): void
    {
        $l = self::find($id);
        if (!$l || (int)$l['created_by'] !== (int)$staff['id'] || !in_array($l['status'], ['pending', 'rejected'], true)) {
            throw new InvalidArgumentException('You can delete only your own lectures that are not yet approved.');
        }
        self::remove($id);
        StaffAudit::log('lecture.delete', (string)$l['title'], ['lecture' => $id], $staff);
    }

    /** A teacher's lectures approved or sent back since a time (the bell). */
    public static function reviewedFor(int $tid, string $since): array
    {
        if (!self::viewsReady()) {
            return [];
        }
        return Db::all("SELECT id, title, status, review_note, reviewed_at FROM lectures
                         WHERE created_by = ? AND reviewed_at IS NOT NULL AND reviewed_at >= ? AND status IN ('published','rejected')
                         ORDER BY reviewed_at DESC LIMIT 10", [$tid, $since]);
    }

    // ---- students ------------------------------------------------------------------------

    /** Whether this signed-in student may watch it now. */
    public static function canWatch(array $l, int $sid): bool
    {
        if (!self::on() || $l['status'] !== 'published' || $sid <= 0) {
            return false;
        }
        if ($l['batch_id'] === null) {
            return Access::allows('lectures', ['id' => $sid]);
        }
        return in_array((int)$l['batch_id'], Batch::idsOf($sid), true);
    }

    /** The lectures a student may watch, newest first, with how much they watched. */
    public static function forStudent(int $sid): array
    {
        if (!self::on() || $sid <= 0) {
            return [];
        }
        $batches = Batch::idsOf($sid) ?: [0];
        $all = Access::allows('lectures', ['id' => $sid]);
        $views = self::viewsReady();
        $cols = $views ? ', v.percent AS my_percent, v.position_sec AS my_position, v.completed_at AS my_done, v.first_at AS my_opened'
                       : ', NULL AS my_percent, NULL AS my_position, NULL AS my_done, NULL AS my_opened';
        $join = $views ? ' LEFT JOIN lecture_views v ON v.lecture_id = l.id AND v.student_id = ' . $sid : '';
        return Db::all("SELECT l.*, b.name AS batch_name, c.name AS chapter_name$cols FROM lectures l LEFT JOIN batches b ON b.id = l.batch_id
                         LEFT JOIN chapters c ON c.id = l.chapter_id$join
                        WHERE l.status = 'published' AND (l.batch_id IN (" . implode(',', array_map('intval', $batches)) . ')' . ($all ? ' OR l.batch_id IS NULL' : '') . ')
                        ORDER BY l.created_at DESC LIMIT 300');
    }

    /**
     * The student's row for this lecture, made when they open it. Opening
     * moves last_at, so the first save after it counts from the opening.
     */
    public static function opened(array $l, int $sid): ?array
    {
        if (!self::viewsReady() || $sid <= 0) {
            return null;
        }
        Db::run('INSERT INTO lecture_views (lecture_id, student_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE last_at = NOW()', [(int)$l['id'], $sid]);
        return Db::one('SELECT * FROM lecture_views WHERE lecture_id = ? AND student_id = ?', [(int)$l['id'], $sid]);
    }

    /**
     * Pieces played through since the last save, where the player stands and
     * the video's length as the player reported it.
     *
     * @param int[] $pieces piece numbers (second / PIECE)
     * @return array{percent:int,seen_sec:int,done:bool,position:int}
     */
    public static function save(array $l, int $sid, array $pieces, float $position, float $duration): array
    {
        if (!self::viewsReady()) {
            throw new RuntimeException('Progress is not kept on this copy yet.');
        }
        Db::run('INSERT IGNORE INTO lecture_views (lecture_id, student_id) VALUES (?, ?)', [(int)$l['id'], $sid]);
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $v = Db::one('SELECT * FROM lecture_views WHERE lecture_id = ? AND student_id = ? FOR UPDATE', [(int)$l['id'], $sid]);
            $dur = (int)round($duration);
            if ($dur < 1 || $dur > self::MAX_PIECES * self::PIECE) {
                $dur = (int)($v['duration_sec'] ?? 0);
            }
            $total = $dur > 0 ? min(self::MAX_PIECES, (int)ceil($dur / self::PIECE)) : 0;
            $have = (string)$v['pieces'];
            if ($total > 0) {
                $have = str_pad(substr($have, 0, $total), $total, '0');
            }
            // Never more pieces than the time since the last save (or the opening) holds at double speed.
            $elapsed = max(0, time() - (int)strtotime((string)$v['last_at']));
            $allowed = (int)ceil($elapsed * self::SPEED / self::PIECE) + 1;
            $new = [];
            foreach (array_unique(array_map('intval', $pieces)) as $p) {
                if ($p >= 0 && $p < $total && $have[$p] !== '1') {
                    $new[] = $p;
                }
            }
            sort($new);
            foreach (array_slice($new, 0, $allowed) as $p) {
                $have[$p] = '1';
            }
            $ones = substr_count($have, '1');
            $percent = $total > 0 ? (int)min(100, floor(100 * $ones / $total)) : 0;
            $done = $total > 0 && $ones * 100 >= $total * self::DONE_AT;
            $seen = min($ones * self::PIECE, $dur ?: $ones * self::PIECE);
            $pos = (int)max(0, min($dur > 0 ? $dur : PHP_INT_MAX, floor($position)));
            Db::run('UPDATE lecture_views SET pieces = ?, duration_sec = ?, seen_sec = ?, percent = ?, position_sec = ?,
                            completed_at = IF(completed_at IS NULL AND ? = 1, NOW(), completed_at), last_at = NOW() WHERE id = ?',
                [$have, $dur ?: null, $seen, $percent, $pos, $done ? 1 : 0, (int)$v['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        if ($dur > 0 && empty($l['duration_sec'])) {
            Db::run('UPDATE lectures SET duration_sec = ? WHERE id = ? AND duration_sec IS NULL', [$dur, (int)$l['id']]);
        }
        return ['percent' => $percent, 'seen_sec' => $seen, 'done' => $done || !empty($v['completed_at']), 'position' => $pos];
    }

    /**
     * Who watched it, for staff: every student of the batch now (and anyone
     * who left it after opening), or for a lecture to every student, those
     * who opened it. Name and roll number only (F8).
     */
    public static function watchers(array $l): array
    {
        if (!self::viewsReady()) {
            return [];
        }
        $cols = 's.id, s.name, s.roll_no, v.percent, v.seen_sec, v.position_sec, v.completed_at, v.first_at, v.last_at';
        if ($l['batch_id'] === null) {
            return Db::all("SELECT $cols FROM lecture_views v JOIN students s ON s.id = v.student_id
                             WHERE v.lecture_id = ? AND s.deleted_at IS NULL" . Branch::andStudentIn('s.id') . ' ORDER BY s.name', [(int)$l['id']]);
        }
        return Db::all("SELECT $cols FROM students s LEFT JOIN lecture_views v ON v.student_id = s.id AND v.lecture_id = ?
                         WHERE s.deleted_at IS NULL AND (" . Batch::memberSql('s') . ' OR v.id IS NOT NULL)
                         ORDER BY v.completed_at IS NULL, v.percent IS NULL, v.percent DESC, s.name', [(int)$l['id'], (int)$l['batch_id']]);
    }

    /** For the student's data download. */
    public static function exportFor(int $sid): array
    {
        if (!self::viewsReady()) {
            return [];
        }
        return Db::all('SELECT l.title, v.percent, v.position_sec, v.completed_at, v.first_at, v.last_at FROM lecture_views v
                          JOIN lectures l ON l.id = v.lecture_id WHERE v.student_id = ? ORDER BY v.last_at DESC', [$sid]);
    }

    /** Erasing an account (MyData::erase()). */
    public static function eraseStudent(int $sid): void
    {
        if (self::viewsReady()) {
            Db::run('DELETE FROM lecture_views WHERE student_id = ?', [$sid]);
        }
    }

    /** "12:05" or "1:02:05". */
    public static function clock(int $sec): string
    {
        $sec = max(0, $sec);
        return $sec >= 3600 ? sprintf('%d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60) : sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
    }

    /** This site's own origin, which YouTube needs to answer the page's messages. */
    private static function origin(): string
    {
        $p = parse_url(public_url(''));
        return ($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? 'localhost') . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    /**
     * The player's address for one view by one person.
     *
     * @throws RuntimeException when the host does not answer
     */
    public static function embed(array $l, string $mark): string
    {
        return match ($l['provider']) {
            'youtube' => 'https://www.youtube-nocookie.com/embed/' . rawurlencode((string)$l['video_ref']) . '?rel=0&modestbranding=1&enablejsapi=1&origin=' . rawurlencode(self::origin()),
            'bunny' => VideoHost::bunnyEmbed((string)$l['video_ref']),
            'vdocipher' => VideoHost::vdoPlayer((string)$l['video_ref'], $mark),
            default => throw new RuntimeException('Unknown video host.'),
        };
    }
}
