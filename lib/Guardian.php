<?php

/**
 * Parents and guardians (Phase 5, migration 054). The only reader and writer
 * of parents and parent_students. ("Parent" is a word PHP keeps for itself.)
 *
 * Who may do what is decided here and nowhere else:
 * - staff with the part people.parents add a parent to a student (kept to
 *   their branches) and take one off; a parent left with no child is
 *   deleted, since there is nothing left for them to see;
 * - a parent signs in with a code sent to their email (no password), and
 *   sees only their own children, and of each child only what the child
 *   sees: attendance, homework, results the child may see, notes a teacher
 *   chose to show, notices of the child's batches, classes. Never another
 *   student, never a teacher's name on a note;
 * - a parent may delete their own account at any time.
 * Teachers never see a parent (F8): parents are personal data, admin only.
 *
 * A student may name a parent too (migration 084): at sign-up, when under 18
 * and they give a parent's email, or from their Profile. That makes the
 * parent account (or joins an existing one) with source 'student' and no
 * confirmed_at, and emails the parent. Such a link shows the parent nothing,
 * and brings them no alert, until they have signed in with the code sent to
 * that email and said they are the child's parent (confirm(), which keeps
 * their agreement in consents). Every read of what a parent sees adds
 * seenSql(). A student takes off only a parent they named themselves.
 */

declare(strict_types=1);

final class Guardian
{
    public const RELATIONS = ['mother' => 'Mother', 'father' => 'Father', 'guardian' => 'Guardian'];
    /** Children one parent account may hold. */
    public const MAX_CHILDREN = 10;
    /** Parents a student may add from their Profile in a day (each add emails someone). */
    public const STUDENT_ADDS_PER_DAY = 3;

    private static ?bool $ready = null;
    private static ?bool $confirmReady = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'parent_students'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Migration 084 there: a link says who made it and whether the parent confirmed it. */
    public static function confirmReady(): bool
    {
        if (self::$confirmReady === null) {
            try {
                self::$confirmReady = self::ready() && (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                                                                        AND TABLE_NAME = 'parent_students' AND COLUMN_NAME = 'confirmed_at'");
            } catch (PDOException $e) {
                self::$confirmReady = false;
            }
        }
        return self::$confirmReady;
    }

    /** SQL: a link the parent sees through. Before 084 every link was the institute's, so every one. */
    private static function seenSql(string $alias = 'ps'): string
    {
        return self::confirmReady() ? " AND $alias.confirmed_at IS NOT NULL" : '';
    }

    /** The link's source and confirmation, as columns, before 084 too. */
    private static function stateCols(string $alias = 'ps'): string
    {
        return self::confirmReady() ? ", $alias.source, $alias.confirmed_at" : ", 'staff' AS source, $alias.created_at AS confirmed_at";
    }

    /** Open to parents: the feature on and the tables there. */
    public static function on(): bool
    {
        return self::ready() && Features::on('parents');
    }

    public static function find(int $id): ?array
    {
        return $id > 0 ? Db::one('SELECT * FROM parents WHERE id = ?', [$id]) : null;
    }

    public static function byEmail(string $email): ?array
    {
        return Db::one('SELECT * FROM parents WHERE email = ?', [mb_strtolower(trim($email))]);
    }

    /** The parents of one student, for staff. */
    public static function forStudent(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT p.*, ps.relation, ps.created_at AS linked_at' . self::stateCols() . ' FROM parent_students ps JOIN parents p ON p.id = ps.parent_id
                         WHERE ps.student_id = ? ORDER BY p.name', [$sid]);
    }

    /** A student's parents who see them, with an account in use: id and name (lib/Chat.php). */
    public static function parentsOf(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT p.id, p.name FROM parent_students ps JOIN parents p ON p.id = ps.parent_id AND p.is_active = 1
                         WHERE ps.student_id = ?' . self::seenSql() . ' ORDER BY p.name', [$sid]);
    }

    /** The parents in use of these students, each once (lib/Bulk.php): id, name, email. */
    public static function ofStudents(array $sids): array
    {
        $sids = array_values(array_unique(array_filter(array_map('intval', $sids))));
        if (!$sids || !self::ready()) {
            return [];
        }
        return Db::all('SELECT DISTINCT p.id, p.name, p.email FROM parent_students ps JOIN parents p ON p.id = ps.parent_id AND p.is_active = 1
                         WHERE ps.student_id IN (' . implode(',', $sids) . ')' . self::seenSql() . ' ORDER BY p.name');
    }

    /** Every parent, for the admin's list, kept to their branches by the children's. */
    public static function all(string $q = ''): array
    {
        // A child who named this parent, not yet confirmed by them, is marked.
        $child = self::confirmReady() ? "CONCAT(s.name, IF(ps.confirmed_at IS NULL, ' (waiting for the parent)', ''))" : 's.name';
        $sql = "SELECT p.*, GROUP_CONCAT($child ORDER BY s.name SEPARATOR ', ') AS children, COUNT(s.id) AS n
                  FROM parents p JOIN parent_students ps ON ps.parent_id = p.id JOIN students s ON s.id = ps.student_id AND s.deleted_at IS NULL
                 WHERE 1=1" . Branch::andStudentIn('ps.student_id');
        $args = [];
        $q = trim($q);
        if ($q !== '') {
            $sql .= ' AND (p.name LIKE ? OR p.email LIKE ? OR s.name LIKE ? OR s.roll_no LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($args, $like, $like, $like, $like);
        }
        return Db::all($sql . ' GROUP BY p.id ORDER BY p.name LIMIT 500', $args);
    }

    /**
     * Add a parent to a student: the parent account with that email, or a
     * new one. Sends the parent an email saying how to sign in.
     *
     * @throws InvalidArgumentException with a message for the form
     */
    public static function link(array $staff, int $studentId, array $in): int
    {
        $s = Db::one('SELECT id, name, branch_id FROM students WHERE id = ? AND deleted_at IS NULL', [$studentId]);
        if (!$s || !Branch::allowsStudent($studentId)) {
            throw new InvalidArgumentException('That student is not one you can change.');
        }
        try {
            $name = Validate::name((string)($in['name'] ?? ''));
            $email = (string)Validate::email((string)($in['email'] ?? ''), true);
            $phone = Validate::phone((string)($in['phone'] ?? ''), false);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage());
        }
        $relation = isset(self::RELATIONS[$in['relation'] ?? '']) ? (string)$in['relation'] : 'guardian';
        $email = mb_strtolower($email);
        $p = self::byEmail($email);
        $have = $p ? Db::one('SELECT 1 AS here' . self::stateCols() . ' FROM parent_students ps WHERE ps.parent_id = ? AND ps.student_id = ?', [(int)$p['id'], $studentId]) : null;
        if ($have && $have['confirmed_at'] === null) {
            // A parent the student named who has not confirmed yet: the institute vouches for them now.
            Db::run('UPDATE parent_students SET confirmed_at = NOW(), relation = ?, added_by = ? WHERE parent_id = ? AND student_id = ?',
                [$relation, (int)$staff['id'], (int)$p['id'], $studentId]);
            if ($p['created_by'] === null && $p['last_login_at'] === null) {
                // Made from the student's word and never signed in: its name is a stand-in.
                Db::update('parents', ['name' => $name] + ($phone !== null && !$p['phone'] ? ['phone' => $phone] : []), 'id = ?', [(int)$p['id']]);
            }
            StaffAudit::log('parent.confirm', $name . ' → ' . $s['name'], ['relation' => $relation], $staff);
            return (int)$p['id'];
        }
        if ($have) {
            throw new InvalidArgumentException('That parent is already added to this student.');
        }
        if ($p && (int)Db::value('SELECT COUNT(*) FROM parent_students WHERE parent_id = ?', [(int)$p['id']]) >= self::MAX_CHILDREN) {
            throw new InvalidArgumentException('That parent account already has ' . self::MAX_CHILDREN . ' children.');
        }
        Db::begin();
        try {
            $pid = $p ? (int)$p['id'] : Db::insert('parents', ['name' => $name, 'email' => $email, 'phone' => $phone, 'created_by' => (int)$staff['id']]);
            Db::insert('parent_students', ['parent_id' => $pid, 'student_id' => $studentId, 'relation' => $relation, 'added_by' => (int)$staff['id']]
                + (self::confirmReady() ? ['source' => 'staff', 'confirmed_at' => date('Y-m-d H:i:s')] : []));
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        StaffAudit::log('parent.link', $name . ' → ' . $s['name'], ['relation' => $relation], $staff);
        try {
            Notify::parentInvite($email, $name, (string)$s['name']);
        } catch (Throwable $e) {
            error_log('parent invite: ' . $e->getMessage());
        }
        return $pid;
    }

    /** Take a parent off a student; a parent left with no child is deleted. */
    public static function unlink(array $staff, int $parentId, int $studentId): void
    {
        if (!Branch::allowsStudent($studentId)) {
            throw new InvalidArgumentException('That student is not one you can change.');
        }
        $p = self::find($parentId);
        $s = Db::value('SELECT name FROM students WHERE id = ?', [$studentId]);
        if (!$p || !Db::run('DELETE FROM parent_students WHERE parent_id = ? AND student_id = ?', [$parentId, $studentId])->rowCount()) {
            throw new InvalidArgumentException('That parent is not added to this student.');
        }
        self::dropIfAlone($parentId);
        StaffAudit::log('parent.unlink', $p['name'] . ' → ' . $s, [], $staff);
    }

    /** Deleted when no child is left. Returns whether the account is still there. */
    private static function dropIfAlone(int $parentId): bool
    {
        if (Db::value('SELECT 1 FROM parent_students WHERE parent_id = ? LIMIT 1', [$parentId])) {
            return true;
        }
        self::wipe($parentId);
        return false;
    }

    /**
     * Deletes a parent account and everything kept only for it: its
     * conversations, meeting bookings, tickets and survey record. One path for
     * the parent deleting themselves and for an account left with no child,
     * so the two never drift apart (no foreign key reaches these from parents).
     */
    private static function wipe(int $parentId): void
    {
        // Their conversations (lib/Chat.php, migration 071) and meeting bookings (lib/Ptm.php, 073).
        Chat::eraseParent($parentId);
        Ptm::eraseParent($parentId);
        // Their tickets, and whom a survey was answered by (migration 086).
        Ticket::eraseParent($parentId);
        Survey::erase('p', $parentId);
        $email = (string)Db::value('SELECT email FROM parents WHERE id = ?', [$parentId]);
        Db::run('DELETE FROM parents WHERE id = ?', [$parentId]);
        // Their agreements for their children keep the fact and the date, not who they were.
        if ($email !== '') {
            Consent::withdrawParent($email);
        }
    }

    /** A student's account erased: off every parent; parents left alone deleted. */
    public static function eraseStudent(int $studentId): void
    {
        if (!self::ready()) {
            return;
        }
        $parents = array_map('intval', array_column(Db::all('SELECT parent_id FROM parent_students WHERE student_id = ?', [$studentId]), 'parent_id'));
        Db::run('DELETE FROM parent_students WHERE student_id = ?', [$studentId]);
        foreach ($parents as $pid) {
            self::dropIfAlone($pid);
        }
    }

    // ---- the parent's side ---------------------------------------------------------------

    /** The children a parent sees: accounts still in use. */
    public static function children(int $parentId): array
    {
        return Db::all('SELECT s.id, s.name, s.roll_no, s.account_type, s.signup_source, ps.relation FROM parent_students ps
                          JOIN students s ON s.id = ps.student_id AND s.deleted_at IS NULL AND s.is_active = 1
                         WHERE ps.parent_id = ?' . self::seenSql() . ' ORDER BY s.name', [$parentId]);
    }

    /** The children who named this parent and wait for them to confirm (migration 084). */
    public static function pending(int $parentId): array
    {
        if (!self::confirmReady()) {
            return [];
        }
        return Db::all('SELECT s.id, s.name, ps.relation, ps.created_at FROM parent_students ps
                          JOIN students s ON s.id = ps.student_id AND s.deleted_at IS NULL AND s.is_active = 1
                         WHERE ps.parent_id = ? AND ps.confirmed_at IS NULL ORDER BY ps.created_at, s.name', [$parentId]);
    }

    /** Whether this email may get a sign-in code: a parent account in use with a child, confirmed or waiting. */
    public static function canSignIn(string $email): bool
    {
        $p = self::byEmail($email);
        return $p && (int)$p['is_active'] === 1 && (self::children((int)$p['id']) || self::pending((int)$p['id']));
    }

    public static function signIn(int $parentId): void
    {
        session_regenerate_id(true);
        $p = self::find($parentId);
        $_SESSION['parent'] = ['id' => $parentId, 'name' => (string)$p['name']];
        SignInNews::arm('parent');
        Db::update('parents', ['last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [$parentId]);
    }

    public static function signOut(): void
    {
        unset($_SESSION['parent'], $_SESSION['parent_code']);
    }

    /**
     * The signed-in parent, read again on every page so a parent taken off
     * by staff, or the feature switched off, is out at once.
     */
    public static function requireParent(bool $confirmPage = false): array
    {
        $id = (int)($_SESSION['parent']['id'] ?? 0);
        $p = self::on() && $id ? self::find($id) : null;
        if (!$p || (int)$p['is_active'] !== 1) {
            self::signOut();
            redirect('parent/login.php');
        }
        if (!self::children($id)) {
            // Only children waiting for them: nothing is shown until they confirm one.
            if (!self::pending($id)) {
                self::signOut();
                redirect('parent/login.php');
            }
            if (!$confirmPage) {
                redirect('parent/confirm.php');
            }
        }
        return $p;
    }

    /** Where a parent goes after signing in: to confirm a child who named them, else their page. */
    public static function landing(int $parentId): string
    {
        return self::pending($parentId) ? 'parent/confirm.php' : 'parent/index.php';
    }

    /**
     * The parent says a child who named them is theirs, and agrees for them.
     *
     * @throws RuntimeException with a message for the page
     */
    public static function confirm(int $parentId, int $studentId, string $relation, string $name): void
    {
        $p = self::find($parentId);
        if (!$p || !in_array($studentId, array_map('intval', array_column(self::pending($parentId), 'id')), true)) {
            throw new RuntimeException('That student is not waiting for you to confirm.');
        }
        $name = Validate::name($name);
        $relation = isset(self::RELATIONS[$relation]) ? $relation : 'guardian';
        Db::begin();
        try {
            Db::run('UPDATE parent_students SET confirmed_at = NOW(), relation = ? WHERE parent_id = ? AND student_id = ? AND confirmed_at IS NULL',
                [$relation, $parentId, $studentId]);
            if ($name !== (string)$p['name']) {
                Db::update('parents', ['name' => $name], 'id = ?', [$parentId]);
                $p['name'] = $name;
            }
            Consent::recordParent($p, $studentId);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        $_SESSION['parent']['name'] = $name;
        $_SESSION['parent']['child'] = $studentId;
    }

    /**
     * Not their child: the link goes, and the account with it when nothing
     * else is left. Returns whether the account is still there.
     */
    public static function decline(int $parentId, int $studentId): bool
    {
        if (!self::confirmReady()) {
            return true;
        }
        Db::run('DELETE FROM parent_students WHERE parent_id = ? AND student_id = ? AND confirmed_at IS NULL', [$parentId, $studentId]);
        $left = self::dropIfAlone($parentId);
        if (!$left) {
            self::signOut();
        }
        return $left;
    }

    // ---- the student names a parent (migration 084) ----------------------------------------

    /** A thrown code: the two are joined already. */
    private const ALREADY = 409;

    /**
     * A student under 18 gave a parent's email when agreeing (lib/Consent.php):
     * that parent's account, made or found, is joined to them as theirs to
     * confirm, and emailed. Never stops the student: false when nothing was
     * joined (the feature off, a bad address, an account full or switched
     * off), and the caller then sends the plain notice.
     */
    public static function fromStudent(int $studentId, string $email, ?string $phone = null): bool
    {
        if (!self::on() || !self::confirmReady()) {
            return false;
        }
        try {
            $email = (string)Validate::email($email, true);
            $phone = $phone !== null && $phone !== '' ? Validate::phone($phone, true) : null;
        } catch (RuntimeException $e) {
            return false;
        }
        try {
            self::joinByStudent($studentId, $email, $phone);
            return true;
        } catch (RuntimeException $e) {
            return $e->getCode() === self::ALREADY;
        }
    }

    /**
     * The student adds a parent from their Profile.
     *
     * @throws RuntimeException with a message for the page
     */
    public static function studentAdd(int $studentId, array $in): void
    {
        if (!self::on() || !self::confirmReady()) {
            throw new RuntimeException('Parent accounts are not open here.');
        }
        $email = (string)Validate::email((string)($in['email'] ?? ''), true);
        $phone = Validate::phone((string)($in['phone'] ?? ''), false);
        $key = 'parentadd:' . $studentId;
        if ((int)Db::value('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND attempted_at >= NOW() - INTERVAL 1 DAY', [$key]) >= self::STUDENT_ADDS_PER_DAY) {
            throw new RuntimeException('You have added ' . self::STUDENT_ADDS_PER_DAY . ' parents today. You can add another tomorrow.');
        }
        try {
            self::joinByStudent($studentId, $email, $phone);
        } catch (RuntimeException $e) {
            throw new RuntimeException($e->getCode() === self::ALREADY ? 'That parent is already added.' : $e->getMessage());
        }
        // Counted once it emailed someone, so a refused address costs nothing.
        Db::insert('login_attempts', ['username' => $key, 'ip_address' => client_ip()]);
    }

    /**
     * Take off a parent the student named. One the institute added stays.
     *
     * @throws RuntimeException with a message for the page
     */
    public static function studentRemove(int $studentId, int $parentId): void
    {
        if (!self::confirmReady() || !Db::run("DELETE FROM parent_students WHERE parent_id = ? AND student_id = ? AND source = 'student'", [$parentId, $studentId])->rowCount()) {
            throw new RuntimeException('Only a parent you added yourself can be taken off here. For one the institute added, please ask the institute.');
        }
        self::dropIfAlone($parentId);
    }

    /** @throws RuntimeException */
    private static function joinByStudent(int $studentId, string $email, ?string $phone): void
    {
        $s = Db::one('SELECT id, name FROM students WHERE id = ? AND deleted_at IS NULL AND is_active = 1', [$studentId]);
        if (!$s) {
            throw new RuntimeException('That account is not open.');
        }
        $email = mb_strtolower($email);
        $p = self::byEmail($email);
        if ($p && Db::value('SELECT 1 FROM parent_students WHERE parent_id = ? AND student_id = ?', [(int)$p['id'], $studentId])) {
            throw new RuntimeException('That parent is already added.', self::ALREADY);
        }
        if ($p && ((int)$p['is_active'] !== 1
                || (int)Db::value('SELECT COUNT(*) FROM parent_students WHERE parent_id = ?', [(int)$p['id']]) >= self::MAX_CHILDREN)) {
            throw new RuntimeException('That email cannot be added. Please ask the institute.');
        }
        Db::begin();
        try {
            // Their own name is asked when they confirm; until then the account says whose parent it is.
            $pid = $p ? (int)$p['id'] : Db::insert('parents', ['name' => mb_substr('Parent of ' . $s['name'], 0, 80), 'email' => $email, 'phone' => $phone]);
            Db::insert('parent_students', ['parent_id' => $pid, 'student_id' => $studentId, 'relation' => 'guardian', 'source' => 'student']);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        try {
            Notify::parentAdded($email, (string)$s['name'], $studentId);
        } catch (Throwable $e) {
            error_log('parent added email: ' . $e->getMessage());
        }
    }

    /** "a•••@gmail.com": enough for a student to know which address, no more. */
    public static function maskEmail(string $email): string
    {
        [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($user, 0, 1) . '•••' . ($domain !== '' ? '@' . $domain : '');
    }

    /** One child of this parent, or null. */
    public static function child(int $parentId, int $studentId): ?array
    {
        foreach (self::children($parentId) as $c) {
            if ((int)$c['id'] === $studentId) {
                return $c;
            }
        }
        return null;
    }

    /**
     * What a parent sees of one child: only what the child sees.
     *
     * @return array<string, mixed>
     */
    public static function overview(int $sid): array
    {
        $out = ['batches' => Batch::namesOf($sid), 'attendance' => [], 'classes' => [], 'homework' => [], 'papers' => [], 'offline' => [], 'reports' => [], 'notes' => [], 'notices' => []];
        if (Features::on('attendance') && Attendance::ready()) {
            $out['attendance'] = Attendance::studentSummary($sid);
            $out['absences'] = Db::all("SELECT cs.class_date, cs.batch_id, b.name AS batch_name, sa.status
                                          FROM student_attendance sa JOIN class_sessions cs ON cs.id = sa.session_id JOIN batches b ON b.id = cs.batch_id
                                         WHERE sa.student_id = ? AND sa.status IN ('absent','late') ORDER BY cs.class_date DESC LIMIT 10", [$sid]);
        }
        if (Features::on('timetable') && Timetable::ready()) {
            // The last three days too, so a class just held shows what was taught and the child's mark.
            $from = date('Y-m-d', strtotime('-3 days'));
            $to = date('Y-m-d', strtotime('+6 days'));
            $out['classes'] = array_slice(Timetable::forStudent($sid, $from, $to), 0, 16);
            $out['class_marks'] = Features::on('attendance') ? Attendance::studentMarks($sid, $from, $to) : [];
        }
        if (Features::on('homework') && Homework::ready()) {
            $out['homework'] = array_slice(Homework::forStudent($sid), 0, 12);
        }
        if (get_setting('show_result_to_student') === '1') {
            $out['papers'] = Db::all("SELECT a.* FROM quiz_attempts a
                                       WHERE a.student_id = ? AND a.status <> 'in_progress' AND a.mode <> 'daily' AND " . Attempt::shownSql('a') . '
                                       ORDER BY a.started_at DESC LIMIT 15', [$sid]);
        }
        // Tests sat on paper (migration 058): published ones only, as the child sees them.
        if (Features::on('offline_tests')) {
            $out['offline'] = OfflineTest::forStudent($sid, false, 15);
        }
        // Badges (migration 082), as the child sees them.
        $out['badges'] = Badges::on() ? Badges::earned($sid) : [];
        // Published report cards (migration 060).
        if (Features::on('report_cards')) {
            $out['reports'] = ReportCard::forStudent($sid);
        }
        try {
            $out['notes'] = Db::all('SELECT body, created_at FROM teacher_feedback WHERE student_id = ? AND show_student = 1 ORDER BY id DESC LIMIT 5', [$sid]);
        } catch (PDOException $e) {
        }
        $batches = Batch::idsOf($sid) ?: [0];
        $out['notices'] = Db::all('SELECT title, body, created_at FROM announcements
                                    WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > NOW())
                                      AND (batch_id IS NULL OR batch_id IN (' . implode(',', array_fill(0, count($batches), '?')) . '))
                                    ORDER BY created_at DESC LIMIT 5', $batches);
        return $out;
    }

    /** The parent deletes their own account. */
    public static function deleteSelf(int $parentId): void
    {
        self::wipe($parentId);
        self::signOut();
    }

    /** The parents with an email of a student, for an alert. */
    public static function emailsOf(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT p.name, p.email, p.phone FROM parent_students ps JOIN parents p ON p.id = ps.parent_id AND p.is_active = 1 WHERE ps.student_id = ?' . self::seenSql(), [$sid]);
    }

    /** The parent's own data, for them to keep. */
    public static function export(int $parentId): array
    {
        $p = self::find($parentId) ?? [];
        return [
            'account' => array_intersect_key($p, array_flip(['name', 'email', 'phone', 'created_at', 'last_login_at'])),
            'children' => array_map(static fn($c) => ['name' => $c['name'], 'relation' => $c['relation']], self::children($parentId)),
            'waiting_to_confirm' => array_map(static fn($c) => ['name' => $c['name'], 'named_you_on' => $c['created_at']], self::pending($parentId)),
            'messages' => Chat::exportParent($parentId),
            'meetings' => Ptm::exportParent($parentId),
            'tickets' => Ticket::export('parent', $parentId),
            'surveys_answered' => Survey::export('p', $parentId),
        ];
    }
}
