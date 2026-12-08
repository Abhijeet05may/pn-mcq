<?php

/**
 * The bell in the staff top bar: what is new for this staff member's
 * role, read from the tables that already hold it (reports, doubts,
 * sign-ups, payments, messages, staff sign-ins, the mail queue). Nothing
 * is written when something happens, so nothing can be missed and older
 * events show too. The only writer of admin_users.notices_seen_at
 * (migration 040): opening the bell marks everything up to then as read.
 *
 * Who sees what keeps the qbank/admin boundary (AGENTS.md): an editor is
 * shown only question-bank news, never a student's name; staff sign-ins,
 * locks and the mail job are the super admin's. A feature switched off
 * (Features) shows nothing.
 */

declare(strict_types=1);

final class Notices
{
    /** How far back the bell looks. */
    public const DAYS = 14;
    public const LIMIT = 30;

    /** Labels for a question report's reason. */
    private const REASONS = [
        'answer' => 'the answer key', 'question' => 'the question', 'figure' => 'a figure',
        'options' => 'the options', 'other' => 'something else',
    ];

    /**
     * The newest items for this staff member, newest first.
     *
     * @param array{id:int,role:string} $staff from the session (Auth::user())
     * @return list<array{key:string,icon:string,title:string,text:string,at:string,link:string,unread:bool}>
     */
    public static function forStaff(array $staff, int $limit = self::LIMIT): array
    {
        $role = (string)($staff['role'] ?? '');
        $me = (int)($staff['id'] ?? 0);
        $admin = in_array($role, [ROLE_ADMIN, ROLE_SUPER], true);
        $super = $role === ROLE_SUPER;
        $since = date('Y-m-d H:i:s', time() - self::DAYS * 86400);
        $seen = self::seenAt($me);
        $n = max(1, $limit);
        $items = [];
        $add = static function (string $key, string $title, string $text, ?string $at, string $link) use (&$items): void {
            if ($at) {
                $items[] = ['key' => $key, 'title' => $title, 'text' => $text, 'at' => $at, 'link' => $link];
            }
        };
        // A table an older copy lacks, or a feature's missing column, must
        // never take the bell (and so every staff page's top bar) down.
        $safely = static function (callable $f): void {
            try {
                $f();
            } catch (PDOException $e) {
                error_log('Notices: ' . $e->getMessage());
            }
        };

        // ---- the question bank: every staff member ---------------------------------
        $safely(static function () use ($add, $since, $n): void {
            foreach (Db::all('SELECT id, question_id, reason, created_at FROM question_reports WHERE created_at >= ? ORDER BY id DESC LIMIT ' . $n, [$since]) as $r) {
                $add('reported', 'Question reported', 'Question #' . (int)$r['question_id'] . ': ' . (self::REASONS[$r['reason']] ?? 'something') . ' may be wrong.',
                    (string)$r['created_at'], 'qbank/question_reports.php');
            }
        });
        // Saved AI explanations students said look wrong (1.103.0); no student is named.
        if (Features::visible('ai_teacher') && Ai::cacheReady()) {
            $safely(static function () use ($add): void {
                $r = Db::one("SELECT COUNT(*) AS n, MAX(flagged_at) AS at FROM ai_cache WHERE kind = 'explain' AND flags > 0");
                if ((int)($r['n'] ?? 0) > 0) {
                    $add('ai-explanations', 'AI explanations reported', (int)$r['n'] . ' saved ' . ((int)$r['n'] === 1 ? 'explanation was' : 'explanations were') . ' reported by students as wrong.', (string)$r['at'], 'qbank/ai_explanations.php?show=flagged');
                }
            });
        }
        // Teachers' uploads waiting for review (decision F26): reviewers only, by the page filter below.
        if (Features::visible('notes')) {
            $safely(static function () use ($add): void {
                $r = Db::one("SELECT COUNT(*) AS n, MAX(created_at) AS at FROM notes WHERE status = 'pending'");
                if ((int)($r['n'] ?? 0) > 0) {
                    $add('notes-review', 'Uploads to review', (int)$r['n'] . ' study ' . ((int)$r['n'] === 1 ? 'file waits' : 'files wait') . ' for approval before students see them.', (string)$r['at'], 'qbank/notes_review.php');
                }
            });
        }
        // Teachers' lectures waiting for an admin (decision F73), kept to the admin's branches.
        if (Features::visible('videos')) {
            $safely(static function () use ($add): void {
                $r = Lectures::pendingCount();
                if ((int)($r['n'] ?? 0) > 0) {
                    $add('lectures', 'Lectures to review', (int)$r['n'] . ' ' . ((int)$r['n'] === 1 ? 'lecture from a teacher waits' : 'lectures from teachers wait') . ' for approval before students see them.', (string)$r['at'], 'admin/lectures.php');
                }
            });
        }
        if (Features::visible('ai_fixer')) {
            $safely(static function () use ($add): void {
                $r = Db::one("SELECT COUNT(*) AS n, MAX(created_at) AS at FROM ai_fixes WHERE status = 'pending'");
                if ((int)($r['n'] ?? 0) > 0) {
                    $add('ai-fixed', 'AI fixes to review', (int)$r['n'] . ' ' . ((int)$r['n'] === 1 ? 'fix is' : 'fixes are') . ' waiting for a person to accept or reject.',
                        (string)$r['at'], 'qbank/ai_fixed.php');
                }
            });
        }

        // ---- the bank: questions this person changed and a checker sent back (migration 062) ----
        if (in_array($role, [ROLE_EDITOR, ROLE_ADMIN, ROLE_SUPER], true) && Question::verifyReady()) {
            $safely(static function () use ($add, $me): void {
                $r = Db::one('SELECT COUNT(*) AS n, MAX(updated_at) AS at FROM questions q WHERE q.edited_by = ? AND q.verified_at IS NULL AND q.verify_note IS NOT NULL AND ' . Question::bankSql('q'), [$me]);
                if ((int)($r['n'] ?? 0) > 0) {
                    $add('verify', 'Questions sent back', (int)$r['n'] . ' question' . ((int)$r['n'] === 1 ? '' : 's') . ' you changed came back from checking with a note.',
                        (string)$r['at'], 'qbank/questions.php?verified=back');
                }
            });
        }

        // ---- an institute teacher: their own students only (lib/Teacher.php) ----------
        if ($role === ROLE_TEACHER) {
            if (Features::visible('doubts')) {
                $safely(static function () use ($add, $me): void {
                    foreach (array_slice(Teacher::doubts($me, 'open'), 0, 10) as $r) {
                        $add('doubts', 'New doubt', (string)$r['student_name'] . ' asked about ' . (empty($r['question_id']) ? Doubts::about($r) : 'question #' . (int)$r['question_id']) . '.',
                            (string)$r['created_at'], 'teacher/doubts.php');
                    }
                });
            }
            $safely(static function () use ($add, $me, $since): void {
                foreach (Notes::byUploader($me) as $r) {
                    if ($r['status'] !== 'pending' && (string)($r['reviewed_at'] ?? '') >= $since) {
                        $add('teacher-materials', $r['status'] === 'published' ? 'Upload approved' : 'Upload sent back',
                            '"' . $r['title'] . '"' . ($r['status'] === 'published' ? ' is with the students now.' : ': ' . ($r['review_note'] ?? '')), (string)$r['reviewed_at'], 'teacher/materials.php');
                    }
                }
            });
            if (Features::visible('videos')) {
                $safely(static function () use ($add, $me, $since): void {
                    foreach (Lectures::reviewedFor((int)$me, $since) as $r) {
                        $add('teacher-lectures', $r['status'] === 'published' ? 'Lecture approved' : 'Lecture sent back',
                            '"' . $r['title'] . '"' . ($r['status'] === 'published' ? ' is with the students now.' : ': ' . ($r['review_note'] ?? '')), (string)$r['reviewed_at'], 'teacher/lecture.php?id=' . (int)$r['id']);
                    }
                });
            }
            if (Features::visible('class_tests')) {
                $safely(static function () use ($add, $me): void {
                    foreach (TeacherTest::toCheck((int)$me) as $t) {
                        $add('teacher-tests', 'Written answers to check', (int)$t['n'] . ' in "' . $t['title'] . '" wait for your marks.',
                            (string)$t['last_at'], 'teacher/test_check.php?id=' . (int)$t['id']);
                    }
                    foreach (TeacherTest::waitingToPublish((int)$me) as $t) {
                        $add('teacher-tests', 'Results to publish', '"' . $t['title'] . '" has closed. Students see their marks once you publish them.',
                            (string)$t['closes_at'], 'teacher/test.php?id=' . (int)$t['id']);
                    }
                    if (KeyChallenge::ready()) {
                        foreach (Db::all("SELECT kc.teacher_test_id, kc.question_id, COUNT(*) AS n, MAX(kc.created_at) AS at, t.title FROM key_challenges kc
                                            JOIN teacher_tests t ON t.id = kc.teacher_test_id
                                           WHERE kc.status = 'open' AND t.teacher_id = ? GROUP BY kc.teacher_test_id, kc.question_id", [(int)$me]) as $c) {
                            $add('teacher-tests', 'Key challenged', (int)$c['n'] . ' student' . ((int)$c['n'] === 1 ? '' : 's') . ' challenged a key in "' . $c['title'] . '".',
                                (string)$c['at'], 'teacher/test_key.php?id=' . (int)$c['teacher_test_id'] . '&q=' . (int)$c['question_id']);
                        }
                    }
                });
            }
            if (Features::visible('offline_tests')) {
                $safely(static function () use ($add, $me): void {
                    foreach (OfflineTest::waitingToPublish((int)$me) as $t) {
                        $add('teacher-offline', 'Offline marks to publish', '"' . $t['title'] . '" has marks typed. Students see them once they are published.',
                            (string)$t['held_on'] . ' 00:00:00', 'teacher/offline_test.php?id=' . (int)$t['id']);
                    }
                });
            }
            if (Features::visible('leave')) {
                $safely(static function () use ($add, $me, $since): void {
                    foreach (Leave::of($me, 10) as $l) {
                        if (in_array($l['status'], ['approved', 'rejected'], true) && (string)($l['decided_at'] ?? '') >= $since) {
                            $add('teacher-leave', $l['status'] === 'approved' ? 'Leave approved' : 'Leave refused', Leave::when($l) . ($l['decision_note'] ? ': ' . $l['decision_note'] : '.'),
                                (string)$l['decided_at'], 'teacher/leave.php');
                        }
                    }
                    // Classes given to them as a substitute, from today on.
                    if (Timetable::covers()) {
                        foreach (Db::all('SELECT cs.class_date, cs.starts_at, b.name FROM class_sessions cs JOIN batches b ON b.id = cs.batch_id
                                           WHERE cs.cover_id = ? AND cs.class_date >= CURDATE() AND cs.status = \'scheduled\' ORDER BY cs.class_date LIMIT 10', [$me]) as $c) {
                            $add('teacher-classes', 'You are the substitute', (string)$c['name'] . ', ' . date('D j M', strtotime((string)$c['class_date'])) . ' at ' . Timetable::time(substr((string)$c['starts_at'], 0, 5)) . '.',
                                (string)$c['class_date'] . ' 00:00:00', 'teacher/classes.php?week=' . Timetable::monday((string)$c['class_date']));
                        }
                    }
                });
            }
            if (Features::visible('chat')) {
                // Messages they have not read (lib/Chat.php, migration 071).
                $safely(static function () use ($add, $staff): void {
                    foreach (Chat::threads(Chat::staffViewer($staff), 'mine', 30) as $t) {
                        if ((int)$t['unread'] > 0) {
                            $add('teacher-chat', 'New message', $t['other'] . ' wrote' . ((int)$t['unread'] > 1 ? ' ' . (int)$t['unread'] . ' messages.' : '.'),
                                (string)$t['last_message_at'], 'teacher/chat.php?t=' . (int)$t['id']);
                        }
                    }
                });
            }
            if (Features::visible('timetable')) {
                // Answers to their requests to move a class or have a substitute (migration 066).
                $safely(static function () use ($add, $me, $since): void {
                    foreach (ClassChange::of($me, 10) as $r) {
                        if (in_array($r['status'], ['approved', 'rejected'], true) && (string)($r['decided_at'] ?? '') >= $since) {
                            $add('teacher-classes', $r['status'] === 'approved' ? 'Request approved' : 'Request refused',
                                $r['batch_name'] . ', ' . ClassChange::when($r) . ': ' . ClassChange::asked($r) . ($r['decision_note'] ? '. ' . $r['decision_note'] : '.'),
                                (string)$r['decided_at'], 'teacher/classes.php#requests');
                        }
                    }
                });
            }
            if (Features::visible('attendance')) {
                $safely(static function () use ($add, $me, $since): void {
                    foreach (Attendance::requestsOf($me, 10) as $r) {
                        if ($r['status'] !== 'pending' && (string)($r['decided_at'] ?? '') >= $since) {
                            $add('teacher-punch', $r['status'] === 'approved' ? 'Correction approved' : 'Correction refused',
                                (string)($r['decision_note'] ?: $r['reason']), (string)$r['decided_at'], $r['kind'] === 'punch' ? 'teacher/punch.php' : 'teacher/classes.php');
                        }
                    }
                });
            }
            if (Features::visible('homework')) {
                $safely(static function () use ($add, $me): void {
                    foreach (Homework::waitingForTeacher($me) as $r) {
                        $add('teacher-homework', 'Homework handed in', (string)$r['student_name'] . ' handed in "' . $r['title'] . '".',
                            (string)$r['submitted_at'], 'teacher/homework_view.php?id=' . (int)$r['homework_id']);
                    }
                });
            }
            $safely(static function () use ($add, $me, $since): void {
                foreach (Teacher::recentAttempts($me, 10) as $r) {
                    if ((string)($r['submitted_at'] ?? '') < $since) {
                        continue;
                    }
                    $add('attempts', 'Paper handed in', (string)$r['sname'] . ' finished ' . $r['title'] . ': ' . (float)$r['score'] . ' / ' . (float)$r['max_score'] . '.',
                        (string)$r['submitted_at'], 'teacher/attempt.php?id=' . (int)$r['id']);
                }
            });
        }

        // ---- students, doubts, money, messages: admins and the super admin ----------
        if ($admin) {
            if (Features::visible('crm')) {
                $safely(static function () use ($add): void {
                    $n = Enquiry::ready() ? Enquiry::dueCount() : 0;
                    if ($n > 0) {
                        $add('enquiries', 'Follow-ups due', $n . ' enquir' . ($n === 1 ? 'y waits' : 'ies wait') . ' for a call today or earlier.',
                            date('Y-m-d') . ' 08:00:00', 'admin/enquiries.php?state=due');
                    }
                });
            }
            // Fees paid online (migration 074), and accounts that received more than they owe.
            if (Features::visible('fees') && Fees::onlineReady() && StaffAccess::allowsPage('admin/fees.php')) {
                $safely(static function () use ($add, $since): void {
                    foreach (array_slice(Fees::onlinePayments('paid'), 0, 10) as $p) {
                        if ((string)$p['paid_at'] >= $since) {
                            $add('fees', 'Fees paid online', (string)$p['student_name'] . ': ' . Fees::money((int)$p['amount_paise']) . ' towards ' . $p['title'] . ($p['error'] ? ' (not yet on the account)' : '') . '.',
                                (string)$p['paid_at'], 'admin/fees.php?tab=online');
                        }
                    }
                    $n = count(Fees::overpaid());
                    if ($n > 0) {
                        $add('fees', 'Fees to return', $n . ' fee account' . ($n === 1 ? ' has' : 's have') . ' received more than is due.', date('Y-m-d') . ' 08:00:00', 'admin/fees.php?tab=online');
                    }
                });
            }
            if (Features::visible('leave')) {
                $safely(static function () use ($add): void {
                    foreach (array_slice(Leave::list('pending'), 0, 10) as $l) {
                        $add('leave', 'Leave asked for', (string)$l['staff_name'] . ': ' . Leave::when($l) . ', ' . Leave::length($l) . '.',
                            (string)$l['created_at'], 'admin/leave.php?id=' . (int)$l['id']);
                    }
                });
            }
            if (Features::visible('chat')) {
                // Messages to them, and conversations written to the office that wait for a reply (migration 071).
                $safely(static function () use ($add, $staff): void {
                    $v = Chat::staffViewer($staff);
                    foreach (Chat::threads($v, 'mine', 30) as $t) {
                        if ((int)$t['unread'] > 0) {
                            $add('chat', 'New message', $t['other'] . ' wrote.', (string)$t['last_message_at'], 'admin/chat.php?t=' . (int)$t['id']);
                        }
                    }
                    foreach (Chat::officeWaiting($v) as $t) {
                        $add('chat', 'Written to the office', ($t['student_name'] ? 'About ' . $t['student_name'] : 'A conversation') . ($t['subject'] ? ': ' . $t['subject'] : '') . '.',
                            (string)$t['last_message_at'], 'admin/chat.php?tab=office&t=' . (int)$t['id']);
                    }
                });
            }
            if (Features::visible('timetable')) {
                $safely(static function () use ($add): void {
                    foreach (ClassChange::list('pending', 10) as $r) {
                        $add('timetable', $r['kind'] === 'reschedule' ? 'Class move asked for' : 'Substitute asked for',
                            $r['staff_name'] . ': ' . $r['batch_name'] . ', ' . ClassChange::when($r) . '.', (string)$r['created_at'], 'admin/timetable.php#requests');
                    }
                });
            }
            if (Features::visible('attendance')) {
                $safely(static function () use ($add): void {
                    foreach (array_slice(Attendance::requests('pending'), 0, 10) as $r) {
                        $add('attendance', 'Attendance correction', (string)$r['staff_name'] . ' asks for ' . ($r['kind'] === 'punch' ? 'a forgotten punch.' : 'a change to a student\'s attendance.'),
                            (string)$r['created_at'], 'admin/attendance.php?tab=requests');
                    }
                });
            }
            $safely(static function () use ($add, $since, $n): void {
                foreach (Db::all("SELECT id, name, signup_source, created_at FROM students
                                   WHERE created_at >= ? AND deleted_at IS NULL AND signup_source IN ('self', 'google')
                                   ORDER BY id DESC LIMIT $n", [$since]) as $r) {
                    $add('users', 'New user', (string)$r['name'] . ' made an account' . ($r['signup_source'] === 'google' ? ' with Google.' : '.'),
                        (string)$r['created_at'], 'admin/users.php');
                }
            });
            if (Features::visible('doubts')) {
                $safely(static function () use ($add, $since, $n): void {
                    foreach (Db::all("SELECT d.id, d.question_id, d.created_at, s.name FROM doubts d LEFT JOIN students s ON s.id = d.student_id
                                       WHERE d.created_at >= ?" . Branch::andStudentIn('d.student_id') . " ORDER BY d.id DESC LIMIT $n", [$since]) as $r) {
                        $add('doubts', 'New doubt', ((string)($r['name'] ?? '') ?: 'A student') . ($r['question_id'] !== null ? ' asked about question #' . (int)$r['question_id'] . '.' : ' asked a doubt.'),
                            (string)$r['created_at'], 'admin/doubts.php');
                    }
                });
            }
            if (KeyChallenge::ready()) {
                $safely(static function () use ($add, $since, $n): void {
                    // A mock paper's key challenged by students: counts, never who.
                    foreach (Db::all("SELECT kc.pattern_id, kc.question_id, COUNT(*) AS n, MAX(kc.created_at) AS at, p.name FROM key_challenges kc
                                        JOIN exam_patterns p ON p.id = kc.pattern_id JOIN quiz_attempts a ON a.id = kc.attempt_id
                                       WHERE kc.status = 'open' AND kc.created_at >= ?" . Branch::andStudentIn('a.student_id') . "
                                       GROUP BY kc.pattern_id, kc.question_id ORDER BY at DESC LIMIT $n", [$since]) as $r) {
                        $add('challenges', 'Key challenged', (int)$r['n'] . ' student' . ((int)$r['n'] === 1 ? '' : 's') . ' challenged the key of question #' . (int)$r['question_id'] . ' in ' . $r['name'] . '.',
                            (string)$r['at'], 'admin/challenges.php');
                    }
                });
            }
            // Admission forms from the website waiting (migration 085), in the admin's branches.
            if (Features::visible('admission') && Admission::ready()) {
                $safely(static function () use ($add): void {
                    $n = Admission::waitingCount();
                    if ($n > 0) {
                        $at = (string)Db::value("SELECT MAX(created_at) FROM admission_applications WHERE status = 'waiting'");
                        $add('admission', 'Admission forms', $n . ' form' . ($n === 1 ? '' : 's') . ' from the website ' . ($n === 1 ? 'waits' : 'wait') . ' for an answer.',
                            $at, 'admin/admission.php?tab=forms');
                    }
                });
            }
            // Tickets waiting for the office (migration 086), in the admin's branches: who raised one, never more.
            if (Features::visible('tickets') && Ticket::ready()) {
                $safely(static function () use ($add, $since, $n, $staff): void {
                    foreach (Ticket::list(Ticket::staffViewer($staff), 'open', '', false, $n) as $t) {
                        if ((string)$t['last_at'] >= $since && $t['last_by'] !== 'staff') {
                            $add('tickets', 'Ticket waiting', Ticket::raisedBy($t) . ': ' . $t['subject'], (string)$t['last_at'], 'admin/tickets.php?id=' . (int)$t['id']);
                        }
                    }
                });
            }
            if (Features::visible('contact')) {
                $safely(static function () use ($add, $since, $n): void {
                    foreach (Db::all("SELECT id, name, topic, created_at FROM contact_messages WHERE created_at >= ? ORDER BY id DESC LIMIT $n", [$since]) as $r) {
                        $add('messages', 'New message', (string)$r['name'] . (ContactMessage::isTutor((string)$r['topic']) ? ' (teacher account) asked for help.' : ' wrote through the Contact page.'), (string)$r['created_at'], 'admin/messages.php');
                    }
                });
            }
            if (Features::visible('plans')) {
                $safely(static function () use ($add, $since, $n): void {
                    foreach (Db::all("SELECT p.id, p.amount_paise, p.paid_at, s.name, pl.name AS plan FROM payments p
                                        LEFT JOIN students s ON s.id = p.student_id LEFT JOIN plans pl ON pl.id = p.plan_id
                                       WHERE p.status = 'paid' AND p.plan_id IS NOT NULL AND p.paid_at >= ?" . (TutorShop::payReady() ? ' AND p.tutor_id IS NULL' : '') . " ORDER BY p.paid_at DESC LIMIT $n", [$since]) as $r) {
                        $add('payments', 'Payment received', ((string)($r['name'] ?? '') ?: 'A user') . ' paid ' . Plans::money((int)$r['amount_paise'])
                            . ((string)($r['plan'] ?? '') !== '' ? ' for ' . $r['plan'] : '') . '.', (string)$r['paid_at'], 'admin/payments.php');
                    }
                });
            }
            if (Features::visible('group_tests')) {
                $safely(static function () use ($add): void {
                    $r = Db::one("SELECT COUNT(*) AS n, MAX(g.created_at) AS at FROM group_tests g WHERE g.made_by = 'staff' AND g.status = 'draft'" . GroupTest::staffListSql('g'));
                    if ((int)($r['n'] ?? 0) > 0) {
                        $add('group-tests', 'Group tests not sent', (int)$r['n'] . ' staff group ' . ((int)$r['n'] === 1 ? 'test is' : 'tests are') . ' still a draft; students cannot see ' . ((int)$r['n'] === 1 ? 'it' : 'them') . ' yet.',
                            (string)$r['at'], 'admin/group_tests.php');
                    }
                });
            }
        }

        // ---- staff sign-ins and the mail job: the super admin -----------------------
        if ($super) {
            $safely(static function () use ($add, $since, $n, $me): void {
                foreach (Db::all("SELECT l.admin_user_id, l.result, l.ip_address, l.new_ip, l.created_at, u.display_name, u.username, u.role
                                    FROM staff_logins l JOIN admin_users u ON u.id = l.admin_user_id
                                   WHERE l.created_at >= ? AND (l.result = 'lock_set' OR (l.result = 'ok' AND (l.admin_user_id <> ? OR l.new_ip = 1)))
                                   ORDER BY l.id DESC LIMIT $n", [$since, $me]) as $r) {
                    $who = (string)($r['display_name'] ?: $r['username']);
                    $link = 'super/staff_logins.php?u=' . (int)$r['admin_user_id'];
                    if ($r['result'] === 'lock_set') {
                        $add('lock', 'Account locked', $who . ' was locked after ' . StaffLogin::LOCK_FAILS . ' wrong tries.', (string)$r['created_at'], $link);
                    } else {
                        $add('super-staff-logins', $r['new_ip'] ? 'Sign-in from a new IP' : 'Staff sign-in',
                            $who . ' (' . StaffLogin::roleLabel((string)$r['role']) . ') signed in from ' . ($r['ip_address'] ?: 'an unknown IP') . '.',
                            (string)$r['created_at'], $link);
                    }
                }
                $u = Db::one("SELECT COUNT(*) AS n, COUNT(DISTINCT ip_address) AS ips, MAX(created_at) AS at FROM staff_logins
                               WHERE result = 'no_account' AND created_at >= NOW() - INTERVAL 1 DAY");
                if ((int)($u['n'] ?? 0) > 0) {
                    $add('lock', 'Unknown usernames tried', (int)$u['n'] . ' sign-in ' . ((int)$u['n'] === 1 ? 'try' : 'tries') . ' with a username that is no account, from '
                        . (int)$u['ips'] . ' ' . ((int)$u['ips'] === 1 ? 'IP' : 'IPs') . ', in the last day.', (string)$u['at'], 'super/staff_logins.php?tab=unknown');
                }
            });
            $safely(static function () use ($add, $since): void {
                $f = Db::one("SELECT COUNT(*) AS n, MAX(created_at) AS at FROM mail_queue WHERE status = 'failed' AND created_at >= ?", [$since]);
                if ((int)($f['n'] ?? 0) > 0) {
                    $add('super-mail-log', 'Emails failed', (int)$f['n'] . ' ' . ((int)$f['n'] === 1 ? 'email' : 'emails') . ' could not be sent.', (string)$f['at'], 'super/mail_log.php?status=failed');
                }
                $cron = Notify::cronStatus();
                $queued = Db::one("SELECT COUNT(*) AS n, MIN(created_at) AS at FROM mail_queue WHERE status = 'queued'");
                if ($cron['state'] === 'failing') {
                    $add('super-mail-log', 'Mail job failing', 'cron/mail.php stopped with an error: ' . mb_substr((string)$cron['error'], 0, 120), (string)$cron['error_at'], 'super/mail_log.php');
                } elseif ((int)($queued['n'] ?? 0) > 0 && $cron['state'] !== 'ok') {
                    $add('super-mail-log', 'Emails waiting', (int)$queued['n'] . ' ' . ((int)$queued['n'] === 1 ? 'email is' : 'emails are')
                        . ' waiting and the mail job ' . ($cron['state'] === 'never' ? 'has never run' : 'has not finished lately') . '.', (string)$queued['at'], 'super/mail_log.php');
                }
            });
        }

        // News about a part this account may not open is not theirs (lib/StaffAccess.php).
        $items = array_values(array_filter($items, static fn($it) => StaffAccess::allowsPage($it['link'], $staff)));
        usort($items, static fn($a, $b) => strcmp($b['at'], $a['at']));
        $items = array_slice($items, 0, $n);
        foreach ($items as &$it) {
            $it['unread'] = $seen === null || $it['at'] > $seen;
        }
        return $items;
    }

    /** How many items are new since the bell was last opened. */
    public static function unread(array $staff): int
    {
        return count(array_filter(self::forStaff($staff), static fn($i) => $i['unread']));
    }

    public static function seenAt(int $staffId): ?string
    {
        try {
            $v = Db::value('SELECT notices_seen_at FROM admin_users WHERE id = ?', [$staffId]);
        } catch (PDOException $e) {
            return null;
        }
        return $v ? (string)$v : null;
    }

    /** Everything up to now counts as read. */
    public static function markSeen(int $staffId): void
    {
        Db::update('admin_users', ['notices_seen_at' => date('Y-m-d H:i:s')], 'id = ?', [$staffId]);
    }

    /** "5 min ago", "3 hours ago", "2 days ago". */
    public static function ago(string $at): string
    {
        $s = max(0, time() - (int)strtotime($at));
        return match (true) {
            $s < 90    => 'just now',
            $s < 3600  => round($s / 60) . ' min ago',
            $s < 86400 => ($h = (int)round($s / 3600)) . ($h === 1 ? ' hour ago' : ' hours ago'),
            default    => ($d = (int)round($s / 86400)) . ($d === 1 ? ' day ago' : ' days ago'),
        };
    }

    /** The icon for an item, from the menu's own set. */
    public static function icon(string $key): string
    {
        return nav_icon($key === 'lock' ? 'super-staff-logins' : $key);
    }
}
