<?php

/**
 * Conversations inside the app (Phase 12.1, migration 071, decision F32).
 * The only reader and writer of chat_threads, chat_members and
 * chat_messages.
 *
 * A viewer is ['kind' => 'staff'|'student'|'parent', 'id' => int,
 * 'role' => staff role or null, 'name' => string] (staffViewer(),
 * studentViewer(), parentViewer()). Who may do what is decided here and
 * nowhere else:
 * - a teacher writes to a student of their batches (Teacher::seesStudent())
 *   and to that student's parents; a student or parent writes to the
 *   teachers on duty in the student's batches, and to the office;
 *   an admin writes to anyone of their branches and to any teacher;
 * - members read their threads; an admin also reads every thread about a
 *   student of their branches (F32: the Privacy Policy says so) and every
 *   office thread, and an admin who replies joins the thread; the super
 *   admin reads everything;
 * - students and parents send at most DAILY_MAX messages a day; a closed
 *   thread takes no messages; a teacher whose batch no longer holds the
 *   student reads but no longer writes.
 * Nobody is ever shown a mobile number or an email: people are their names,
 * a parent "Parent of <child>", staff their name and "Teacher" or "Office".
 * Files: up to MAX_FILES photos or PDFs per message, by content (rule 8),
 * in uploads/chat/ (deny-all), read only through the chat_file.php pages
 * after canRead(). Erasing a student deletes every thread about them;
 * deleting a parent account deletes the threads they are in.
 */

declare(strict_types=1);

final class Chat
{
    public const DIR = 'chat';
    public const MAX_FILES = 3;
    public const TYPES = ['pdf', 'jpg', 'png', 'webp'];
    public const BODY_MAX = 4000;
    /** Messages a student or parent may send in a day. */
    public const DAILY_MAX = 30;
    /** Unread for this long before an email is sent, and at most one email per thread in this gap. */
    public const EMAIL_AFTER_MIN = 15;
    public const EMAIL_GAP_MIN = 60;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_messages'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('chat');
    }

    // ---- viewers --------------------------------------------------------------------------

    public static function staffViewer(array $user): array
    {
        return ['kind' => 'staff', 'id' => (int)$user['id'], 'role' => (string)($user['role'] ?? ''), 'name' => (string)($user['name'] ?? '')];
    }

    public static function studentViewer(int $sid): array
    {
        return ['kind' => 'student', 'id' => $sid, 'role' => null, 'name' => (string)(Db::value('SELECT name FROM students WHERE id = ?', [$sid]) ?: '')];
    }

    public static function parentViewer(array $parent): array
    {
        return ['kind' => 'parent', 'id' => (int)$parent['id'], 'role' => null, 'name' => (string)($parent['name'] ?? '')];
    }

    private static function isAdmin(array $v): bool
    {
        return $v['kind'] === 'staff' && in_array($v['role'], [ROLE_ADMIN, ROLE_SUPER], true);
    }

    private static function isTeacher(array $v): bool
    {
        return $v['kind'] === 'staff' && $v['role'] === ROLE_TEACHER;
    }

    // ---- who may write to whom --------------------------------------------------------------

    /**
     * Teachers on duty in a student's batches now: id, name, subject. An
     * admin who teaches the batch (2.7.0) is one of them: to the student
     * they are that batch's teacher.
     */
    public static function teachersOf(int $sid): array
    {
        if (!Batch::teachersReady()) {
            return [];
        }
        return Db::all("SELECT au.id, au.display_name AS name, GROUP_CONCAT(DISTINCT COALESCE(sj.name, 'every subject') ORDER BY sj.name SEPARATOR ', ') AS subjects
                          FROM student_batches sb JOIN batch_teachers bt ON bt.batch_id = sb.batch_id
                          JOIN admin_users au ON au.id = bt.admin_user_id AND au.is_active = 1 AND au.role IN (?, ?)
                          LEFT JOIN subjects sj ON sj.id = bt.subject_id
                         WHERE sb.student_id = ? AND sb.left_at IS NULL AND " . Teacher::onDutySql('bt') . '
                         GROUP BY au.id, au.display_name ORDER BY au.display_name', [ROLE_TEACHER, ROLE_ADMIN, $sid]);
    }

    /** Is this staff account a teacher of this student now (an admin who teaches counts). */
    private static function teachesStudent(int $staffId, int $sid): bool
    {
        return in_array($staffId, array_map('intval', array_column(self::teachersOf($sid), 'id')), true);
    }

    /**
     * The people this viewer may start a conversation with, as
     * [key, label, student_id]. Keys: staff:<id>, student:<id>,
     * parent:<id>:<student id>, office:<student id>. An admin's list is
     * found by $q (a student's name or roll number), plus every teacher.
     */
    public static function contacts(array $v, string $q = ''): array
    {
        $out = [];
        if ($v['kind'] === 'student') {
            foreach (self::teachersOf($v['id']) as $t) {
                $out[] = ['key' => 'staff:' . (int)$t['id'], 'label' => $t['name'] . ' (teacher: ' . $t['subjects'] . ')', 'student_id' => $v['id']];
            }
            $out[] = ['key' => 'office:' . $v['id'], 'label' => 'The office', 'student_id' => $v['id']];
        } elseif ($v['kind'] === 'parent') {
            foreach (Guardian::children($v['id']) as $c) {
                foreach (self::teachersOf((int)$c['id']) as $t) {
                    $out[] = ['key' => 'staff:' . (int)$t['id'] . ':' . (int)$c['id'], 'label' => $t['name'] . ' (' . $c['name'] . '\'s teacher: ' . $t['subjects'] . ')', 'student_id' => (int)$c['id']];
                }
                $out[] = ['key' => 'office:' . (int)$c['id'], 'label' => 'The office (about ' . $c['name'] . ')', 'student_id' => (int)$c['id']];
            }
        } elseif (self::isTeacher($v)) {
            foreach (Teacher::batchIds($v['id']) as $bid) {
                foreach (Teacher::students($v['id'], $bid) as $s) {
                    $sid = (int)$s['id'];
                    if (isset($out['student:' . $sid])) {
                        continue;
                    }
                    $out['student:' . $sid] = ['key' => 'student:' . $sid, 'label' => $s['name'] . ' (' . $s['roll_no'] . ')', 'student_id' => $sid];
                    foreach (self::parentsOf($sid) as $p) {
                        $out['parent:' . $p['id'] . ':' . $sid] = ['key' => 'parent:' . (int)$p['id'] . ':' . $sid, 'label' => $p['name'] . ' (parent of ' . $s['name'] . ')', 'student_id' => $sid];
                    }
                }
            }
            $out = array_values($out);
        } elseif (self::isAdmin($v)) {
            foreach (Db::all('SELECT id, display_name FROM admin_users WHERE role = ? AND is_active = 1 AND id <> ? ORDER BY display_name', [ROLE_TEACHER, $v['id']]) as $t) {
                $out[] = ['key' => 'staff:' . (int)$t['id'], 'label' => $t['display_name'] . ' (teacher)', 'student_id' => null];
            }
            $q = trim($q);
            if ($q !== '') {
                foreach (Db::all('SELECT s.id, s.name, s.roll_no FROM students s WHERE s.deleted_at IS NULL AND (s.name LIKE ? OR s.roll_no LIKE ?)'
                                 . Branch::andStudentIn('s.id') . ' ORDER BY s.name LIMIT 20', ["%$q%", "%$q%"]) as $s) {
                    $sid = (int)$s['id'];
                    $out[] = ['key' => 'student:' . $sid, 'label' => $s['name'] . ' (' . $s['roll_no'] . ')', 'student_id' => $sid];
                    foreach (self::parentsOf($sid) as $p) {
                        $out[] = ['key' => 'parent:' . (int)$p['id'] . ':' . $sid, 'label' => $p['name'] . ' (parent of ' . $s['name'] . ')', 'student_id' => $sid];
                    }
                }
            }
        }
        return $out;
    }

    /** A student's parents with an active account who see them: id and name only (one the child named counts once confirmed). */
    private static function parentsOf(int $sid): array
    {
        if (!Guardian::ready() || !Features::on('parents')) {
            return [];
        }
        return Guardian::parentsOf($sid);
    }

    /**
     * The other side and the student for a contact key this viewer may use,
     * as [member_kind, member_id, student_id, kind]; null when not theirs.
     */
    private static function resolve(array $v, string $key): ?array
    {
        $p = explode(':', $key);
        if ($p[0] === 'office' && in_array($v['kind'], ['student', 'parent'], true)) {
            $sid = (int)($p[1] ?? 0);
            $ok = $v['kind'] === 'student' ? $sid === $v['id'] : (bool)Guardian::child($v['id'], $sid);
            return $ok ? ['', 0, $sid, 'office'] : null;
        }
        if ($p[0] === 'staff') {
            $tid = (int)($p[1] ?? 0);
            if ($v['kind'] === 'student') {
                return in_array($tid, array_map('intval', array_column(self::teachersOf($v['id']), 'id')), true) ? ['staff', $tid, $v['id'], 'direct'] : null;
            }
            if ($v['kind'] === 'parent') {
                $sid = (int)($p[2] ?? 0);
                return Guardian::child($v['id'], $sid) && in_array($tid, array_map('intval', array_column(self::teachersOf($sid), 'id')), true)
                    ? ['staff', $tid, $sid, 'direct'] : null;
            }
            if (self::isAdmin($v) && $tid !== $v['id'] && Db::value('SELECT 1 FROM admin_users WHERE id = ? AND role = ? AND is_active = 1', [$tid, ROLE_TEACHER])) {
                return ['staff', $tid, null, 'direct'];
            }
            return null;
        }
        if ($p[0] === 'student' && $v['kind'] === 'staff') {
            $sid = (int)($p[1] ?? 0);
            $ok = self::isTeacher($v) ? Teacher::seesStudent($v['id'], $sid) : (self::isAdmin($v) && self::studentInScope($sid));
            return $ok ? ['student', $sid, $sid, 'direct'] : null;
        }
        if ($p[0] === 'parent' && $v['kind'] === 'staff') {
            $pid = (int)($p[1] ?? 0);
            $sid = (int)($p[2] ?? 0);
            $linked = in_array($pid, array_map('intval', array_column(self::parentsOf($sid), 'id')), true);
            $ok = $linked && (self::isTeacher($v) ? Teacher::seesStudent($v['id'], $sid) : (self::isAdmin($v) && self::studentInScope($sid)));
            return $ok ? ['parent', $pid, $sid, 'direct'] : null;
        }
        return null;
    }

    private static function studentInScope(int $sid): bool
    {
        return (bool)Db::value('SELECT 1 FROM students WHERE id = ? AND deleted_at IS NULL', [$sid]) && Branch::allowsStudent($sid);
    }

    // ---- writing ------------------------------------------------------------------------------

    /**
     * Start a conversation (or carry on the open one with the same person
     * about the same student) with a first message. Returns the thread id.
     */
    public static function start(array $v, string $key, string $subject, string $body, array $files = []): int
    {
        if (!self::on()) {
            throw new InvalidArgumentException('Messages are not available.');
        }
        $r = self::resolve($v, $key);
        if ($r === null) {
            throw new InvalidArgumentException('Choose someone from the list.');
        }
        [$otherKind, $otherId, $sid, $kind] = $r;
        $existing = $kind === 'office'
            ? Db::value("SELECT t.id FROM chat_threads t JOIN chat_members m ON m.thread_id = t.id AND m.member_kind = ? AND m.member_id = ?
                          WHERE t.kind = 'office' AND t.status = 'open' AND t.student_id <=> ? ORDER BY t.id DESC LIMIT 1", [$v['kind'], $v['id'], $sid])
            : Db::value("SELECT t.id FROM chat_threads t
                           JOIN chat_members a ON a.thread_id = t.id AND a.member_kind = ? AND a.member_id = ?
                           JOIN chat_members b ON b.thread_id = t.id AND b.member_kind = ? AND b.member_id = ?
                          WHERE t.kind = 'direct' AND t.status = 'open' AND t.student_id <=> ? ORDER BY t.id DESC LIMIT 1",
                [$v['kind'], $v['id'], $otherKind, $otherId, $sid]);
        if ($existing) {
            self::send($v, (int)$existing, $body, $files);
            return (int)$existing;
        }
        self::checkBody($body);
        self::checkLimit($v);
        $subject = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $subject)), 0, 120);
        Db::begin();
        try {
            $tid = Db::insert('chat_threads', ['kind' => $kind, 'subject' => $subject !== '' ? $subject : null, 'student_id' => $sid,
                'created_kind' => $v['kind'], 'created_id' => $v['id']]);
            Db::insert('chat_members', ['thread_id' => $tid, 'member_kind' => $v['kind'], 'member_id' => $v['id']]);
            if ($kind === 'direct') {
                Db::insert('chat_members', ['thread_id' => $tid, 'member_kind' => $otherKind, 'member_id' => $otherId]);
            }
            self::insertMessage($tid, $v, $body, $files);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        self::markRead($v, $tid);
        return $tid;
    }

    /** Add a message to a thread the viewer may write in. Returns the message id. */
    public static function send(array $v, int $threadId, string $body, array $files = []): int
    {
        $t = self::thread($v, $threadId);
        if (!$t) {
            throw new InvalidArgumentException('That conversation is not yours.');
        }
        if ($why = self::whyNotSend($v, $t)) {
            throw new InvalidArgumentException($why);
        }
        self::checkBody($body);
        self::checkLimit($v);
        Db::begin();
        try {
            // An admin who answers joins the thread (an office thread, or one they were reading).
            Db::run('INSERT IGNORE INTO chat_members (thread_id, member_kind, member_id) VALUES (?, ?, ?)', [$threadId, $v['kind'], $v['id']]);
            $id = self::insertMessage($threadId, $v, $body, $files);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        self::markRead($v, $threadId);
        return $id;
    }

    private static function insertMessage(int $threadId, array $v, string $body, array $files): int
    {
        $stored = self::store($files);
        try {
            $id = Db::insert('chat_messages', ['thread_id' => $threadId, 'sender_kind' => $v['kind'], 'sender_id' => $v['id'],
                'body' => mb_substr(trim($body), 0, self::BODY_MAX), 'files' => $stored ? json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null]);
        } catch (Throwable $e) {
            foreach ($stored as $f) {
                Homework::remove($f['path'], self::DIR);
            }
            throw $e;
        }
        Db::update('chat_threads', ['last_message_at' => date('Y-m-d H:i:s')], 'id = ?', [$threadId]);
        return $id;
    }

    private static function checkBody(string $body): void
    {
        if (trim($body) === '') {
            throw new InvalidArgumentException('Write a message first.');
        }
        if (mb_strlen(trim($body)) > self::BODY_MAX) {
            throw new InvalidArgumentException('A message can be up to ' . self::BODY_MAX . ' characters.');
        }
    }

    private static function checkLimit(array $v): void
    {
        if ($v['kind'] === 'staff') {
            return;
        }
        $n = (int)Db::value('SELECT COUNT(*) FROM chat_messages WHERE sender_kind = ? AND sender_id = ? AND created_at >= CURDATE()', [$v['kind'], $v['id']]);
        if ($n >= self::DAILY_MAX) {
            throw new InvalidArgumentException('You have sent ' . self::DAILY_MAX . ' messages today, which is the most for a day. Write again tomorrow.');
        }
    }

    /** @return list<array{path:string,name:string,ext:string}> */
    private static function store(array $files): array
    {
        $files = array_values(array_filter($files, static fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
        if (count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException('At most ' . self::MAX_FILES . ' files with a message.');
        }
        $stored = [];
        try {
            foreach ($files as $f) {
                $stored[] = Homework::store($f, self::TYPES, 'file', self::DIR);
            }
        } catch (Throwable $e) {
            foreach ($stored as $x) {
                Homework::remove($x['path'], self::DIR);
            }
            throw $e;
        }
        return $stored;
    }

    /** Why this viewer cannot write in this thread now, or null. */
    public static function whyNotSend(array $v, array $t): ?string
    {
        if ($t['status'] === 'closed') {
            return 'This conversation has been closed by the office.';
        }
        $sid = $t['student_id'] !== null ? (int)$t['student_id'] : null;
        if (self::isTeacher($v) && $sid !== null && !Teacher::seesStudent($v['id'], $sid)) {
            return 'This student is no longer in your batches, so you can read this but not write.';
        }
        if ($v['kind'] === 'parent' && $sid !== null && !Guardian::child($v['id'], $sid)) {
            return 'You are no longer linked to this student.';
        }
        if ($v['kind'] === 'staff' && !self::isTeacher($v) && !self::isAdmin($v)) {
            return 'Only teachers and the office write here.';
        }
        return null;
    }

    // ---- reading ------------------------------------------------------------------------------

    /** A thread this viewer may read, with whether they are in it; else null. */
    public static function thread(array $v, int $id): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $t = Db::one('SELECT * FROM chat_threads WHERE id = ?', [$id]);
        if (!$t) {
            return null;
        }
        $t['member'] = (bool)Db::value('SELECT 1 FROM chat_members WHERE thread_id = ? AND member_kind = ? AND member_id = ?', [$id, $v['kind'], $v['id']]);
        return self::canRead($v, $t) ? $t : null;
    }

    /** Whether this viewer may read this thread (see the class comment). */
    public static function canRead(array $v, array $t): bool
    {
        if (!empty($t['member'])) {
            return true;
        }
        if ($v['kind'] !== 'staff') {
            return false;
        }
        if ($v['role'] === ROLE_SUPER) {
            return true;
        }
        if (self::isAdmin($v)) {
            return $t['student_id'] !== null ? self::studentInScope((int)$t['student_id']) : false;
        }
        return false;
    }

    /**
     * The viewer's threads, newest first, each with its other side's label,
     * the last message and how many are unread. $which for an admin:
     * 'mine' (in it), 'office' (written to the office), 'all' (every thread
     * about a student of their branches).
     */
    public static function threads(array $v, string $which = 'mine', int $limit = 100): array
    {
        if (!self::ready()) {
            return [];
        }
        $params = [$v['kind'], $v['id']];
        if ($which === 'office' && self::isAdmin($v)) {
            $where = "t.kind = 'office'" . Branch::andStudentIn('t.student_id');
        } elseif ($which === 'all' && self::isAdmin($v)) {
            $where = 't.student_id IS NOT NULL' . Branch::andStudentIn('t.student_id');
        } else {
            $where = 'me.thread_id IS NOT NULL';
        }
        $rows = Db::all("SELECT t.*, me.member_id AS my_id,
                                (SELECT body FROM chat_messages x WHERE x.thread_id = t.id ORDER BY x.id DESC LIMIT 1) AS last_body,
                                (SELECT COUNT(*) FROM chat_messages x WHERE x.thread_id = t.id AND NOT (x.sender_kind = me2.k AND x.sender_id = me2.i)
                                    AND x.id > COALESCE(me.last_read_id, 0)) AS unread
                           FROM chat_threads t
                           JOIN (SELECT ? AS k, ? AS i) me2
                           LEFT JOIN chat_members me ON me.thread_id = t.id AND me.member_kind = me2.k AND me.member_id = me2.i
                          WHERE $where
                          ORDER BY COALESCE(t.last_message_at, t.created_at) DESC LIMIT " . max(1, $limit), $params);
        foreach ($rows as &$r) {
            $r['member'] = $r['my_id'] !== null;
            if (!$r['member']) {
                $r['unread'] = 0;
            }
            $r['other'] = self::otherLabel($v, $r);
        }
        unset($r);
        return $rows;
    }

    /** The messages of a thread after an id, oldest first, each with its sender's label. */
    public static function messages(array $v, array $t, int $after = 0): array
    {
        $rows = Db::all('SELECT * FROM chat_messages WHERE thread_id = ? AND id > ? ORDER BY id LIMIT 500', [(int)$t['id'], $after]);
        foreach ($rows as &$m) {
            $m['mine'] = $m['sender_kind'] === $v['kind'] && (int)$m['sender_id'] === $v['id'];
            $m['who'] = self::label((string)$m['sender_kind'], (int)$m['sender_id'], $t['student_id'] !== null ? (int)$t['student_id'] : null, $v);
            $m['files'] = Homework::files($m['files']);
        }
        unset($m);
        return $rows;
    }

    /** The viewer has read the thread up to now (members only). */
    public static function markRead(array $v, int $threadId): void
    {
        Db::run('UPDATE chat_members SET last_read_id = (SELECT COALESCE(MAX(x.id), 0) FROM chat_messages x WHERE x.thread_id = ?) WHERE thread_id = ? AND member_kind = ? AND member_id = ?',
            [$threadId, $threadId, $v['kind'], $v['id']]);
    }

    /** Messages written to the viewer and not read yet, in every thread they are in. */
    public static function unreadCount(array $v): int
    {
        if (!self::on()) {
            return 0;
        }
        return (int)Db::value("SELECT COUNT(*) FROM chat_members me JOIN chat_messages x ON x.thread_id = me.thread_id
                                WHERE me.member_kind = ? AND me.member_id = ? AND NOT (x.sender_kind = me.member_kind AND x.sender_id = me.member_id)
                                  AND x.id > me.last_read_id", [$v['kind'], $v['id']]);
    }

    /** Office threads of the admin's branches whose last word is from a student or parent: waiting for a reply. */
    public static function officeWaiting(array $v): array
    {
        if (!self::on() || !self::isAdmin($v)) {
            return [];
        }
        return Db::all("SELECT t.id, t.subject, t.last_message_at, s.name AS student_name FROM chat_threads t LEFT JOIN students s ON s.id = t.student_id
                         WHERE t.kind = 'office' AND t.status = 'open'
                           AND (SELECT x.sender_kind FROM chat_messages x WHERE x.thread_id = t.id ORDER BY x.id DESC LIMIT 1) <> 'staff'"
                         . Branch::andStudentIn('t.student_id') . ' ORDER BY t.last_message_at DESC LIMIT 20');
    }

    /** What a member is called, to this viewer. Never a contact detail. */
    public static function label(string $kind, int $id, ?int $sid, array $v): string
    {
        if ($kind === 'staff') {
            $u = Db::one('SELECT display_name, role FROM admin_users WHERE id = ?', [$id]);
            if (!$u) {
                return 'A former member of staff';
            }
            // An account with no display name (the installed super admin has none) is named by its side alone.
            $name = trim((string)$u['display_name']);
            // An admin who teaches this student's batch speaks as their teacher.
            $side = $u['role'] === ROLE_TEACHER || ($u['role'] === ROLE_ADMIN && $sid !== null && self::teachesStudent($id, $sid)) ? 'teacher' : 'office';
            return $name !== '' ? $name . ' (' . $side . ')' : ($side === 'teacher' ? 'Teacher' : 'The office');
        }
        if ($kind === 'student') {
            $s = Db::one('SELECT name, roll_no FROM students WHERE id = ?', [$id]);
            return $s ? ($v['kind'] === 'staff' ? $s['name'] . ' (' . $s['roll_no'] . ')' : (string)$s['name']) : 'A student';
        }
        $p = (string)(Db::value('SELECT name FROM parents WHERE id = ?', [$id]) ?: 'A parent');
        $child = $sid ? (string)(Db::value('SELECT name FROM students WHERE id = ?', [$sid]) ?: '') : '';
        return $p . ($child !== '' ? ' (parent of ' . $child . ')' : ' (parent)');
    }

    /** The other side of a thread, as the viewer sees it. */
    public static function otherLabel(array $v, array $t): string
    {
        $sid = $t['student_id'] !== null ? (int)$t['student_id'] : null;
        $others = Db::all('SELECT member_kind, member_id FROM chat_members WHERE thread_id = ? AND NOT (member_kind = ? AND member_id = ?)', [(int)$t['id'], $v['kind'], $v['id']]);
        $names = array_map(static fn($m) => self::label((string)$m['member_kind'], (int)$m['member_id'], $sid, $v), $others);
        if ($t['kind'] === 'office' && $v['kind'] !== 'staff') {
            $names = ['The office'];
        }
        return $names ? implode(', ', $names) : ($t['kind'] === 'office' ? 'The office' : '—');
    }

    // ---- the office's controls -----------------------------------------------------------------

    /** An admin closes a thread (no more messages) or opens it again. */
    public static function setOpen(array $v, int $threadId, bool $open): void
    {
        $t = self::thread($v, $threadId);
        if (!$t || !self::isAdmin($v)) {
            throw new InvalidArgumentException('Only the office closes a conversation.');
        }
        Db::update('chat_threads', $open ? ['status' => 'open', 'closed_by' => null, 'closed_at' => null]
            : ['status' => 'closed', 'closed_by' => $v['id'], 'closed_at' => date('Y-m-d H:i:s')], 'id = ?', [$threadId]);
        StaffAudit::log($open ? 'chat.reopen' : 'chat.close', 'conversation #' . $threadId . ($t['subject'] ? ': ' . $t['subject'] : ''), [],
            ['id' => $v['id'], 'name' => $v['name']]);
    }

    /** One file of a message the viewer may read, else null. */
    public static function file(array $v, int $messageId, int $i): ?array
    {
        $m = Db::one('SELECT * FROM chat_messages WHERE id = ?', [$messageId]);
        if (!$m || !self::thread($v, (int)$m['thread_id'])) {
            return null;
        }
        return Homework::files($m['files'])[$i] ?? null;
    }

    public static function sendFile(array $f, bool $inline): void
    {
        Homework::send($f['path'], $f['name'], $f['ext'], $inline, self::DIR);
    }

    // ---- email for unread messages ----------------------------------------------------------------

    /**
     * Members with messages unread for EMAIL_AFTER_MIN minutes get one email
     * per thread at most every EMAIL_GAP_MIN minutes (optional kind
     * chat_unread). Run by cron/mail.php.
     *
     * @return int emails queued
     */
    public static function queueUnreadEmails(): int
    {
        if (!self::on()) {
            return 0;
        }
        $rows = Db::all('SELECT cm.thread_id, cm.member_kind, cm.member_id, t.student_id, COUNT(x.id) AS n, MAX(x.id) AS last_id
                           FROM chat_members cm JOIN chat_threads t ON t.id = cm.thread_id
                           JOIN chat_messages x ON x.thread_id = cm.thread_id AND NOT (x.sender_kind = cm.member_kind AND x.sender_id = cm.member_id)
                                AND x.id > cm.last_read_id AND x.id > cm.emailed_id
                          WHERE x.created_at < NOW() - INTERVAL ' . self::EMAIL_AFTER_MIN . ' MINUTE
                            AND (cm.emailed_at IS NULL OR cm.emailed_at < NOW() - INTERVAL ' . self::EMAIL_GAP_MIN . ' MINUTE)
                          GROUP BY cm.thread_id, cm.member_kind, cm.member_id, t.student_id LIMIT 300');
        $n = 0;
        foreach ($rows as $r) {
            [$email, $name, $page] = match ($r['member_kind']) {
                'student' => [Db::value('SELECT email FROM students WHERE id = ? AND deleted_at IS NULL AND is_active = 1', [(int)$r['member_id']]),
                    Db::value('SELECT name FROM students WHERE id = ?', [(int)$r['member_id']]), 'student/chat.php'],
                'parent' => [Db::value('SELECT email FROM parents WHERE id = ? AND is_active = 1', [(int)$r['member_id']]),
                    Db::value('SELECT name FROM parents WHERE id = ?', [(int)$r['member_id']]), 'parent/chat.php'],
                default => [Db::value('SELECT email FROM admin_users WHERE id = ? AND is_active = 1', [(int)$r['member_id']]),
                    Db::value('SELECT display_name FROM admin_users WHERE id = ?', [(int)$r['member_id']]),
                    Db::value('SELECT role FROM admin_users WHERE id = ?', [(int)$r['member_id']]) === ROLE_TEACHER ? 'teacher/chat.php' : 'admin/chat.php'],
            };
            Db::run('UPDATE chat_members SET emailed_id = ?, emailed_at = NOW() WHERE thread_id = ? AND member_kind = ? AND member_id = ?', [(int)$r['last_id'], (int)$r['thread_id'], $r['member_kind'], (int)$r['member_id']]);
            if (!$email) {
                continue;
            }
            $count = (int)$r['n'];
            if (Notify::queue((string)$email, 'chat_unread', $count === 1 ? 'You have a new message' : 'You have ' . $count . ' new messages', [
                'Hello ' . $name . ',',
                ($count === 1 ? 'A message is' : $count . ' messages are') . ' waiting for you in ' . brand_name() . '. Open it on the site to read and reply.',
            ], ['Open messages', Notify::siteUrl($page . '?t=' . (int)$r['thread_id'])], 'chat:' . (int)$r['thread_id'] . ':' . $r['member_kind'] . (int)$r['member_id'] . ':' . (int)$r['last_id'])) {
                $n++;
            }
        }
        return $n;
    }

    // ---- data rights ---------------------------------------------------------------------------

    /** A student's conversations, for their download (every thread about them). */
    public static function exportStudent(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        $v = ['kind' => 'student', 'id' => $sid, 'role' => null, 'name' => ''];
        $out = [];
        foreach (Db::all('SELECT * FROM chat_threads WHERE student_id = ? ORDER BY id', [$sid]) as $t) {
            $t['member'] = true;
            $out[] = ['subject' => $t['subject'], 'started' => $t['created_at'], 'messages' => array_map(static fn($m) => ['from' => $m['who'], 'at' => $m['created_at'],
                'text' => $m['body'], 'files' => array_column($m['files'], 'name')], self::messages($v, $t))];
        }
        return $out;
    }

    /** A parent's conversations, for their download. */
    public static function exportParent(int $pid): array
    {
        if (!self::ready()) {
            return [];
        }
        $v = ['kind' => 'parent', 'id' => $pid, 'role' => null, 'name' => ''];
        $out = [];
        foreach (Db::all('SELECT t.* FROM chat_threads t JOIN chat_members m ON m.thread_id = t.id AND m.member_kind = ? AND m.member_id = ? ORDER BY t.id', ['parent', $pid]) as $t) {
            $t['member'] = true;
            $out[] = ['subject' => $t['subject'], 'started' => $t['created_at'], 'messages' => array_map(static fn($m) => ['from' => $m['who'], 'at' => $m['created_at'],
                'text' => $m['body'], 'files' => array_column($m['files'], 'name')], self::messages($v, $t))];
        }
        return $out;
    }

    /** Erasing a student's account: every thread about them, with its files. */
    public static function eraseStudent(int $sid): void
    {
        if (self::ready()) {
            self::deleteThreads(array_map('intval', array_column(Db::all('SELECT id FROM chat_threads WHERE student_id = ?', [$sid]), 'id')));
        }
    }

    /** Deleting a parent's account: every thread they are in, with its files. */
    public static function eraseParent(int $pid): void
    {
        if (self::ready()) {
            self::deleteThreads(array_map('intval', array_column(Db::all("SELECT thread_id FROM chat_members WHERE member_kind = 'parent' AND member_id = ?", [$pid]), 'thread_id')));
        }
    }

    /** @param list<int> $ids */
    private static function deleteThreads(array $ids): void
    {
        if (!$ids) {
            return;
        }
        $in = implode(',', $ids);
        foreach (Db::all("SELECT files FROM chat_messages WHERE thread_id IN ($in) AND files IS NOT NULL") as $m) {
            foreach (Homework::files($m['files']) as $f) {
                Homework::remove($f['path'], self::DIR);
            }
        }
        Db::run("DELETE FROM chat_threads WHERE id IN ($in)");
    }
}
