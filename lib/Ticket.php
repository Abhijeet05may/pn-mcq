<?php

/**
 * Tickets: a complaint or request to the office (Phase 15, release 1.66.0;
 * migration 086, decision F72: its own thing, not a conversation). The only
 * reader and writer of tickets and ticket_messages.
 *
 * A student raises one about themselves, a parent about one of their
 * children (Guardian::child()): a category, a subject, words and up to
 * MAX_FILES photos or PDFs. The office (part people.tickets, kept to the
 * student's branch) answers, gives it to an admin, and marks it resolved;
 * the person may answer again, which opens it again, or say it is solved.
 * First answer and resolution are timed for the office's own figures.
 *
 * A student sees only the tickets they raised, a parent only theirs: a
 * parent's ticket about a child is not shown to the child. Staff replies
 * reach them as "The office", never a name. Personal data: in the download,
 * deleted with the account, and Retention deletes a resolved ticket
 * Privacy::TICKET_MONTHS after its last change.
 */

declare(strict_types=1);

final class Ticket
{
    public const CATEGORIES = ['academic' => 'Studies and classes', 'fees' => 'Fees and payments', 'technical' => 'The website or app',
        'facilities' => 'Building and facilities', 'staff' => 'A staff member', 'other' => 'Something else'];
    public const STATUS = ['open' => 'Waiting for the office', 'answered' => 'Answered', 'resolved' => 'Resolved'];
    public const DIR = 'tickets';
    public const TYPES = ['pdf', 'jpg', 'png', 'webp'];
    public const MAX_FILES = 3;
    public const BODY_MAX = 4000;
    /** Tickets one person may raise in a day. */
    public const DAILY_MAX = 5;
    /** Messages one person may write in a day. */
    public const DAILY_MESSAGES = 30;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_messages'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('tickets');
    }

    /** A viewer: ['kind' => 'student'|'parent'|'staff', 'id' => int, 'staff' => the staff row]. */
    public static function studentViewer(int $sid): array
    {
        return ['kind' => 'student', 'id' => $sid];
    }

    public static function parentViewer(array $parent): array
    {
        return ['kind' => 'parent', 'id' => (int)$parent['id']];
    }

    public static function staffViewer(array $staff): array
    {
        return ['kind' => 'staff', 'id' => (int)$staff['id'], 'staff' => $staff];
    }

    // ---- raising and answering ---------------------------------------------------------------

    /** A new ticket. For a parent, $studentId must be one of their children. */
    public static function raise(array $v, int $studentId, string $category, string $subject, string $body, array $files = []): int
    {
        if ($v['kind'] === 'student') {
            $studentId = (int)$v['id'];
        } elseif ($v['kind'] !== 'parent' || !Guardian::child((int)$v['id'], $studentId)) {
            throw new InvalidArgumentException('Choose one of your children.');
        }
        if (!isset(self::CATEGORIES[$category])) {
            throw new InvalidArgumentException('Choose what it is about.');
        }
        $subject = trim((string)preg_replace('/\s+/u', ' ', $subject));
        if (mb_strlen($subject) < 3 || mb_strlen($subject) > 150) {
            throw new InvalidArgumentException('Give it a subject of 3 to 150 characters.');
        }
        self::checkBody($body);
        $raised = (int)Db::value('SELECT COUNT(*) FROM tickets WHERE ' . ($v['kind'] === 'parent' ? "raised_by = 'parent' AND parent_id = ?" : "raised_by = 'student' AND student_id = ?")
            . ' AND created_at >= CURDATE()', [(int)$v['id']]);
        if ($raised >= self::DAILY_MAX) {
            throw new InvalidArgumentException('You have raised ' . self::DAILY_MAX . ' tickets today. Add to one of them, or raise another tomorrow.');
        }
        $stored = self::store($files);
        Db::begin();
        try {
            $id = Db::insert('tickets', ['student_id' => $studentId, 'raised_by' => $v['kind'], 'parent_id' => $v['kind'] === 'parent' ? (int)$v['id'] : null,
                'branch_id' => Db::value('SELECT branch_id FROM students WHERE id = ?', [$studentId]), 'category' => $category, 'subject' => $subject]);
            Db::insert('ticket_messages', ['ticket_id' => $id, 'author_kind' => $v['kind'], 'author_id' => (int)$v['id'], 'body' => trim($body),
                'files' => $stored ? json_encode($stored, JSON_UNESCAPED_UNICODE) : null]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            foreach ($stored as $x) {
                Homework::remove($x['path'], self::DIR);
            }
            throw $e;
        }
        return $id;
    }

    /**
     * A message on a ticket. From the office: the first one times the
     * answer, and the person is emailed. From the person: it opens a
     * resolved ticket again.
     */
    public static function reply(array $v, int $id, string $body, array $files = []): int
    {
        $t = self::find($v, $id);
        if (!$t) {
            throw new InvalidArgumentException('That ticket is not there.');
        }
        self::checkBody($body);
        if ($v['kind'] !== 'staff') {
            $n = (int)Db::value('SELECT COUNT(*) FROM ticket_messages WHERE author_kind = ? AND author_id = ? AND created_at >= CURDATE()', [$v['kind'], (int)$v['id']]);
            if ($n >= self::DAILY_MESSAGES) {
                throw new InvalidArgumentException('That is enough messages for today. Write again tomorrow.');
            }
        }
        $stored = self::store($files);
        Db::begin();
        try {
            $mid = Db::insert('ticket_messages', ['ticket_id' => $id, 'author_kind' => $v['kind'], 'author_id' => (int)$v['id'], 'body' => trim($body),
                'files' => $stored ? json_encode($stored, JSON_UNESCAPED_UNICODE) : null]);
            if ($v['kind'] === 'staff') {
                Db::run("UPDATE tickets SET updated_at = NOW(), status = IF(status = 'resolved', 'resolved', 'answered'), first_reply_at = COALESCE(first_reply_at, NOW()) WHERE id = ?", [$id]);
            } else {
                Db::run("UPDATE tickets SET updated_at = NOW(), status = 'open', resolved_at = NULL WHERE id = ?", [$id]);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            foreach ($stored as $x) {
                Homework::remove($x['path'], self::DIR);
            }
            throw $e;
        }
        if ($v['kind'] === 'staff') {
            self::tell($t, 'The office answered your ticket "' . $t['subject'] . '".');
        }
        return $mid;
    }

    /** The office, or the person who raised it, marks it resolved. */
    public static function resolve(array $v, int $id): void
    {
        $t = self::find($v, $id);
        if (!$t || $t['status'] === 'resolved') {
            throw new InvalidArgumentException('That ticket is resolved already.');
        }
        Db::run("UPDATE tickets SET status = 'resolved', resolved_at = NOW() WHERE id = ? AND status <> 'resolved'", [$id]);
        if ($v['kind'] === 'staff') {
            self::tell($t, 'The office marked your ticket "' . $t['subject'] . '" resolved. If it is not, answer it and it opens again.');
        }
    }

    /** Give a ticket to an admin who may see it (0: nobody). */
    public static function assign(array $staff, int $id, int $adminId): void
    {
        $v = self::staffViewer($staff);
        $t = self::find($v, $id);
        if (!$t) {
            throw new InvalidArgumentException('That ticket is not there.');
        }
        $name = 'nobody';
        if ($adminId > 0) {
            $a = Db::one('SELECT id, username, display_name, role FROM admin_users WHERE id = ? AND is_active = 1 AND role IN (?, ?)', [$adminId, ROLE_ADMIN, ROLE_SUPER]);
            if (!$a || !in_array($adminId, array_column(self::assignees($t), 'id'), true)) {
                throw new InvalidArgumentException('Choose an admin who may see this ticket.');
            }
            $name = (string)($a['display_name'] ?: $a['username']);
        }
        Db::run('UPDATE tickets SET assigned_to = ? WHERE id = ?', [$adminId > 0 ? $adminId : null, $id]);
        StaffAudit::log('ticket.assign', 'Ticket #' . $id . ' to ' . $name, [], $staff);
    }

    /** Admins who may be given a ticket: active, open to tickets, and not kept away from its branch. */
    public static function assignees(array $t): array
    {
        $out = [];
        foreach (Db::all('SELECT id, username, display_name, role FROM admin_users WHERE is_active = 1 AND role IN (?, ?) ORDER BY display_name, username', [ROLE_ADMIN, ROLE_SUPER]) as $a) {
            $scope = Branch::scope($a);
            if (StaffAccess::allows('people.tickets', $a) && ($scope === null || $t['branch_id'] === null || in_array((int)$t['branch_id'], $scope, true))) {
                $out[] = ['id' => (int)$a['id'], 'name' => (string)($a['display_name'] ?: $a['username'])];
            }
        }
        return $out;
    }

    private static function checkBody(string $body): void
    {
        $len = mb_strlen(trim($body));
        if ($len < 2 || $len > self::BODY_MAX) {
            throw new InvalidArgumentException('Write a message of up to ' . self::BODY_MAX . ' characters.');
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

    /** Email the person who raised it (optional kind ticket_reply); never stops the answer. */
    private static function tell(array $t, string $line): void
    {
        try {
            if ($t['raised_by'] === 'parent') {
                $to = (string)Db::value('SELECT email FROM parents WHERE id = ?', [(int)$t['parent_id']]);
                $page = 'parent/tickets.php?id=' . (int)$t['id'];
            } else {
                $to = (string)Db::value('SELECT email FROM students WHERE id = ?', [(int)$t['student_id']]);
                $page = 'student/tickets.php?id=' . (int)$t['id'];
            }
            if ($to !== '') {
                Notify::queue($to, 'ticket_reply', 'Your ticket: ' . $t['subject'], [$line], ['Open the ticket', Notify::siteUrl($page)],
                    'ticket:' . (int)$t['id'] . ':' . (int)Db::value('SELECT MAX(id) FROM ticket_messages WHERE ticket_id = ?', [(int)$t['id']]));
            }
        } catch (Throwable $e) {
            error_log('ticket email: ' . $e->getMessage());
        }
    }

    // ---- reading ------------------------------------------------------------------------------

    /** SQL true when ticket t is the viewer's. Its "?" values come from args(). */
    private static function whoSql(array $v): string
    {
        return match ($v['kind']) {
            'student' => "t.raised_by = 'student' AND t.student_id = ?",
            'parent' => "t.raised_by = 'parent' AND t.parent_id = ? AND EXISTS (SELECT 1 FROM parent_students ps_t WHERE ps_t.parent_id = t.parent_id AND ps_t.student_id = t.student_id)",
            default => self::branchSql($v['staff'] ?? null),
        };
    }

    private static function args(array $v): array
    {
        return $v['kind'] === 'staff' ? [] : [(int)$v['id']];
    }

    /** Tickets of the staff member's branches; one with no branch is everyone's. */
    private static function branchSql(?array $staff): string
    {
        $scope = Branch::scope($staff);
        return $scope === null ? '1=1' : '(t.branch_id IS NULL OR t.branch_id IN (' . implode(',', array_map('intval', $scope)) . '))';
    }

    private const COLS = "t.*, s.name AS student_name, s.roll_no, COALESCE(NULLIF(au.display_name, ''), au.username) AS assigned_name,
                          (SELECT MAX(m.created_at) FROM ticket_messages m WHERE m.ticket_id = t.id) AS last_at,
                          (SELECT m.author_kind FROM ticket_messages m WHERE m.ticket_id = t.id ORDER BY m.id DESC LIMIT 1) AS last_by,
                          (SELECT LEFT(m.body, 160) FROM ticket_messages m WHERE m.ticket_id = t.id ORDER BY m.id DESC LIMIT 1) AS last_body";

    /** One ticket the viewer may read, else null. */
    public static function find(array $v, int $id): ?array
    {
        if (!self::ready() || $id <= 0) {
            return null;
        }
        return Db::one('SELECT ' . self::COLS . ' FROM tickets t JOIN students s ON s.id = t.student_id LEFT JOIN admin_users au ON au.id = t.assigned_to
                         WHERE t.id = ? AND ' . self::whoSql($v), array_merge([$id], self::args($v)));
    }

    /** The viewer's tickets, newest first; for staff, filtered by status, category and "mine". */
    public static function list(array $v, string $status = '', string $category = '', bool $mine = false, int $limit = 200): array
    {
        if (!self::ready()) {
            return [];
        }
        $where = self::whoSql($v);
        $args = self::args($v);
        if (isset(self::STATUS[$status])) {
            $where .= ' AND t.status = ?';
            $args[] = $status;
        }
        if (isset(self::CATEGORIES[$category])) {
            $where .= ' AND t.category = ?';
            $args[] = $category;
        }
        if ($mine && $v['kind'] === 'staff') {
            $where .= ' AND t.assigned_to = ?';
            $args[] = (int)$v['id'];
        }
        return Db::all('SELECT ' . self::COLS . ' FROM tickets t JOIN students s ON s.id = t.student_id LEFT JOIN admin_users au ON au.id = t.assigned_to
                         WHERE ' . $where . " ORDER BY t.status = 'resolved', t.updated_at DESC, t.id DESC LIMIT " . max(1, min(500, $limit)), $args);
    }

    /** A ticket's messages. For a student or parent the office's are signed "The office". */
    public static function messages(array $v, array $t): array
    {
        $rows = Db::all("SELECT m.*, COALESCE(NULLIF(au.display_name, ''), au.username) AS staff_name FROM ticket_messages m
                           LEFT JOIN admin_users au ON au.id = m.author_id AND m.author_kind = 'staff'
                          WHERE m.ticket_id = ? ORDER BY m.id", [(int)$t['id']]);
        foreach ($rows as &$m) {
            $m['files'] = Homework::files($m['files']);
            $m['who'] = match ($m['author_kind']) {
                'staff' => $v['kind'] === 'staff' ? (string)($m['staff_name'] ?? 'Staff') : 'The office',
                'parent' => $v['kind'] === 'parent' ? 'You' : 'Parent of ' . $t['student_name'],
                default => $v['kind'] === 'student' ? 'You' : (string)$t['student_name'],
            };
            unset($m['staff_name']);
        }
        return $rows;
    }

    /** Who raised it, as staff see it: never a parent's contact details. */
    public static function raisedBy(array $t): string
    {
        return $t['raised_by'] === 'parent' ? 'Parent of ' . $t['student_name'] : (string)$t['student_name'];
    }

    /** One file of a message the viewer may read, else null. */
    public static function file(array $v, int $messageId, int $i): ?array
    {
        $m = self::ready() ? Db::one('SELECT * FROM ticket_messages WHERE id = ?', [$messageId]) : null;
        if (!$m || !self::find($v, (int)$m['ticket_id'])) {
            return null;
        }
        return Homework::files($m['files'])[$i] ?? null;
    }

    public static function sendFile(array $f, bool $inline): void
    {
        Homework::send($f['path'], $f['name'], $f['ext'], $inline, self::DIR);
    }

    /** Tickets waiting for the office in the staff member's branches (the menu and the bell). */
    public static function waitingCount(?array $staff = null): int
    {
        if (!self::ready()) {
            return 0;
        }
        return (int)Db::value("SELECT COUNT(*) FROM tickets t WHERE t.status = 'open' AND " . self::branchSql($staff));
    }

    /**
     * The office's figures over the last $days days, in its branches: tickets
     * raised, still waiting, and the average minutes to the first answer and
     * to resolution.
     */
    public static function stats(int $days = 30, ?array $staff = null): array
    {
        $r = Db::one("SELECT COUNT(*) AS raised, SUM(t.status <> 'resolved') AS unresolved,
                             AVG(TIMESTAMPDIFF(MINUTE, t.created_at, t.first_reply_at)) AS first_min,
                             AVG(CASE WHEN t.status = 'resolved' THEN TIMESTAMPDIFF(MINUTE, t.created_at, t.resolved_at) END) AS resolve_min
                        FROM tickets t WHERE t.created_at >= NOW() - INTERVAL " . max(1, $days) . ' DAY AND ' . self::branchSql($staff)) ?? [];
        return ['raised' => (int)($r['raised'] ?? 0), 'unresolved' => (int)($r['unresolved'] ?? 0),
            'first_min' => $r['first_min'] !== null ? (int)round((float)$r['first_min']) : null,
            'resolve_min' => $r['resolve_min'] !== null ? (int)round((float)$r['resolve_min']) : null];
    }

    /** Minutes as "3 h 20 min" or "2 days 4 h". */
    public static function span(?int $min): string
    {
        if ($min === null) {
            return '—';
        }
        if ($min < 60) {
            return $min . ' min';
        }
        if ($min < 1440) {
            return intdiv($min, 60) . ' h' . ($min % 60 ? ' ' . $min % 60 . ' min' : '');
        }
        $d = intdiv($min, 1440);
        $h = intdiv($min % 1440, 60);
        return $d . ' day' . ($d === 1 ? '' : 's') . ($h ? ' ' . $h . ' h' : '');
    }

    // ---- personal data -----------------------------------------------------------------------------

    /** A student's tickets (raised by them), or a parent's, with the messages; files by name. */
    public static function export(string $kind, int $id): array
    {
        if (!self::ready()) {
            return [];
        }
        $v = $kind === 'parent' ? ['kind' => 'parent', 'id' => $id] : ['kind' => 'student', 'id' => $id];
        $out = [];
        // Every ticket they raised, a parent's about a child no longer theirs too.
        $rows = Db::all('SELECT t.*, s.name AS student_name FROM tickets t JOIN students s ON s.id = t.student_id WHERE '
            . ($kind === 'parent' ? "t.raised_by = 'parent' AND t.parent_id = ?" : "t.raised_by = 'student' AND t.student_id = ?") . ' ORDER BY t.id', [$id]);
        foreach ($rows as $t) {
            $out[] = ['subject' => $t['subject'], 'category' => self::CATEGORIES[$t['category']] ?? $t['category'], 'status' => self::STATUS[$t['status']] ?? $t['status'],
                'raised_at' => $t['created_at'], 'messages' => array_map(static fn($m) => ['from' => $m['who'], 'at' => $m['created_at'], 'text' => $m['body'],
                    'files' => array_column($m['files'], 'name')], self::messages($v, $t))];
        }
        return $out;
    }

    /** Every ticket about a student (theirs and their parents'), with the files. */
    public static function eraseStudent(int $sid): void
    {
        if (self::ready()) {
            self::deleteTickets(array_map('intval', array_column(Db::all('SELECT id FROM tickets WHERE student_id = ?', [$sid]), 'id')));
        }
    }

    /** The tickets a parent raised, with the files. */
    public static function eraseParent(int $pid): void
    {
        if (self::ready()) {
            self::deleteTickets(array_map('intval', array_column(Db::all("SELECT id FROM tickets WHERE raised_by = 'parent' AND parent_id = ?", [$pid]), 'id')));
        }
    }

    /** Resolved tickets untouched since $cut (Retention). @return int deleted */
    public static function purgeOld(string $cut): int
    {
        if (!self::ready()) {
            return 0;
        }
        $ids = array_map('intval', array_column(Db::all("SELECT id FROM tickets WHERE status = 'resolved' AND updated_at < ?", [$cut]), 'id'));
        self::deleteTickets($ids);
        return count($ids);
    }

    /** @param list<int> $ids */
    private static function deleteTickets(array $ids): void
    {
        if (!$ids) {
            return;
        }
        $in = implode(',', $ids);
        foreach (Db::all("SELECT files FROM ticket_messages WHERE ticket_id IN ($in) AND files IS NOT NULL") as $m) {
            foreach (Homework::files($m['files']) as $f) {
                Homework::remove($f['path'], self::DIR);
            }
        }
        Db::run("DELETE FROM tickets WHERE id IN ($in)");
    }
}
