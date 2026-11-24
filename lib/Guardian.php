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
 */

declare(strict_types=1);

final class Guardian
{
    public const RELATIONS = ['mother' => 'Mother', 'father' => 'Father', 'guardian' => 'Guardian'];
    /** Children one parent account may hold. */
    public const MAX_CHILDREN = 10;

    private static ?bool $ready = null;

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
        return Db::all('SELECT p.*, ps.relation, ps.created_at AS linked_at FROM parent_students ps JOIN parents p ON p.id = ps.parent_id
                         WHERE ps.student_id = ? ORDER BY p.name', [$sid]);
    }

    /** The parents in use of these students, each once (lib/Bulk.php): id, name, email. */
    public static function ofStudents(array $sids): array
    {
        $sids = array_values(array_unique(array_filter(array_map('intval', $sids))));
        if (!$sids || !self::ready()) {
            return [];
        }
        return Db::all('SELECT DISTINCT p.id, p.name, p.email FROM parent_students ps JOIN parents p ON p.id = ps.parent_id AND p.is_active = 1
                         WHERE ps.student_id IN (' . implode(',', $sids) . ') ORDER BY p.name');
    }

    /** Every parent, for the admin's list, kept to their branches by the children's. */
    public static function all(string $q = ''): array
    {
        $sql = "SELECT p.*, GROUP_CONCAT(s.name ORDER BY s.name SEPARATOR ', ') AS children, COUNT(s.id) AS n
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
        if ($p && Db::value('SELECT 1 FROM parent_students WHERE parent_id = ? AND student_id = ?', [(int)$p['id'], $studentId])) {
            throw new InvalidArgumentException('That parent is already added to this student.');
        }
        if ($p && (int)Db::value('SELECT COUNT(*) FROM parent_students WHERE parent_id = ?', [(int)$p['id']]) >= self::MAX_CHILDREN) {
            throw new InvalidArgumentException('That parent account already has ' . self::MAX_CHILDREN . ' children.');
        }
        Db::begin();
        try {
            $pid = $p ? (int)$p['id'] : Db::insert('parents', ['name' => $name, 'email' => $email, 'phone' => $phone, 'created_by' => (int)$staff['id']]);
            Db::insert('parent_students', ['parent_id' => $pid, 'student_id' => $studentId, 'relation' => $relation, 'added_by' => (int)$staff['id']]);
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

    private static function dropIfAlone(int $parentId): void
    {
        if (!Db::value('SELECT 1 FROM parent_students WHERE parent_id = ? LIMIT 1', [$parentId])) {
            Db::run('DELETE FROM parents WHERE id = ?', [$parentId]);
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
                         WHERE ps.parent_id = ? ORDER BY s.name', [$parentId]);
    }

    /** Whether this email may get a sign-in code: a parent account in use with a child. */
    public static function canSignIn(string $email): bool
    {
        $p = self::byEmail($email);
        return $p && (int)$p['is_active'] === 1 && self::children((int)$p['id']);
    }

    public static function signIn(int $parentId): void
    {
        session_regenerate_id(true);
        $p = self::find($parentId);
        $_SESSION['parent'] = ['id' => $parentId, 'name' => (string)$p['name']];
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
    public static function requireParent(): array
    {
        $id = (int)($_SESSION['parent']['id'] ?? 0);
        $p = self::on() && $id ? self::find($id) : null;
        if (!$p || (int)$p['is_active'] !== 1 || !self::children($id)) {
            self::signOut();
            redirect('parent/login.php');
        }
        return $p;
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
            $out['classes'] = array_slice(Timetable::forStudent($sid, date('Y-m-d'), date('Y-m-d', strtotime('+6 days'))), 0, 12);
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
        // Their conversations go with them (lib/Chat.php, migration 071).
        Chat::eraseParent($parentId);
        // And their meeting bookings (lib/Ptm.php, migration 073).
        Ptm::eraseParent($parentId);
        Db::run('DELETE FROM parents WHERE id = ?', [$parentId]);
        self::signOut();
    }

    /** The parents with an email of a student, for an alert. */
    public static function emailsOf(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT p.name, p.email, p.phone FROM parent_students ps JOIN parents p ON p.id = ps.parent_id AND p.is_active = 1 WHERE ps.student_id = ?', [$sid]);
    }

    /** The parent's own data, for them to keep. */
    public static function export(int $parentId): array
    {
        $p = self::find($parentId) ?? [];
        return [
            'account' => array_intersect_key($p, array_flip(['name', 'email', 'phone', 'created_at', 'last_login_at'])),
            'children' => array_map(static fn($c) => ['name' => $c['name'], 'relation' => $c['relation']], self::children($parentId)),
            'messages' => Chat::exportParent($parentId),
            'meetings' => Ptm::exportParent($parentId),
        ];
    }
}
