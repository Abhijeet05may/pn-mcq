<?php

/**
 * A signed-in student's rights over their own data (DPDP Act 2023,
 * sections 11 to 13), used by the "My data" part of student/profile.php:
 *
 *   export()  — everything kept about the account, as one JSON file
 *               (the right to a summary of one's data);
 *   update()  — correct the name and mobile (the right to correction);
 *   erase()   — delete the account and withdraw consent (the right to
 *               erasure): who they are goes; their marks stay, unnamed,
 *               so other students' ranks do not change, as the Privacy
 *               Policy says.
 *
 * The answer key is never in an export: a question appears by its id,
 * with the student's own answer and the marks given.
 */

declare(strict_types=1);

final class MyData
{
    public const DELETED_NAME = 'Deleted student';

    public static function export(int $id): array
    {
        $s = Db::one('SELECT s.*, b.name AS batch_name FROM students s LEFT JOIN batches b ON b.id = s.batch_id WHERE s.id = ?', [$id]);
        if (!$s) {
            throw new RuntimeException('That account no longer exists.');
        }
        $tests = Db::all(
            "SELECT a.id, a.mode, a.category, c.name AS chapter, p.name AS paper, a.started_at, a.submitted_at, a.status,
                    a.score, a.max_score, a.correct_count, a.partial_count, a.wrong_count, a.attempted_count, a.total_questions,
                    a.ui_mode, a.tab_switches
               FROM quiz_attempts a
               LEFT JOIN chapters c ON c.id = a.chapter_id
               LEFT JOIN exam_patterns p ON p.id = a.pattern_id
              WHERE a.student_id = ? ORDER BY a.id",
            [$id]
        );
        foreach ($tests as &$t) {
            $t['answers'] = Db::all(
                'SELECT question_id, answer_value AS your_answer, result, marks_awarded, time_spent_sec, confidence, is_marked AS marked_for_review, answered_at
                   FROM attempt_answers WHERE attempt_id = ? ORDER BY id',
                [(int)$t['id']]
            );
        }
        unset($t);
        return [
            'about'          => 'Everything ' . brand_name() . ' keeps about your account, as the Privacy Policy describes (version ' . Privacy::VERSION . ').',
            'exported_at'    => date('c'),
            'account'        => [
                'roll_no'           => $s['roll_no'],
                'name'              => $s['name'],
                'email'             => $s['email'],
                'mobile'            => $s['phone'],
                'batch'             => $s['batch_name'],
                'batches'           => array_column(Batch::ofStudent($id), 'name'),
                'made_by'           => $s['signup_source'] === 'staff' ? 'the institute' : 'you',
                'account_type'      => Student::type($s) === Student::TYPE_STUDENT ? 'institute student' : 'personal account',
                'created_at'        => $s['created_at'],
                'last_sign_in'      => $s['last_login_at'],
                'email_confirmed'   => $s['email_verified_at'],
                'google_joined'     => !empty($s['google_sub']),
                'daily_goal'        => $s['daily_goal'],
                'test_screen'       => $s['preferred_ui'],
                'ai_language'       => $s['ai_language'],
                'agreed_to_version' => $s['consent_version'],
                'agreed_at'         => $s['consent_at'],
            ],
            'agreements'     => Db::all('SELECT context, version, age_basis, guardian_contact, ip_address, created_at, withdrawn_at FROM consents WHERE student_id = ? ORDER BY id', [$id]),
            'sign_ins'       => Db::all('SELECT method, ip_address, user_agent, created_at FROM student_logins WHERE student_id = ? ORDER BY id', [$id]),
            'devices'        => Db::all('SELECT device, ip_address, last_ip, method, created_at, last_seen_at FROM student_sessions WHERE student_id = ? ORDER BY id', [$id]),
            'tests'          => $tests,
            'doubts'         => self::doubts($id),
            'notebook'       => Db::all('SELECT question_id, bookmarked, understood_at FROM student_questions WHERE student_id = ? ORDER BY question_id', [$id]),
            'plans'          => Db::all('SELECT p.name AS plan, pp.starts_at, pp.ends_at, pp.source, pp.amount_paise FROM plan_purchases pp JOIN plans p ON p.id = pp.plan_id WHERE pp.student_id = ? ORDER BY pp.id', [$id]),
            'notes_opened'   => Db::all('SELECT n.title, v.viewed_at FROM note_views v JOIN notes n ON n.id = v.note_id WHERE v.student_id = ? ORDER BY v.viewed_at DESC', [$id]),
            'lectures_watched' => Lectures::exportFor($id),
            'badges'         => Badges::exportFor($id),
            'tickets'        => Ticket::export('student', $id),
            'ai_teacher'     => AiTutor::exportFor($id),
            'surveys_answered' => Survey::export('s', $id),
            'teacher_notes'  => self::teacherNotes($id),
            'record'         => StudentRecord::export($id),
            'documents'      => StudentDocs::export($id),
            'messages'       => Chat::exportStudent($id),
            'homework'       => Homework::export($id),
            'offline_tests'  => OfflineTest::export($id),
            'report_cards'   => ReportCard::export($id),
            'attendance'     => Attendance::export($id),
            'fees'           => Fees::ready() ? Fees::export($id) : [],
            'group_tests'    => Db::all("SELECT g.title, g.starts_at, g.ends_at, m.role, m.added_at FROM group_test_members m JOIN group_tests g ON g.id = m.group_test_id WHERE m.student_id = ? AND g.status <> 'draft' ORDER BY g.starts_at", [$id]),
        ];
    }

    /**
     * Correct the name and mobile.
     *
     * @throws RuntimeException with the student's message
     */
    public static function update(int $id, string $name, string $phone): void
    {
        $name = Validate::name($name);
        $phone = Validate::phone($phone);
        $old = Db::one('SELECT phone FROM students WHERE id = ?', [$id]);
        Db::update('students', [
            'name'  => $name,
            'phone' => $phone,
            // A changed number is no longer one anybody confirmed.
        ] + (($old['phone'] ?? null) !== $phone ? ['phone_verified_at' => null] : []), 'id = ?', [$id]);
    }

    /** Every note a teacher wrote about them, and whether it was shown to them; never who wrote it. */
    /** The student's doubts, with the names of the files on each (never who answered). */
    private static function doubts(int $id): array
    {
        $extra = Doubts::filesReady() ? ', subject_id, chapter_id, files, reply_files, reply_link, resolved_at' : '';
        $rows = Db::all("SELECT question_id, body AS your_question, reply AS teacher_reply, status, created_at, replied_at$extra FROM doubts WHERE student_id = ? ORDER BY id", [$id]);
        foreach ($rows as &$r) {
            if (array_key_exists('files', $r)) {
                $r['files'] = array_column(Doubts::files($r['files']), 'name');
                $r['reply_files'] = array_column(Doubts::files($r['reply_files']), 'name');
            }
        }
        return $rows;
    }

    private static function teacherNotes(int $id): array
    {
        try {
            return array_map(static fn($r) => ['note' => $r['body'], 'written' => $r['created_at'], 'shown_to_you' => (bool)$r['show_student']],
                Db::all('SELECT body, created_at, show_student FROM teacher_feedback WHERE student_id = ? ORDER BY id', [$id]));
        } catch (PDOException $e) {
            return [];
        }
    }

    /**
     * Delete the account: identity gone, consent withdrawn, marks kept unnamed.
     * The caller signs the session out.
     */
    public static function erase(int $id): void
    {
        $s = Db::one('SELECT * FROM students WHERE id = ?', [$id]);
        if (!$s) {
            return;
        }
        Db::begin();
        try {
            Db::update('students', [
                'name' => self::DELETED_NAME, 'roll_no' => 'DEL-' . $id,
                'email' => null, 'phone' => null, 'email_verified_at' => null, 'phone_verified_at' => null,
                'google_sub' => null, 'ai_language' => null, 'preferred_ui' => null,
                'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                'is_active' => 0, 'deleted_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$id]);
            Db::run('UPDATE quiz_attempts SET student_name = ?, phone = NULL, email = NULL, ip_address = NULL WHERE student_id = ?', [self::DELETED_NAME, $id]);
            Doubts::eraseStudent($id);
            StudentRecord::erase($id);
            StudentDocs::erase($id);
            Chat::eraseStudent($id);
            Ptm::eraseStudent($id);
            Db::run('DELETE FROM doubts WHERE student_id = ?', [$id]);
            Db::run('DELETE FROM ai_questions WHERE student_id = ?', [$id]);
            Db::run('DELETE FROM student_questions WHERE student_id = ?', [$id]);
            Db::run('DELETE FROM note_views WHERE student_id = ?', [$id]);
            Lectures::eraseStudent($id);
            Badges::eraseStudent($id);
            Db::run('DELETE FROM student_logins WHERE student_id = ?', [$id]);
            // Out of every group test; their papers stay, unnamed, like any other.
            Db::run('DELETE FROM group_test_members WHERE student_id = ?', [$id]);
            // Teachers' notes on them (migration 046) go with the account.
            try {
                Db::run('DELETE FROM teacher_feedback WHERE student_id = ?', [$id]);
            } catch (PDOException $e) {
                // Before migration 046 there are none.
            }
            // Homework they handed in, files too (migration 048).
            Homework::erase($id);
            // Their written answers in class tests: photos and text; the marks stay (migration 053).
            TeacherTest::eraseStudent($id);
            // Tests on paper: the marks stay, the teacher's remark goes (migration 058).
            OfflineTest::eraseStudent($id);
            // Remarks on their report cards; the cards themselves were never stored (migration 060).
            ReportCard::eraseStudent($id);
            // Off every parent; a parent left with no child is deleted (migration 054).
            // Fee records stay: they are the institute's accounts (migration 055).
            Guardian::eraseStudent($id);
            // The enquiry the account was made from (migration 056).
            Enquiry::eraseStudent($id);
            // The admission form it came from, with its files (migration 085).
            Admission::eraseStudent($id);
            // Tickets about them, theirs and their parents', with files; and whom a survey was answered by
            // (the anonymous answers stay, as nobody can tell them apart) (migration 086).
            Ticket::eraseStudent($id);
            Survey::erase('s', $id);
            // What they asked the AI teacher on its page (migration 088).
            AiTutor::eraseStudent($id);
            Attendance::erase($id);
            // Out of every batch too (migration 042).
            Db::run('UPDATE students SET batch_id = NULL WHERE id = ?', [$id]);
            if (Batch::ready()) {
                Db::run('DELETE FROM student_batches WHERE student_id = ?', [$id]);
            }
            ContactMessage::forgetStudent($id);
            Consent::withdrawAccount($id);
            $email = mb_strtolower(trim((string)$s['email']));
            if ($email !== '') {
                Db::run("DELETE FROM otp_codes WHERE channel = 'email' AND target = ?", [$email]);
                // Devices signed in, and per-student feature settings, go with the account.
                Db::run('DELETE FROM student_sessions WHERE student_id = ?', [$id]);
                Db::run('DELETE FROM feature_access WHERE audience = ?', ['person:' . $id]);
                // Emails waiting or kept as sent copies go too; nothing more is sent.
                Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$email]);
                Db::run('DELETE FROM mail_optouts WHERE email = ?', [$email]);
            }
            Db::run('DELETE FROM login_attempts WHERE username IN (?, ?)',
                [mb_substr('student:' . $s['roll_no'], 0, 60), mb_substr('student:' . $email, 0, 60)]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }
}
