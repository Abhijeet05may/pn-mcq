<?php

/**
 * Answering a student's doubt, from the admin's Doubts page or a teacher's
 * (Phase 1.2, migration 044). One writer, so the answerer is always kept
 * by account and the student is told the same way.
 *
 * Who answered is for staff: the admin's page shows it and counts it;
 * the student sees "Teacher" and the email names nobody.
 *
 * Since migration 067 (decisions F43, F44): a doubt may carry up to
 * MAX_FILES photos or PDFs, and so may the reply, with a video link
 * (http(s) only; no video is stored here). A batch's institute student may
 * also ask about a subject (and a chapter) with no test question. Files
 * live in uploads/doubts/ (deny-all) and are read only through the
 * doubt_file.php pages of student/, teacher/ and admin/, each after its
 * own check. They are the student's personal data: in their download,
 * deleted with their account (eraseStudent()).
 */

declare(strict_types=1);

final class Doubts
{
    public const DIR = 'doubts';
    public const MAX_FILES = 3;
    public const TYPES = ['pdf', 'jpg', 'png', 'webp'];

    /**
     * Save a reply and tell the student. Returns true when an email was
     * queued. $files (upload arrays) replace the reply's earlier files;
     * none sent keeps them. $link: a video or page to watch, http(s).
     */
    public static function answer(int $doubtId, string $reply, array $staff, array $files = [], ?string $link = null): bool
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
        $old = [];
        if (self::filesReady()) {
            if ($link !== null) {
                $row['reply_link'] = self::link($link);
            }
            $stored = self::storeAll($files);
            if ($stored) {
                $old = self::files((string)Db::value('SELECT reply_files FROM doubts WHERE id = ?', [$doubtId]));
                $row['reply_files'] = json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
        Db::update('doubts', $row, 'id = ?', [$doubtId]);
        foreach ($old as $f) {
            Homework::remove($f['path'], self::DIR);
        }
        return Notify::doubtAnswered($doubtId);
    }

    private static ?bool $filesReady = null;

    /** Whether migration 067 (files, a subject instead of a question) has run. */
    public static function filesReady(): bool
    {
        if (self::$filesReady === null) {
            try {
                self::$filesReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'doubts' AND COLUMN_NAME = 'reply_files'");
            } catch (PDOException $e) {
                self::$filesReady = false;
            }
        }
        return self::$filesReady;
    }

    /**
     * A student's doubt: about a question they met ($in question_id,
     * attempt_id, checked by the page with Notebook::hasMet()), or, for a
     * student in a batch, about a subject (subject_id, chapter_id: F43).
     * $files: up to MAX_FILES photos or PDFs. Returns the doubt's id.
     */
    public static function ask(int $sid, array $in, array $files = []): int
    {
        $body = trim((string)($in['body'] ?? ''));
        if (mb_strlen($body) < 5) {
            throw new InvalidArgumentException('Write your doubt in a few words, so the teacher knows what to explain.');
        }
        $row = ['student_id' => $sid, 'body' => mb_substr($body, 0, 2000), 'ai_reply' => $in['ai_reply'] ?? null];
        $qid = (int)($in['question_id'] ?? 0);
        if ($qid > 0) {
            $row['question_id'] = $qid;
            $row['attempt_id'] = !empty($in['attempt_id']) ? (int)$in['attempt_id'] : null;
        } else {
            if (!self::filesReady()) {
                throw new InvalidArgumentException('That question cannot be asked about from here.');
            }
            if (!self::mayAskGeneral($sid)) {
                throw new InvalidArgumentException('Doubts without a test question are for the students of a batch.');
            }
            $subject = (int)($in['subject_id'] ?? 0);
            if (!in_array($subject, array_map('intval', array_column(self::subjectsFor($sid), 'id')), true)) {
                throw new InvalidArgumentException('Choose the subject of your doubt.');
            }
            $chapter = (int)($in['chapter_id'] ?? 0);
            if ($chapter > 0 && !Db::value('SELECT 1 FROM chapters WHERE id = ? AND subject_id = ? AND is_visible = 1', [$chapter, $subject])) {
                $chapter = 0;
            }
            $row += ['question_id' => null, 'subject_id' => $subject, 'chapter_id' => $chapter ?: null];
        }
        $files = array_values(array_filter($files, static fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
        if ($files && !self::filesReady()) {
            throw new InvalidArgumentException('Pictures with a doubt need the database update (migration 067).');
        }
        $stored = self::storeAll($files);
        if ($stored) {
            $row['files'] = json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        try {
            return Db::insert('doubts', $row);
        } catch (Throwable $e) {
            foreach ($stored as $f) {
                Homework::remove($f['path'], self::DIR);
            }
            throw $e;
        }
    }

    /** Whether the student may ask without a test question: an account in a batch now (F43). */
    public static function mayAskGeneral(int $sid): bool
    {
        return self::filesReady() && Batch::idsOf($sid) !== [];
    }

    /** The subjects a student may ask about: their batches' courses' subjects, else every subject. */
    public static function subjectsFor(int $sid): array
    {
        $ids = Batch::idsOf($sid);
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $rows = Db::all("SELECT DISTINCT sj.id, sj.name FROM batches b JOIN courses co ON co.name = b.category
                           JOIN course_subjects cs ON cs.course_id = co.id JOIN subjects sj ON sj.id = cs.subject_id
                          WHERE b.id IN ($in) ORDER BY sj.name");
        return $rows ?: Db::all('SELECT id, name FROM subjects ORDER BY name');
    }

    /** Visible chapters of those subjects, by subject, for the optional chapter. */
    public static function chaptersFor(int $sid): array
    {
        $subjects = array_map('intval', array_column(self::subjectsFor($sid), 'id'));
        if (!$subjects) {
            return [];
        }
        $cats = array_values(array_filter(array_column(Db::all('SELECT DISTINCT b.category FROM batches b WHERE b.id IN (' . implode(',', array_map('intval', Batch::idsOf($sid))) . ')'), 'category')));
        $sql = 'SELECT c.id, c.name, c.subject_id FROM chapters c WHERE c.is_visible = 1 AND c.subject_id IN (' . implode(',', $subjects) . ')';
        $args = [];
        if ($cats) {
            $sql .= ' AND c.category IN (' . implode(',', array_fill(0, count($cats), '?')) . ')';
            $args = $cats;
        }
        return Db::all($sql . ' ORDER BY c.name LIMIT 400', $args);
    }

    /** The student marks their own doubt clear: closed, with when. */
    public static function resolve(int $sid, int $id): void
    {
        $set = self::filesReady() ? ", resolved_at = NOW()" : '';
        if (Db::run("UPDATE doubts SET status = 'closed'$set WHERE id = ? AND student_id = ? AND status <> 'closed'", [$id, $sid])->rowCount() !== 1) {
            throw new InvalidArgumentException('That doubt is already closed.');
        }
    }

    /** One file of a doubt: $which 'ask' (the student's) or 'reply' (the teacher's), the $i-th. */
    public static function file(array $doubt, string $which, int $i): ?array
    {
        $list = self::files((string)($which === 'reply' ? ($doubt['reply_files'] ?? '') : ($doubt['files'] ?? '')));
        return $list[$i] ?? null;
    }

    /** @return list<array{path:string,name:string,ext:string}> */
    public static function files(?string $json): array
    {
        return Homework::files($json);
    }

    /** Send one doubt file; the caller has checked who is asking. */
    public static function send(array $f, bool $inline): void
    {
        Homework::send($f['path'], $f['name'], $f['ext'], $inline, self::DIR);
    }

    /** What a doubt is about, in words: the subject and chapter of a doubt without a question. */
    public static function about(array $d): string
    {
        if (!empty($d['question_id'])) {
            return 'Question #' . (int)$d['question_id'];
        }
        return trim(implode(' · ', array_filter([(string)($d['subject_name'] ?? ''), (string)($d['chapter_name_g'] ?? '')]))) ?: 'A general doubt';
    }

    /** SQL columns naming a general doubt's subject and chapter (alias d); empty before migration 067. */
    public static function aboutCols(): string
    {
        return self::filesReady()
            ? ', (SELECT name FROM subjects WHERE id = d.subject_id) AS subject_name, (SELECT name FROM chapters WHERE id = d.chapter_id) AS chapter_name_g'
            : ', NULL AS subject_name, NULL AS chapter_name_g';
    }

    /**
     * A teacher's own doubts in the last $days days: answered, still open,
     * and the average hours from asking to their reply.
     *
     * @return array{answered:int,avg_hours:?float}
     */
    public static function mine(int $staffId, int $days = 30): array
    {
        if (!self::hasAnswererColumn()) {
            return ['answered' => 0, 'avg_hours' => null];
        }
        $r = Db::one('SELECT COUNT(*) AS n, AVG(TIMESTAMPDIFF(MINUTE, created_at, replied_at)) / 60 AS h FROM doubts
                       WHERE replied_by_id = ? AND replied_at >= NOW() - INTERVAL ' . max(1, min(366, $days)) . ' DAY', [$staffId]);
        return ['answered' => (int)($r['n'] ?? 0), 'avg_hours' => isset($r['h']) && $r['h'] !== null ? (float)$r['h'] : null];
    }

    /** "45 min", "3.5 hours", "2 days" */
    public static function hours(?float $h): string
    {
        if ($h === null) {
            return '—';
        }
        return $h < 1 ? max(1, (int)round($h * 60)) . ' min' : ($h < 48 ? round($h, 1) . ' hours' : round($h / 24, 1) . ' days');
    }

    /** Erasing an account: the files of every doubt the student asked (the rows go with MyData::erase()). */
    public static function eraseStudent(int $sid): void
    {
        if (!self::filesReady()) {
            return;
        }
        foreach (Db::all('SELECT files, reply_files FROM doubts WHERE student_id = ?', [$sid]) as $d) {
            foreach (array_merge(self::files($d['files']), self::files($d['reply_files'])) as $f) {
                Homework::remove($f['path'], self::DIR);
            }
        }
    }

    /** @return list<array{path:string,name:string,ext:string}> */
    private static function storeAll(array $files): array
    {
        $files = array_values(array_filter($files, static fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
        if (count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException('At most ' . self::MAX_FILES . ' files. Put several pages in one PDF.');
        }
        $stored = [];
        try {
            foreach ($files as $f) {
                $stored[] = Homework::store($f, self::TYPES, 'doubt', self::DIR);
            }
        } catch (Throwable $e) {
            foreach ($stored as $x) {
                Homework::remove($x['path'], self::DIR);
            }
            throw $e;
        }
        return $stored;
    }

    /** An http(s) address, or null for none; anything else is refused. */
    private static function link(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (mb_strlen($v) > 500 || !preg_match('#^https?://[^\s<>"]+$#i', $v) || !filter_var($v, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('The video link must be a full address starting with https://');
        }
        return $v;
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
