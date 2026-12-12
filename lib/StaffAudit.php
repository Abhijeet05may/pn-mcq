<?php

/**
 * A record of what staff changed (migration 041), the only reader and
 * writer of staff_audit. Today: who may open what (lib/StaffAccess.php).
 * Fees, published results and removals will write here too as they come.
 *
 * Never deleted by a schedule, like the staff sign-in history: it is how
 * the super admin finds out who changed a thing months later. The name is
 * copied onto each line so it still reads after the account is gone.
 */

declare(strict_types=1);

final class StaffAudit
{
    public const PER_PAGE = 50;

    /** action => words for the list. A new kind of line adds one here. */
    public const ACTIONS = [
        'access.role'   => 'Changed access for a role',
        'access.person' => 'Changed access for one person',
        'batch.teacher' => 'Changed a batch\'s teachers',
        'staff.add'     => 'Added a staff account',
        'material.approve' => 'Approved a teacher\'s upload',
        'control.preset'   => 'Applied a Control Panel preset',
        'material.reject'  => 'Sent back a teacher\'s upload',
        'lecture.approve'  => 'Approved a teacher\'s lecture',
        'lecture.reject'   => 'Sent back a teacher\'s lecture',
        'attendance.approve' => 'Approved an attendance correction',
        'attendance.reject'  => 'Refused an attendance correction',
        'attendance.slack'   => 'Set the minutes for a late or early class',
        'settings.admission' => 'Set how admission numbers start',
        'settings.welcome'   => 'Changed the welcome message for new accounts',
        'settings.demo'      => 'Changed the questions of the demo for visitors',
        'document.add'       => 'Added a student\'s document',
        'document.verify'    => 'Marked a student\'s document checked',
        'document.unverify'  => 'Took the checked mark off a student\'s document',
        'document.delete'    => 'Deleted a student\'s document',
        'idcards.print'      => 'Printed ID cards',
        'batch.promote'      => 'Moved a batch\'s students on to another batch',
        'bulk.send'          => 'Sent a message to many',
        'fees.online_record' => 'Put an online fee payment on its account',
        'fees.waive'         => 'Waived a late fee',
        'ledger.add'         => 'Entered money in the income and expense book',
        'ledger.cancel'      => 'Cancelled an entry in the income and expense book',
        'ledger.head'        => 'Changed a head of the income and expense book',
        'payroll.profile'    => 'Set a staff member\'s salary profile',
        'payroll.run'        => 'Worked out a month\'s salaries',
        'payroll.adjust'     => 'Added a bonus or advance to a salary slip',
        'payroll.final'      => 'Made a month\'s salaries final',
        'payroll.paid'       => 'Marked a salary paid',
        'fees.late_rule'     => 'Changed an account\'s late-fee rule',
        'calendar.add'       => 'Added to the calendar',
        'calendar.change'    => 'Changed a calendar entry',
        'calendar.delete'    => 'Took an entry off the calendar',
        'ptm.add'            => 'Made a parent meeting day',
        'ptm.change'         => 'Changed a parent meeting day',
        'ptm.open'           => 'Opened a parent meeting day to parents',
        'ptm.cancel'         => 'Called off a parent meeting day',
        'ptm.unbook'         => 'Took a parent\'s meeting booking off',
        'chat.close'         => 'Closed a conversation',
        'chat.reopen'        => 'Opened a conversation again',
        'classreq.approve'   => 'Approved a teacher\'s request to move a class or have a substitute',
        'classreq.reject'    => 'Refused a teacher\'s request to move a class or have a substitute',
        // A teacher's own work (Phase 10.3, institute_teacher_role.md part 17).
        'material.upload'    => 'Uploaded study material',
        'material.delete'    => 'Deleted their study material',
        'lecture.add'        => 'Added a recorded lecture',
        'lecture.delete'     => 'Deleted their recorded lecture',
        'classnote.delete'   => 'Deleted the notes of a class',
        'classnote.remove'   => 'Removed a teacher\'s class notes',
        'homework.set'       => 'Set homework',
        'homework.change'    => 'Changed homework',
        'homework.delete'    => 'Deleted homework and what was handed in',
        'homework.remark'    => 'Changed the marks of checked homework',
        'class.mark'         => 'Marked a class taught, cancelled or scheduled',
        'class.extra'        => 'Added an extra class',
        'class.extra_delete' => 'Removed an extra class',
        'attendance.change'  => 'Changed students\' attendance marks',
        'feedback.add'       => 'Wrote a note on a student',
        'feedback.delete'    => 'Deleted a note on a student',
        'tests.send'         => 'Sent a class test',
        'tests.cancel'       => 'Cancelled a class test',
        'tests.remark'       => 'Changed the marks of a written answer',
        'tests.key'          => 'Changed a question\'s key to re-mark papers',
        'tests.rescore'      => 'Marked closed papers again',
        'tests.challenge'    => 'Answered challenges of a key',
        'leave.approve' => 'Approved leave',
        'leave.reject'  => 'Refused leave',
        'leave.cover'   => 'Changed a class\'s substitute',
        'tests.publish' => 'Published a class test\'s results',
        'mock.upload'      => 'Uploaded a file to a mock paper',
        'mock.edit'        => 'Changed an uploaded mock paper',
        'mock.publish'     => 'Published an uploaded mock paper',
        'mock.unpublish'   => 'Took an uploaded mock paper off the students\' list',
        'mock.file_remove' => 'Removed a file from an uploaded mock paper',
        'mock.delete'      => 'Deleted an uploaded mock paper',
        'offline.publish' => 'Published an offline test\'s results',
        'report.publish' => 'Published a term\'s report cards',
        'report.grades'  => 'Changed the grades on report cards',
        'tutor.block'   => 'Closed a teacher user\'s account',
        'tutor.unblock' => 'Opened a teacher user\'s account again',
        'tutor.access'  => 'Set a teacher user\'s paper builder access',
        'tutor.signout' => 'Signed a teacher user out on a device',
        'tutor.chapters' => 'Chose the chapters teachers may use',
        'tutor.product' => 'Added, changed or deleted a teacher product',
        'tutor.grant'   => 'Gave a teacher user a product',
        'tutor.coupon'  => 'Added or changed an offer code for teacher products',
        'tutor.end'     => 'Ended a teacher user\'s purchase',
        'tutor.trial'   => 'Chose the free trial for new teacher accounts',
        'tutor.templates' => 'Chose the exam patterns teachers may start a paper from',
        'offline.change' => 'Changed marks of an offline test already published',
        'parent.link'   => 'Added a parent to a student',
        'parent.unlink' => 'Took a parent off a student',
        'parent.confirm' => 'Confirmed a parent the student had named',
        'fees.structure' => 'Saved a batch\'s fee structure',
        'fees.apply'    => 'Applied fees to a batch\'s students',
        'fees.create'   => 'Added a fee for a student',
        'fees.discount' => 'Changed a fee discount',
        'fees.close'    => 'Closed a fee account',
        'fees.reopen'   => 'Opened a fee account again',
        'fees.delete'   => 'Deleted an unpaid fee account',
        'fees.pay'      => 'Recorded a fee payment',
        'fees.reverse'  => 'Reversed a fee payment',
        'enquiry.admit' => 'Admitted a student from an enquiry',
        'enquiry.delete' => 'Deleted an enquiry',
        'admission.make' => 'Admitted a student at the admission desk',
        'admission.refuse' => 'Refused an admission application',
        'admission.public' => 'Opened or closed the public admission form',
        'risk.limits'   => 'Changed the limits of Students at risk',
        'survey.open'   => 'Opened a feedback survey',
        'survey.close'  => 'Closed a feedback survey',
        'survey.delete' => 'Deleted a feedback survey',
        'ticket.assign' => 'Gave a ticket to an admin',
    ];

    /**
     * One line. $detail is kept as JSON (before and after); never put a
     * password, a code or a student's contact details in it.
     */
    public static function log(string $action, string $target, array $detail = [], ?array $staff = null): void
    {
        $staff ??= Auth::user();
        try {
            Db::insert('staff_audit', [
                'staff_id'   => isset($staff['id']) ? (int)$staff['id'] : null,
                'staff_name' => mb_substr((string)($staff['name'] ?? ''), 0, 120),
                'action'     => mb_substr($action, 0, 60),
                'target'     => mb_substr($target, 0, 190),
                'detail'     => $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'ip_address' => PHP_SAPI === 'cli' ? '' : client_ip(),
            ]);
        } catch (PDOException $e) {
            // The change itself is already saved; a missing record must not undo it.
            error_log('staff audit: ' . $e->getMessage());
        }
    }

    /**
     * A page of lines, newest first.
     *
     * @param array{action?:string,staff?:int,from?:string,to?:string} $f
     * @return array{rows:list<array>,total:int}
     */
    public static function list(array $f = [], int $page = 1): array
    {
        $where = [];
        $args = [];
        if (!empty($f['action']) && isset(self::ACTIONS[$f['action']])) {
            $where[] = 'action = ?';
            $args[] = $f['action'];
        }
        if (!empty($f['staff'])) {
            $where[] = 'staff_id = ?';
            $args[] = (int)$f['staff'];
        }
        if (!empty($f['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['from'])) {
            $where[] = 'created_at >= ?';
            $args[] = $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['to'])) {
            $where[] = 'created_at <= ?';
            $args[] = $f['to'] . ' 23:59:59';
        }
        $sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int)Db::value('SELECT COUNT(*) FROM staff_audit' . $sql, $args);
        $page = max(1, $page);
        $off = ($page - 1) * self::PER_PAGE;
        $rows = Db::all('SELECT * FROM staff_audit' . $sql . ' ORDER BY id DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . $off, $args);
        return ['rows' => $rows, 'total' => $total];
    }

    /** The newest lines about access, for the foot of the Control access page. */
    public static function recentAccess(int $n = 10): array
    {
        try {
            return Db::all("SELECT * FROM staff_audit WHERE action LIKE 'access.%' ORDER BY id DESC LIMIT " . max(1, min(50, $n)));
        } catch (PDOException $e) {
            error_log('staff audit: ' . $e->getMessage());
            return [];
        }
    }

    /** Staff who have lines, for the filter. */
    public static function people(): array
    {
        return Db::all('SELECT staff_id, MAX(staff_name) AS name, COUNT(*) AS n FROM staff_audit WHERE staff_id IS NOT NULL GROUP BY staff_id ORDER BY name');
    }

    /**
     * A line's detail in words: "Delete and the recycle bin: on → off".
     *
     * @return list<string>
     */
    public static function describe(array $row): array
    {
        $d = json_decode((string)($row['detail'] ?? ''), true);
        if (!is_array($d)) {
            return [];
        }
        $out = [];
        foreach ((array)($d['changes'] ?? []) as $key => [$before, $after]) {
            $label = StaffAccess::PERMS[$key][0] ?? (string)$key;
            $out[] = $label . ': ' . self::word($before) . ' → ' . self::word($after);
        }
        if (!empty($d['ends_at'])) {
            $out[] = 'Until ' . date('j M Y', strtotime((string)$d['ends_at']));
        }
        if (isset($d['teacher'], $d['did'])) {
            $out[] = $d['teacher'] . ' ' . ($d['did'] === 'added' ? 'added' : 'taken off') . ' for ' . ($d['subject'] ?? 'every subject')
                . (!empty($d['from']) || !empty($d['until']) ? ', ' . ($d['from'] ?? 'now') . ' to ' . ($d['until'] ?? 'open') : '');
        }
        if (!empty($d['note'])) {
            $out[] = 'Reason: ' . $d['note'];
        }
        if (isset($d['role'], $d['username'])) {
            $out[] = $d['username'] . ' as ' . $d['role'];
        }
        return $out;
    }

    private static function word(mixed $v): string
    {
        return match (true) {
            $v === null => 'as their role',
            (int)$v === 1 => 'open',
            default => 'locked',
        };
    }
}
