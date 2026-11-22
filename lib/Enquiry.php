<?php

/**
 * Enquiries, follow-up and admission (Phase 7, migration 056): the
 * institute's CRM. The only reader and writer of enquiries and
 * enquiry_notes.
 *
 * Rules kept here and nowhere else:
 * - staff with the part people.enquiries, kept to their branches (an
 *   enquiry of no branch is everyone's); teachers never see one;
 * - every change of state is a note on the enquiry's story; "lost" needs
 *   a reason;
 * - admitting makes the student account (Student::save(), a password shown
 *   once) and, if a parent's email is given, the parent (Guardian::link());
 *   an admitted enquiry keeps the link to the account;
 * - an enquiry not admitted is personal data of someone who is not a
 *   student: Retention deletes it after Privacy::ENQUIRY_MONTHS.
 */

declare(strict_types=1);

final class Enquiry
{
    public const SOURCES = ['walk_in' => 'Walk-in', 'phone' => 'Phone call', 'website' => 'Website', 'contact_form' => 'Contact page',
        'referral' => 'Referral', 'social' => 'Social media', 'other' => 'Other'];
    public const STATUS = ['new' => 'New', 'contacted' => 'Contacted', 'follow_up' => 'Follow-up', 'demo' => 'Demo class', 'admitted' => 'Admitted', 'lost' => 'Lost'];
    /** States still being worked on. */
    public const OPEN = ['new', 'contacted', 'follow_up', 'demo'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enquiry_notes'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('crm');
    }

    /** SQL: enquiries the admin may see (their branches, and those of no branch). */
    private static function scopeSql(string $alias = 'e'): string
    {
        $scope = Branch::scope();
        if ($scope === null) {
            return '';
        }
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        return " AND ($a.branch_id IS NULL OR $a.branch_id IN (" . implode(',', array_map('intval', $scope)) . '))';
    }

    /**
     * Enquiries a message to many reaches (lib/Bulk.php), in the admin's
     * branches: one state, or '' for every one still open (not admitted, not lost).
     */
    public static function forBulk(string $status = ''): array
    {
        if (!self::ready()) {
            return [];
        }
        if ($status === '') {
            return Db::all("SELECT e.id, e.name, e.email FROM enquiries e WHERE e.status NOT IN ('admitted', 'lost')" . self::scopeSql('e'));
        }
        return Db::all('SELECT e.id, e.name, e.email FROM enquiries e WHERE e.status = ?' . self::scopeSql('e'), [$status]);
    }

    public static function find(int $id): ?array
    {
        $e = $id > 0 ? Db::one('SELECT e.*, b.name AS batch_name, au.display_name AS assigned_name, s.name AS student_name, s.roll_no
                                  FROM enquiries e LEFT JOIN batches b ON b.id = e.batch_id LEFT JOIN admin_users au ON au.id = e.assigned_to
                                  LEFT JOIN students s ON s.id = e.student_id WHERE e.id = ?' . self::scopeSql('e'), [$id]) : null;
        return $e ?: null;
    }

    /**
     * The list: by state ('open' for every open one, 'due' for follow-ups due
     * today or earlier), source and words.
     */
    public static function list(string $state = 'open', string $source = '', string $q = ''): array
    {
        $sql = 'SELECT e.*, b.name AS batch_name, au.display_name AS assigned_name,
                       (SELECT MAX(n.created_at) FROM enquiry_notes n WHERE n.enquiry_id = e.id) AS last_note_at
                  FROM enquiries e LEFT JOIN batches b ON b.id = e.batch_id LEFT JOIN admin_users au ON au.id = e.assigned_to
                 WHERE 1=1' . self::scopeSql('e');
        $args = [];
        if ($state === 'open') {
            $sql .= " AND e.status IN ('new','contacted','follow_up','demo')";
        } elseif ($state === 'due') {
            $sql .= " AND e.status IN ('new','contacted','follow_up','demo') AND e.next_follow_up IS NOT NULL AND e.next_follow_up <= CURDATE()";
        } elseif (isset(self::STATUS[$state])) {
            $sql .= ' AND e.status = ?';
            $args[] = $state;
        }
        if (isset(self::SOURCES[$source])) {
            $sql .= ' AND e.source = ?';
            $args[] = $source;
        }
        $q = trim($q);
        if ($q !== '') {
            $sql .= ' AND (e.name LIKE ? OR e.phone LIKE ? OR e.email LIKE ? OR e.course LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($args, $like, $like, $like, $like);
        }
        return Db::all($sql . ' ORDER BY (e.next_follow_up IS NULL), e.next_follow_up, e.created_at DESC LIMIT 1000', $args);
    }

    /** How many enquiries in each state, and follow-ups due, for the page's counts. */
    public static function counts(): array
    {
        $out = array_fill_keys(array_keys(self::STATUS), 0);
        foreach (Db::all('SELECT e.status, COUNT(*) AS n FROM enquiries e WHERE 1=1' . self::scopeSql('e') . ' GROUP BY e.status') as $r) {
            $out[$r['status']] = (int)$r['n'];
        }
        $out['due'] = self::dueCount();
        return $out;
    }

    public static function dueCount(): int
    {
        return (int)Db::value("SELECT COUNT(*) FROM enquiries e WHERE e.status IN ('new','contacted','follow_up','demo')
                                AND e.next_follow_up IS NOT NULL AND e.next_follow_up <= CURDATE()" . self::scopeSql('e'));
    }

    /** @return array<string, mixed> the columns a form sets */
    private static function fields(array $in): array
    {
        try {
            $name = Validate::name((string)($in['name'] ?? ''));
            $phone = Validate::phone((string)($in['phone'] ?? ''), false);
            $email = Validate::email((string)($in['email'] ?? ''), false);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage());
        }
        if ($phone === null && $email === null) {
            throw new InvalidArgumentException('Give a mobile number or an email, so the person can be reached.');
        }
        $course = trim((string)($in['course'] ?? ''));
        if ($course !== '' && !Course::exists($course)) {
            throw new InvalidArgumentException('Choose a course from the list.');
        }
        $batch = (int)($in['batch_id'] ?? 0);
        if ($batch > 0) {
            $b = Batch::find($batch);
            if (!$b || !Branch::allows($b['branch_id'] !== null ? (int)$b['branch_id'] : null)) {
                throw new InvalidArgumentException('Choose one of your batches.');
            }
        }
        $follow = trim((string)($in['next_follow_up'] ?? ''));
        $f = $follow !== '' ? DateTime::createFromFormat('!Y-m-d', $follow) : null;
        if ($follow !== '' && !$f) {
            throw new InvalidArgumentException('Choose the follow-up day from the calendar.');
        }
        $assigned = (int)($in['assigned_to'] ?? 0);
        if ($assigned > 0 && !Db::value("SELECT 1 FROM admin_users WHERE id = ? AND is_active = 1 AND role IN ('admin','superadmin')", [$assigned])) {
            $assigned = 0;
        }
        $parent = trim((string)($in['parent_name'] ?? ''));
        return [
            'name' => $name, 'phone' => $phone, 'email' => $email !== null ? mb_strtolower($email) : null,
            'parent_name' => $parent !== '' ? mb_substr($parent, 0, 80) : null,
            'course' => $course !== '' ? $course : null, 'batch_id' => $batch > 0 ? $batch : null,
            'source' => isset(self::SOURCES[$in['source'] ?? '']) ? (string)$in['source'] : 'walk_in',
            'next_follow_up' => $f ? $f->format('Y-m-d') : null,
            'assigned_to' => $assigned > 0 ? $assigned : null,
        ];
    }

    /** A new enquiry; its branch is the batch's, else the admin's first. */
    public static function create(array $staff, array $in, ?int $messageId = null): int
    {
        $row = self::fields($in);
        $branch = null;
        if ($row['batch_id']) {
            $branch = Batch::find((int)$row['batch_id'])['branch_id'] ?? null;
        } elseif (($scope = Branch::scope()) !== null) {
            $branch = $scope[0] ?? null;
        }
        $id = Db::insert('enquiries', $row + ['branch_id' => $branch, 'created_by' => (int)$staff['id'], 'contact_message_id' => $messageId]);
        $note = trim((string)($in['note'] ?? ''));
        if ($note !== '') {
            self::note($staff, $id, $note, 'note');
        }
        return $id;
    }

    /** Make an enquiry from a Contact page message, once per message. */
    public static function fromMessage(array $staff, int $messageId): int
    {
        $m = ContactMessage::find($messageId);
        if (!$m) {
            throw new InvalidArgumentException('That message is not there.');
        }
        if ($id = (int)Db::value('SELECT id FROM enquiries WHERE contact_message_id = ?', [$messageId])) {
            return $id;
        }
        $phone = preg_replace('/\D/', '', (string)$m['phone']);
        return self::create($staff, [
            'name' => (string)$m['name'], 'email' => (string)$m['email'], 'phone' => strlen($phone) >= 10 ? substr($phone, -10) : '',
            'source' => 'contact_form', 'next_follow_up' => date('Y-m-d'), 'note' => 'From the Contact page: ' . mb_substr((string)$m['message'], 0, 1500),
        ], $messageId);
    }

    public static function update(array $staff, int $id, array $in): void
    {
        $e = self::find($id);
        if (!$e) {
            throw new InvalidArgumentException('That enquiry is not one you can change.');
        }
        Db::update('enquiries', self::fields($in), 'id = ?', [$id]);
    }

    /** A note, a call, or (from setStatus) a change of state, on the enquiry's story. */
    public static function note(array $staff, int $id, string $body, string $kind = 'note'): void
    {
        $body = trim($body);
        if ($body === '' || !self::find($id)) {
            throw new InvalidArgumentException('Write the note first.');
        }
        Db::insert('enquiry_notes', ['enquiry_id' => $id, 'kind' => in_array($kind, ['note', 'call', 'status'], true) ? $kind : 'note',
            'body' => mb_substr($body, 0, 2000), 'staff_id' => (int)$staff['id']]);
        // A call or a note is contact made. Any note keeps the enquiry from the clean-up (Retention).
        if ($kind !== 'status') {
            Db::run("UPDATE enquiries SET status = 'contacted' WHERE id = ? AND status = 'new'", [$id]);
        }
        Db::run('UPDATE enquiries SET updated_at = NOW() WHERE id = ?', [$id]);
    }

    /**
     * Move an enquiry on: contacted, follow-up (with its day), demo class
     * (with its time), or lost (with a reason). Admission is admit().
     */
    public static function setStatus(array $staff, int $id, string $status, array $in = []): void
    {
        $e = self::find($id);
        if (!$e) {
            throw new InvalidArgumentException('That enquiry is not one you can change.');
        }
        if ($e['status'] === 'admitted') {
            throw new InvalidArgumentException('This enquiry is already admitted.');
        }
        if (!isset(self::STATUS[$status]) || $status === 'admitted') {
            throw new InvalidArgumentException('Choose what happened.');
        }
        $row = ['status' => $status];
        $say = self::STATUS[$status];
        if ($status === 'follow_up') {
            $d = DateTime::createFromFormat('!Y-m-d', (string)($in['next_follow_up'] ?? ''));
            if (!$d) {
                throw new InvalidArgumentException('Choose the day to follow up.');
            }
            $row['next_follow_up'] = $d->format('Y-m-d');
            $say .= ' on ' . $d->format('j M Y');
        } elseif ($status === 'demo') {
            $d = DateTime::createFromFormat('Y-m-d\TH:i', (string)($in['demo_at'] ?? ''));
            if (!$d) {
                throw new InvalidArgumentException('Choose the day and time of the demo class.');
            }
            $row['demo_at'] = $d->format('Y-m-d H:i:00');
            $row['next_follow_up'] = $d->format('Y-m-d');
            $say .= ' on ' . $d->format('j M Y, g:i a');
        } elseif ($status === 'lost') {
            $why = mb_substr(trim((string)($in['lost_reason'] ?? '')), 0, 200);
            if ($why === '') {
                throw new InvalidArgumentException('Say why the enquiry was lost (fees, distance, joined elsewhere...).');
            }
            $row['lost_reason'] = $why;
            $row['next_follow_up'] = null;
            $say .= ': ' . $why;
        }
        Db::update('enquiries', $row, 'id = ?', [$id]);
        self::note($staff, $id, $say, 'status');
    }

    /**
     * Admit: make the student account (a password to give them, shown once)
     * and, with a parent's email, the parent account.
     *
     * @return array{student_id:int, password:string}
     */
    public static function admit(array $staff, int $id, array $in): array
    {
        $e = self::find($id);
        if (!$e) {
            throw new InvalidArgumentException('That enquiry is not one you can change.');
        }
        if ($e['status'] === 'admitted') {
            throw new InvalidArgumentException('This enquiry is already admitted.');
        }
        $batch = (int)($in['batch_id'] ?? 0);
        $b = $batch > 0 ? Batch::find($batch) : null;
        if (!$b || !Branch::allows($b['branch_id'] !== null ? (int)$b['branch_id'] : null)) {
            throw new InvalidArgumentException('Choose the batch the student joins.');
        }
        $password = substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(9))), 0, 10);
        try {
            $sid = Student::save(0, ['roll_no' => (string)($in['roll_no'] ?? ''), 'name' => $e['name'], 'phone' => $e['phone'], 'email' => $e['email'],
                'batch_id' => $batch, 'is_active' => 1] + ($b['branch_id'] !== null ? ['branch_id' => (int)$b['branch_id']] : []), $password);
        } catch (RuntimeException $ex) {
            throw new InvalidArgumentException(error_text($ex));
        }
        Db::update('enquiries', ['status' => 'admitted', 'student_id' => $sid, 'batch_id' => $batch, 'next_follow_up' => null], 'id = ?', [$id]);
        // Today is the admission: its number and date (migration 068).
        StudentRecord::admit($sid);
        self::note($staff, $id, 'Admitted to ' . $b['name'] . ', roll number ' . Db::value('SELECT roll_no FROM students WHERE id = ?', [$sid]), 'status');
        $pEmail = trim((string)($in['parent_email'] ?? ''));
        if ($pEmail !== '' && Guardian::ready()) {
            try {
                Guardian::link($staff, $sid, ['name' => (string)($in['parent_name'] ?? $e['parent_name'] ?? ''), 'email' => $pEmail,
                    'phone' => (string)($in['parent_phone'] ?? ''), 'relation' => (string)($in['relation'] ?? 'guardian')]);
            } catch (InvalidArgumentException $ex) {
                self::note($staff, $id, 'The parent account was not made: ' . $ex->getMessage(), 'note');
            }
        }
        StaffAudit::log('enquiry.admit', $e['name'] . ' → ' . $b['name'], ['enquiry' => $id, 'student' => $sid], $staff);
        return ['student_id' => $sid, 'password' => $password];
    }

    /** Delete an enquiry (spam, a mistake). Not an admitted one: it is the account's history. */
    public static function delete(array $staff, int $id): void
    {
        $e = self::find($id);
        if (!$e || $e['status'] === 'admitted') {
            throw new InvalidArgumentException('That enquiry cannot be deleted.');
        }
        Db::run('DELETE FROM enquiries WHERE id = ?', [$id]);
        StaffAudit::log('enquiry.delete', (string)$e['name'], ['status' => $e['status']], $staff);
    }

    public static function notes(int $id): array
    {
        return Db::all('SELECT n.*, au.display_name AS staff_name FROM enquiry_notes n LEFT JOIN admin_users au ON au.id = n.staff_id
                         WHERE n.enquiry_id = ? ORDER BY n.id DESC', [$id]);
    }

    /** Enquiries made and admitted in a span, for the page's numbers. */
    public static function funnel(string $from, string $to): array
    {
        $r = Db::one("SELECT COUNT(*) AS made, SUM(e.status = 'admitted') AS admitted, SUM(e.status = 'lost') AS lost
                        FROM enquiries e WHERE e.created_at BETWEEN ? AND ?" . self::scopeSql('e'), [$from . ' 00:00:00', $to . ' 23:59:59']);
        return ['made' => (int)$r['made'], 'admitted' => (int)$r['admitted'], 'lost' => (int)$r['lost']];
    }

    /** Retention: enquiries not admitted, untouched for the period, are deleted. */
    public static function purgeOld(string $before): int
    {
        if (!self::ready()) {
            return 0;
        }
        return Db::run("DELETE FROM enquiries WHERE status <> 'admitted' AND updated_at < ?", [$before])->rowCount();
    }

    /** A student's account erased: the enquiry it came from goes too. */
    public static function eraseStudent(int $sid): void
    {
        if (self::ready()) {
            Db::run('DELETE FROM enquiries WHERE student_id = ?', [$sid]);
        }
    }
}
