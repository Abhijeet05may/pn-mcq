<?php

/**
 * The AI teacher's own page (migration 088, owner's request of 6 Dec 2026):
 * a student asks any study question, typed or as a photo, and the AI
 * answers step by step. The only reader and writer of ai_chats and
 * ai_chat_messages.
 *
 * - Who may use it is canUse() and nowhere else: the Control Panel's
 *   "AI teacher page" and "AI teacher" switches, the AI helper set up,
 *   and the student's Feature access value ai_per_day (their daily
 *   answers, shared with every AI helper).
 * - Never while a paper of theirs is running (testBlock()): a question
 *   from the test pasted here would be the answer key.
 * - A photo is sent to the AI and never stored; had_photo says there was
 *   one. Only the question goes to the AI, never a name, email or mobile.
 * - Conversations are kept Privacy::AI_CHAT_MONTHS after the last message
 *   (Retention), are in the student's download and go with the account.
 * - Staff read them on admin/ai_chats.php (part people.ai_chats), kept to
 *   their branches, and each opening is noted like opening a record.
 */

declare(strict_types=1);

final class AiTutor
{
    /** Longest question a student may type. */
    public const BODY_MAX = 2000;
    /** Largest photo taken (the browser makes it smaller first). */
    public const PHOTO_BYTES = 5 * 1024 * 1024;
    /** Earlier messages sent with a question, so a follow-up makes sense. */
    public const HISTORY = 6;
    /** Conversations listed beside the page. */
    public const LIST_MAX = 50;
    /** Messages in one conversation, after which a new one is asked for. */
    public const CHAT_MAX = 60;
    /** A paper started this long ago with no clock is taken as left, not running. */
    private const OPEN_NO_CLOCK_HOURS = 3;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                Db::value('SELECT 1 FROM ai_chat_messages LIMIT 1');
                self::$ready = true;
            } catch (PDOException) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** The page is on for the site: both switches, the AI set up, the tables there. */
    public static function on(): bool
    {
        return self::ready() && Features::on('ai_ask') && Features::on('ai_teacher') && Ai::enabled();
    }

    /** This student may use the page (their account or plan gives them AI answers). */
    public static function canUse(?int $sid): bool
    {
        return $sid !== null && self::on() && Ai::forStudent($sid);
    }

    /** Why not now: a paper of theirs still takes answers. Null when they may ask. */
    public static function testBlock(int $sid): ?string
    {
        $open = Db::value(
            "SELECT 1 FROM quiz_attempts
              WHERE student_id = ? AND status = 'in_progress' AND mode <> 'daily'
                AND (deadline_at > NOW() - INTERVAL " . Attempt::GRACE_SECONDS . " SECOND
                     OR (deadline_at IS NULL AND started_at > NOW() - INTERVAL " . self::OPEN_NO_CLOCK_HOURS . " HOUR))
              LIMIT 1", [$sid]);
        return $open ? 'You have a test running. The AI teacher opens again once you hand it in.' : null;
    }

    // ---- what the student picks the question is about ------------------

    /**
     * Subjects, each with its chapters, the student may name: their batches'
     * course subjects when in a batch (as for doubts), else every subject.
     *
     * @return list<array{id:int,name:string,chapters:list<array{id:int,name:string}>}>
     */
    public static function topics(int $sid): array
    {
        $subjects = Doubts::subjectsFor($sid) ?: Db::all('SELECT id, name FROM subjects ORDER BY name');
        $chapters = Batch::idsOf($sid) ? Doubts::chaptersFor($sid) : ($subjects ? Db::all(
            'SELECT id, name, subject_id FROM chapters WHERE is_visible = 1 AND subject_id IN ('
            . implode(',', array_map('intval', array_column($subjects, 'id'))) . ') ORDER BY name LIMIT 400') : []);
        $out = [];
        foreach ($subjects as $s) {
            $out[(int)$s['id']] = ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'chapters' => []];
        }
        foreach ($chapters as $c) {
            if (isset($out[(int)$c['subject_id']])) {
                $out[(int)$c['subject_id']]['chapters'][] = ['id' => (int)$c['id'], 'name' => (string)$c['name']];
            }
        }
        return array_values($out);
    }

    /** "s:<id>" or "c:<id>" from the form, checked against topics(). @return array{0:?int,1:?int} subject, chapter */
    public static function parseTopic(int $sid, string $pick): array
    {
        if (!preg_match('/^([sc]):(\d+)$/', $pick, $m)) {
            return [null, null];
        }
        foreach (self::topics($sid) as $s) {
            if ($m[1] === 's' && $s['id'] === (int)$m[2]) {
                return [$s['id'], null];
            }
            foreach ($s['chapters'] as $c) {
                if ($m[1] === 'c' && $c['id'] === (int)$m[2]) {
                    return [$s['id'], $c['id']];
                }
            }
        }
        return [null, null];
    }

    // ---- reading -------------------------------------------------------

    /** The student's conversations, newest first. */
    public static function chats(int $sid): array
    {
        return Db::all('SELECT c.*, (SELECT COUNT(*) FROM ai_chat_messages m WHERE m.chat_id = c.id) AS messages
                          FROM ai_chats c WHERE c.student_id = ? ORDER BY c.updated_at DESC, c.id DESC LIMIT ' . self::LIST_MAX, [$sid]);
    }

    /** One of the student's own conversations, or null. */
    public static function chat(int $sid, int $id): ?array
    {
        $row = $id > 0 ? Db::one('SELECT * FROM ai_chats WHERE id = ? AND student_id = ?', [$id, $sid]) : null;
        return $row ?: null;
    }

    /** A conversation's messages, oldest first. */
    public static function messages(int $chatId): array
    {
        return Db::all('SELECT * FROM ai_chat_messages WHERE chat_id = ? ORDER BY id', [$chatId]);
    }

    /** "Physics · Optics", from a conversation's subject and chapter. */
    public static function topicLabel(array $chat): string
    {
        $parts = [];
        if (!empty($chat['subject_id'])) {
            $parts[] = (string)(Db::value('SELECT name FROM subjects WHERE id = ?', [(int)$chat['subject_id']]) ?: '');
        }
        if (!empty($chat['chapter_id'])) {
            $parts[] = (string)(Db::value('SELECT name FROM chapters WHERE id = ?', [(int)$chat['chapter_id']]) ?: '');
        }
        return implode(' · ', array_filter($parts));
    }

    // ---- asking --------------------------------------------------------

    /**
     * The photo from the form, checked by its content: JPG, PNG or WEBP up
     * to PHOTO_BYTES. Null when none was sent.
     *
     * @return array{mime:string,data:string}|null
     */
    public static function photo(?array $file): ?array
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (($file['error'] ?? 0) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
            throw new InvalidArgumentException('The photo did not arrive. Try a smaller one.');
        }
        if ((int)$file['size'] > self::PHOTO_BYTES) {
            throw new InvalidArgumentException('The photo is larger than ' . (self::PHOTO_BYTES >> 20) . ' MB. Try a smaller one.');
        }
        return self::photoBytes((string)file_get_contents((string)$file['tmp_name']));
    }

    /** @return array{mime:string,data:string} */
    public static function photoBytes(string $data): array
    {
        $info = $data !== '' ? @getimagesizefromstring($data) : false;
        $mime = $info ? (string)$info['mime'] : '';
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new InvalidArgumentException('Send the question as a JPG, PNG or WEBP photo.');
        }
        if (strlen($data) > self::PHOTO_BYTES) {
            throw new InvalidArgumentException('The photo is larger than ' . (self::PHOTO_BYTES >> 20) . ' MB. Try a smaller one.');
        }
        return ['mime' => $mime, 'data' => $data];
    }

    /**
     * Asks the AI and keeps the question and the answer. $chatId 0 starts a
     * new conversation, named after the question. Nothing is kept when the
     * AI does not answer, so the student simply asks again.
     *
     * @return array{chat:int,question:int,answer:int}
     */
    public static function ask(int $sid, int $chatId, string $text, ?array $photo, ?int $subjectId, ?int $chapterId): array
    {
        if (!self::canUse($sid)) {
            throw new InvalidArgumentException(Access::why('The AI teacher is'));
        }
        if ($why = self::testBlock($sid)) {
            throw new InvalidArgumentException($why);
        }
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '' && !$photo) {
            throw new InvalidArgumentException('Type your question, or add a photo of it.');
        }
        if (mb_strlen($text) > self::BODY_MAX) {
            throw new InvalidArgumentException('Keep the question under ' . self::BODY_MAX . ' characters.');
        }
        $chat = null;
        if ($chatId > 0) {
            $chat = self::chat($sid, $chatId);
            if (!$chat) {
                throw new InvalidArgumentException('That conversation is not yours.');
            }
            $subjectId = $chat['subject_id'] !== null ? (int)$chat['subject_id'] : null;
            $chapterId = $chat['chapter_id'] !== null ? (int)$chat['chapter_id'] : null;
            if ((int)Db::value('SELECT COUNT(*) FROM ai_chat_messages WHERE chat_id = ?', [$chatId]) >= self::CHAT_MAX) {
                throw new InvalidArgumentException('This conversation is long enough. Start a new question.');
            }
        }
        $history = $chat ? array_slice(self::messages((int)$chat['id']), -self::HISTORY) : [];
        $subject = $subjectId ? (string)(Db::value('SELECT name FROM subjects WHERE id = ?', [$subjectId]) ?: '') : '';
        $chapter = $chapterId ? (string)(Db::value('SELECT name FROM chapters WHERE id = ?', [$chapterId]) ?: '') : '';

        try {
            $answer = Ai::tutor($sid, $history, $text, $photo, $subject, $chapter);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException(error_text($e));
        }

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            if (!$chat) {
                $title = $text !== '' ? mb_strimwidth((string)preg_replace('/\s+/u', ' ', $text), 0, 80, '…') : 'Question from a photo';
                $chatId = Db::insert('ai_chats', ['student_id' => $sid, 'title' => $title, 'subject_id' => $subjectId, 'chapter_id' => $chapterId]);
            }
            $q = Db::insert('ai_chat_messages', ['chat_id' => $chatId, 'role' => 'student', 'body' => $text, 'had_photo' => $photo ? 1 : 0]);
            $a = Db::insert('ai_chat_messages', ['chat_id' => $chatId, 'role' => 'ai', 'body' => $answer]);
            Db::run('UPDATE ai_chats SET updated_at = NOW() WHERE id = ?', [$chatId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['chat' => $chatId, 'question' => $q, 'answer' => $a];
    }

    /** The student deletes one of their conversations. */
    public static function delete(int $sid, int $chatId): void
    {
        if (Db::run('DELETE FROM ai_chats WHERE id = ? AND student_id = ?', [$chatId, $sid])->rowCount() !== 1) {
            throw new InvalidArgumentException('That conversation is not yours.');
        }
    }

    // ---- still stuck: a teacher ----------------------------------------

    /** Whether the student may send an answer on to a teacher as a doubt: doubts on, in a batch, doubts left today. */
    public static function teacherBlock(int $sid): ?string
    {
        if (!Features::on('doubts') || !Doubts::mayAskGeneral($sid)) {
            return 'Asking a teacher is for the students of a batch.';
        }
        $limit = Access::value('doubts_per_day', ['id' => $sid]);
        if ($limit === 0) {
            return Access::why('Doubts to a teacher are');
        }
        if ($limit !== null && (int)Db::value('SELECT COUNT(*) FROM doubts WHERE student_id = ? AND created_at >= CURDATE()', [$sid]) >= $limit) {
            return 'You have asked ' . $limit . ' doubt' . ($limit === 1 ? '' : 's') . ' today, which is your daily limit. Ask again tomorrow.';
        }
        return null;
    }

    /**
     * Sends one AI answer, with the question it answered, to the student's
     * teachers as a doubt (Doubts::ask), once. The question and the answer
     * are read from the conversation, never from the form.
     *
     * @return int the doubt's id
     */
    public static function askTeacher(int $sid, int $answerId, int $subjectId, int $chapterId): int
    {
        $a = Db::one("SELECT m.*, c.student_id FROM ai_chat_messages m JOIN ai_chats c ON c.id = m.chat_id
                       WHERE m.id = ? AND m.role = 'ai'", [$answerId]);
        if (!$a || (int)$a['student_id'] !== $sid) {
            throw new InvalidArgumentException('That answer is not yours.');
        }
        if ($a['doubt_id'] !== null) {
            throw new InvalidArgumentException('That answer has already gone to your teacher.');
        }
        if ($why = self::teacherBlock($sid)) {
            throw new InvalidArgumentException($why);
        }
        $q = Db::one("SELECT body, had_photo FROM ai_chat_messages WHERE chat_id = ? AND role = 'student' AND id < ? ORDER BY id DESC LIMIT 1",
            [(int)$a['chat_id'], $answerId]);
        $asked = trim((string)($q['body'] ?? ''));
        $body = 'I asked the AI teacher: ' . ($asked !== '' ? $asked : '(a question in a photo)')
            . (!empty($q['had_photo']) && $asked !== '' ? ' (I also sent a photo.)' : '')
            . "\n\nIts answer is below, but it is still not clear to me.";
        $id = Doubts::ask($sid, ['body' => $body, 'ai_reply' => mb_substr((string)$a['body'], 0, 8000),
            'subject_id' => $subjectId, 'chapter_id' => $chapterId]);
        Db::update('ai_chat_messages', ['doubt_id' => $id], 'id = ?', [$answerId]);
        return $id;
    }

    // ---- staff ---------------------------------------------------------

    /**
     * Conversations for staff, newest first, kept to the admin's branches.
     *
     * @param array{q?:string,days?:int} $f
     */
    public static function forStaff(array $f = [], int $limit = 100): array
    {
        $where = 'WHERE 1 = 1' . Branch::andStudentIn('c.student_id');
        $args = [];
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            $where .= ' AND (s.name LIKE ? OR s.roll_no LIKE ? OR c.title LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($args, $like, $like, $like);
        }
        $days = (int)($f['days'] ?? 0);
        if ($days > 0) {
            $where .= ' AND c.updated_at >= NOW() - INTERVAL ' . min($days, 400) . ' DAY';
        }
        return Db::all("SELECT c.*, s.name AS student_name, s.roll_no, (SELECT COUNT(*) FROM ai_chat_messages m WHERE m.chat_id = c.id) AS messages,
                               (SELECT COUNT(*) FROM ai_chat_messages m WHERE m.chat_id = c.id AND m.doubt_id IS NOT NULL) AS to_teacher
                          FROM ai_chats c JOIN students s ON s.id = c.student_id $where
                         ORDER BY c.updated_at DESC, c.id DESC LIMIT " . max(1, $limit), $args);
    }

    /** One conversation for staff, or null when it is not theirs to read. */
    public static function oneForStaff(int $id): ?array
    {
        $row = Db::one('SELECT c.*, s.name AS student_name, s.roll_no FROM ai_chats c JOIN students s ON s.id = c.student_id WHERE c.id = ?', [$id]);
        return $row && Branch::allowsStudent((int)$row['student_id']) ? $row : null;
    }

    /** Questions asked today and in the last 7 and 30 days, and by how many students, kept to the admin's branches. */
    public static function stats(): array
    {
        $scope = Branch::andStudentIn('c.student_id');
        $row = Db::one("SELECT SUM(m.created_at >= CURDATE()) AS today,
                               SUM(m.created_at >= NOW() - INTERVAL 7 DAY) AS week,
                               COUNT(*) AS month,
                               COUNT(DISTINCT c.student_id) AS students,
                               SUM(m.had_photo) AS photos
                          FROM ai_chat_messages m JOIN ai_chats c ON c.id = m.chat_id
                         WHERE m.role = 'student' AND m.created_at >= NOW() - INTERVAL 30 DAY$scope");
        return ['today' => (int)($row['today'] ?? 0), 'week' => (int)($row['week'] ?? 0), 'month' => (int)($row['month'] ?? 0),
                'students' => (int)($row['students'] ?? 0), 'photos' => (int)($row['photos'] ?? 0)];
    }

    // ---- personal data -------------------------------------------------

    /** Every conversation of the student, for their data download. */
    public static function exportFor(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        $out = [];
        foreach (Db::all('SELECT * FROM ai_chats WHERE student_id = ? ORDER BY id', [$sid]) as $c) {
            $out[] = [
                'title' => $c['title'], 'about' => self::topicLabel($c), 'started' => $c['created_at'],
                'messages' => array_map(static fn($m) => ['from' => $m['role'] === 'ai' ? 'AI teacher' : 'You', 'text' => $m['body'],
                    'photo_sent' => (bool)$m['had_photo'], 'sent_to_teacher' => $m['doubt_id'] !== null, 'at' => $m['created_at']], self::messages((int)$c['id'])),
            ];
        }
        return $out;
    }

    /** Erasing the account: every conversation goes. */
    public static function eraseStudent(int $sid): void
    {
        if (self::ready()) {
            Db::run('DELETE FROM ai_chats WHERE student_id = ?', [$sid]);
        }
    }

    /** Conversations with no message since $cut (Retention). Returns how many went. */
    public static function purgeOld(string $cut): int
    {
        return self::ready() ? Db::run('DELETE FROM ai_chats WHERE updated_at < ?', [$cut])->rowCount() : 0;
    }
}
