<?php

/**
 * Runs the files in migrations/, for the installer (install.php, every
 * file on an empty database) and the update page (pn_db_update.php, only
 * the files a database has not had).
 *
 * There is no table recording which migrations ran: the live sites were
 * built before one existed. A migration counts as done when what it
 * creates is there, so every file needs an entry in MARKERS, and
 * tools/test_migrator.php fails when one is missing.
 *
 * Takes a plain PDO and never touches Db or the session: the installer
 * runs before credentials exist, the update page before the app can boot
 * on a half-updated database.
 */

declare(strict_types=1);

final class Migrator
{
    /**
     * What each migration leaves behind. A migration is done when every
     * item is present: 't' a table, 'c' table.column, 'e' table.column
     * whose type mentions a value (an ENUM widened in place).
     * A new migration adds its line here, naming something it creates.
     */
    public const MARKERS = [
        '001_schema.sql'                 => [['t', 'admin_users'], ['t', 'questions'], ['t', 'app_settings']],
        '002_attempt_difficulty_level.sql' => [['c', 'quiz_attempts.difficulty_level']],
        '003_pattern_chapter_rules.sql'  => [['t', 'pattern_chapter_rules']],
        '004_superadmin.sql'             => [['e', 'admin_users.role', 'superadmin']],
        '005_features.sql'               => [['t', 'questions_trash'], ['t', 'subjects']],
        '006_test_engine.sql'            => [['c', 'attempt_answers.client_seq']],
        '007_pattern_category.sql'       => [['c', 'exam_patterns.category']],
        '008_students.sql'               => [['t', 'students']],
        '009_study_tools.sql'            => [['t', 'student_questions']],
        '010_ai_generator.sql'           => [['c', 'questions.skeleton_fingerprint'], ['t', 'ai_gen_questions'], ['t', 'ai_bank_reviews']],
        '011_rich_content_ai_fixer.sql'  => [['t', 'question_revisions'], ['t', 'ai_fixes']],
        '012_topics_generator_types.sql' => [['t', 'topics'], ['c', 'ai_gen_questions.passage_group']],
        '013_exam_center_ui.sql'         => [['c', 'quiz_attempts.ui_mode'], ['c', 'students.preferred_ui']],
        '014_publish_updates.sql'        => [['c', 'questions.origin_id'], ['c', 'questions_trash.origin_id']],
        '015_guest_blocks.sql'           => [['t', 'guest_blocks']],
        '016_student_ai_language.sql'    => [['c', 'students.ai_language']],
        '017_sign_in_otp.sql'            => [['t', 'otp_codes'], ['c', 'students.google_sub'], ['c', 'quiz_attempts.email_verified']],
        '018_consent_privacy.sql'        => [['t', 'consents'], ['t', 'student_logins'], ['c', 'students.deleted_at'], ['c', 'quiz_attempts.consent_id']],
        '019_partial_ladder.sql'         => [['c', 'exam_sections.partial_marks_1']],
        '020_practice_chapters.sql'      => [['c', 'quiz_attempts.chapter_ids']],
        '021_mail_queue.sql'             => [['t', 'mail_queue'], ['t', 'mail_optouts']],
        '022_result_links.sql'           => [['t', 'result_links']],
        '023_account_type.sql'           => [['c', 'students.account_type']],
        '024_feature_access.sql'         => [['t', 'feature_access'], ['t', 'student_sessions']],
        '025_plans.sql'                  => [['t', 'plans'], ['t', 'plan_purchases']],
        '026_payments.sql'               => [['t', 'payments']],
        '027_coupons.sql'                => [['t', 'coupons'], ['t', 'redeem_codes']],
        '028_posters.sql'                => [['t', 'posters']],
        '029_study_features.sql'         => [['t', 'notifications'], ['c', 'attempt_answers.mistake_type']],
        '030_group_tests.sql'            => [['t', 'group_test_members'], ['c', 'quiz_attempts.group_test_id']],
        '031_contact_and_blog.sql'       => [['t', 'contact_messages'], ['t', 'blog_posts']],
        '032_courses.sql'                => [['t', 'courses'], ['t', 'course_subjects']],
        '033_course_pages.sql'           => [['t', 'course_pages']],
        '034_plan_courses.sql'           => [['t', 'plan_courses']],
        '035_section_time.sql'           => [['t', 'attempt_sections'], ['c', 'exam_sections.time_limit_min'], ['c', 'exam_patterns.section_early_next']],
        '036_device_ips.sql'             => [['c', 'student_sessions.ip_address'], ['c', 'student_sessions.last_ip'], ['c', 'student_sessions.method']],
        '037_notes.sql'                  => [['t', 'note_sections'], ['t', 'note_categories'], ['t', 'note_chapters'], ['t', 'notes'], ['t', 'note_views']],
        '038_ai_fix_more.sql'            => [['c', 'ai_fixes.figure_problem'], ['c', 'ai_fixes.parts_done'], ['c', 'ai_fix_runs.question_ids']],
        '039_staff_security.sql'         => [['t', 'staff_logins'], ['t', 'staff_log_purges'], ['t', 'staff_recovery_codes'], ['c', 'admin_users.email'], ['c', 'admin_users.locked_until']],
        '040_mail_log_notices.sql'       => [['c', 'mail_queue.via'], ['c', 'admin_users.notices_seen_at']],
        '041_staff_permissions.sql'      => [['t', 'staff_permissions'], ['t', 'staff_audit']],
        '042_batches.sql'                => [['t', 'student_batches'], ['c', 'batches.category'], ['c', 'batches.session_label']],
        '043_teachers.sql'               => [['t', 'batch_teachers'], ['c', 'admin_users.phone'], ['c', 'admin_users.about']],
        '044_doubt_answerer.sql'         => [['c', 'doubts.replied_by_id']],
        '045_branches.sql'               => [['t', 'branches'], ['t', 'staff_branches'], ['c', 'batches.branch_id'], ['c', 'students.branch_id']],
        '046_teacher_extras.sql'         => [['t', 'teacher_feedback'], ['c', 'admin_users.staff_code'], ['c', 'batch_teachers.ends_on'], ['c', 'announcements.created_by_id']],
        '047_materials.sql'              => [['c', 'notes.kind'], ['c', 'notes.status'], ['c', 'notes.batch_id']],
        '048_homework.sql'               => [['t', 'homework'], ['t', 'homework_submissions']],
        '049_timetable.sql'              => [['t', 'class_slots'], ['t', 'class_sessions'], ['t', 'syllabus_progress']],
        '050_attendance.sql'             => [['t', 'staff_punches'], ['t', 'student_attendance'], ['t', 'attendance_requests']],
        '051_leave.sql'                  => [['t', 'staff_leaves'], ['c', 'class_sessions.cover_id']],
        '052_teacher_tests.sql'          => [['t', 'teacher_tests'], ['c', 'quiz_attempts.result_hidden']],
        '053_subjective.sql'             => [['t', 'answer_checks'], ['c', 'teacher_questions.marks']],
        '054_parents.sql'                => [['t', 'parents'], ['t', 'parent_students']],
        '055_fees.sql'                   => [['t', 'fee_payments'], ['t', 'fee_counters']],
        '056_crm.sql'                    => [['t', 'enquiries'], ['t', 'enquiry_notes']],
        '057_integrations.sql'           => [['t', 'lectures'], ['c', 'class_sessions.zoom_meeting_id']],
        '058_offline_tests.sql'          => [['t', 'offline_tests'], ['t', 'offline_marks']],
        '059_print_papers.sql'           => [['t', 'print_papers'], ['t', 'print_paper_items']],
        '060_report_cards.sql'           => [['t', 'report_terms'], ['t', 'report_remarks']],
        '061_question_topics.sql'        => [['c', 'questions.topic_id']],
        '062_question_verification.sql'  => [['c', 'questions.verified_at']],
        '063_tutors.sql'                 => [['t', 'tutors']],
        '064_tutor_papers.sql'           => [['c', 'chapters.tutor_open']],
        '065_tutor_products.sql'         => [['t', 'tutor_products'], ['t', 'tutor_purchases'], ['c', 'payments.tutor_id']],
        '066_class_punch.sql'            => [['t', 'class_requests'], ['c', 'staff_punches.session_id']],
        '067_assign_and_doubt_files.sql' => [['t', 'homework_students'], ['t', 'teacher_test_students'], ['c', 'doubts.reply_files']],
        '068_student_record.sql'         => [['t', 'staff_data_views'], ['c', 'students.admission_no']],
        '069_student_documents.sql'      => [['t', 'student_documents']],
        '070_batch_promotions.sql'       => [['t', 'batch_promotions']],
        '071_chat.sql'                   => [['t', 'chat_threads'], ['t', 'chat_members'], ['t', 'chat_messages']],
        '072_inbox_bulk.sql'             => [['t', 'bulk_messages'], ['c', 'students.notices_seen_at'], ['c', 'parents.notices_seen_at']],
        '073_calendar_ptm.sql'           => [['t', 'calendar_events'], ['t', 'ptm_days'], ['t', 'ptm_teachers'], ['t', 'ptm_bookings']],
        '074_fees_online.sql'            => [['c', 'payments.student_fee_id'], ['c', 'payments.payer_kind'], ['c', 'fee_payments.payment_id']],
        '075_late_fees.sql'              => [['t', 'fee_charges'], ['c', 'student_fees.late_fee_paise'], ['c', 'fee_structures.late_fee_paise']],
        '076_ledger.sql'                 => [['t', 'ledger_categories'], ['t', 'ledger_entries']],
        '077_payroll.sql'                => [['t', 'salary_profiles'], ['t', 'salary_runs'], ['t', 'salary_slips']],
        '078_question_stats.sql'         => [['t', 'question_stats']],
        '079_key_fixes.sql'              => [['c', 'attempt_answers.marked_key'], ['t', 'attempt_rescores'], ['t', 'key_challenges'], ['c', 'exam_patterns.challenge_hours'], ['c', 'teacher_tests.challenge_hours']],
        '080_strict_mode.sql'            => [['c', 'exam_patterns.strict_mode'], ['c', 'quiz_attempts.fullscreen_exits']],
        '081_lecture_review.sql'         => [['t', 'lecture_views'], ['c', 'lectures.review_note']],
        '082_badges.sql'                 => [['t', 'student_badges']],
        '083_tutor_extras.sql'           => [['t', 'tutor_product_note_sections'], ['c', 'coupons.for_kind'], ['c', 'tutors.google_sub']],
        '084_parent_from_student.sql'    => [['c', 'parent_students.confirmed_at'], ['c', 'parent_students.source']],
        '085_admission.sql'              => [['t', 'admission_applications'], ['t', 'application_files']],
        '086_surveys_tickets.sql'        => [['t', 'surveys'], ['t', 'survey_questions'], ['t', 'survey_responses'], ['t', 'survey_takers'], ['t', 'tickets'], ['t', 'ticket_messages']],
        '087_welcome.sql'                => [['c', 'students.welcomed_at']],
        '088_ai_teacher.sql'             => [['t', 'ai_chats'], ['t', 'ai_chat_messages']],
        '089_mock_uploads.sql'           => [['e', 'questions.source', 'mock'], ['t', 'mock_papers'], ['t', 'mock_paper_files'], ['t', 'mock_paper_questions']],
        '090_study_library.sql'          => [['t', 'note_class_batches'], ['c', 'notes.key_file_path'], ['c', 'notes.category_id'], ['c', 'note_categories.colour']],
        '091_tutor_paper_log.sql'        => [['t', 'tutor_paper_log']],
        '092_tutor_downloads.sql'        => [['c', 'print_papers.printed_at'], ['c', 'tutors.first_print_at']],
        '093_tutor_paper_design.sql'     => [['c', 'tutors.paper_design']],
        '094_tutor_sessions.sql'         => [['t', 'tutor_sessions'], ['t', 'tutor_logins']],
        '095_print_paper_options.sql'    => [['c', 'print_papers.options']],
        '096_ai_cache_reuse.sql'         => [['c', 'ai_cache.hits'], ['c', 'ai_cache.flags'], ['c', 'ai_cache.given']],
        '097_dpp.sql'                    => [['c', 'teacher_tests.kind'], ['c', 'teacher_questions.source'], ['t', 'dpp_drafts'], ['t', 'dpp_draft_items']],
        '098_own_dpp.sql'                => [['e', 'quiz_attempts.mode', 'dpp'], ['e', 'questions.source', 'dpp'], ['e', 'questions_trash.source', 'dpp']],
        '099_class_notes.sql'            => [['t', 'class_notes']],
    ];

    /** The migrations use MariaDB's IF NOT EXISTS on columns and keys. */
    public const MIN_MARIADB = '10.2.0';

    private const LOCK = 'pn_migrate';

    public static function dir(): string
    {
        return dirname(__DIR__) . '/migrations';
    }

    /** Every migration file on disk, in the order it must run. */
    public static function files(): array
    {
        $files = array_map('basename', glob(self::dir() . '/*.sql') ?: []);
        sort($files, SORT_STRING);
        return $files;
    }

    /** Null when the server can run the migrations, else why not. */
    public static function serverProblem(PDO $pdo): ?string
    {
        $version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
        if (stripos($version, 'mariadb') === false) {
            return 'This database server is not MariaDB (' . $version . '). The app needs MariaDB '
                . self::MIN_MARIADB . ' or newer; Hostinger and XAMPP both provide it.';
        }
        $plain = (string)preg_replace('/^(\d+\.\d+\.\d+).*/', '$1', $version);
        if (version_compare($plain, self::MIN_MARIADB, '<')) {
            return 'MariaDB ' . $plain . ' is too old. The app needs ' . self::MIN_MARIADB . ' or newer.';
        }
        return null;
    }

    /** True when the database holds no tables at all: the only state the installer accepts. */
    public static function isEmpty(PDO $pdo): bool
    {
        return (int)$pdo->query(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        )->fetchColumn() === 0;
    }

    /** Files on disk that have no marker, or markers with no file: both are mistakes. */
    public static function unmarked(): array
    {
        $files = self::files();
        return [
            'files'   => array_values(array_diff($files, array_keys(self::MARKERS))),
            'markers' => array_values(array_diff(array_keys(self::MARKERS), $files)),
        ];
    }

    /** file => done?, for every migration on disk. */
    public static function status(PDO $pdo): array
    {
        $out = [];
        foreach (self::files() as $file) {
            $out[$file] = isset(self::MARKERS[$file]) && self::markersPresent($pdo, self::MARKERS[$file]);
        }
        return $out;
    }

    /** The files still to run, in order. */
    public static function pending(PDO $pdo): array
    {
        return array_keys(array_filter(self::status($pdo), static fn(bool $done): bool => !$done));
    }

    /**
     * Runs the given files in order. $say gets one line per step. Stops
     * at the first failing statement and throws; files already run stay
     * run (each is safe to run again, so the cure is to fix and rerun).
     */
    public static function run(PDO $pdo, array $files, ?callable $say = null): int
    {
        $say ??= static function (string $line): void {};
        if ($files === []) {
            return 0;
        }
        if ((int)$pdo->query("SELECT GET_LOCK('" . self::LOCK . "', 0)")->fetchColumn() !== 1) {
            throw new RuntimeException('Another update is running right now. Wait for it to finish, then try again.');
        }
        try {
            $total = 0;
            foreach ($files as $file) {
                $path = self::dir() . '/' . basename((string)$file);
                if (!is_readable($path)) {
                    throw new RuntimeException('migrations/' . basename((string)$file) . ' is not on the server. Upload the whole migrations folder.');
                }
                $statements = self::split((string)file_get_contents($path));
                $say('Running ' . $file . ' (' . count($statements) . ' statements)');
                foreach ($statements as $n => $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (PDOException $e) {
                        $begin = (string)preg_replace('/\s+/', ' ', substr($sql, 0, 160));
                        throw new RuntimeException($file . ', statement ' . ($n + 1) . ' of ' . count($statements)
                            . ' failed: ' . $e->getMessage() . ' The statement began: ' . $begin, 0, $e);
                    }
                }
                $total += count($statements);
            }
            return $total;
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('" . self::LOCK . "')");
        }
    }

    /** A migration file as single statements; comments dropped, quotes respected. */
    public static function split(string $sql): array
    {
        $out = [];
        $cur = '';
        $len = strlen($sql);
        $quote = null;
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($quote !== null) {
                $cur .= $c;
                if ($c === '\\' && $quote !== '`') {
                    $cur .= $next;
                    $i++;
                } elseif ($c === $quote) {
                    if ($next === $quote) {
                        $cur .= $next;
                        $i++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }
            if (($c === '-' && $next === '-') || $c === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end;
                $cur .= "\n";
                continue;
            }
            if ($c === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 1;
                continue;
            }
            if ($c === '\'' || $c === '"' || $c === '`') {
                $quote = $c;
                $cur .= $c;
                continue;
            }
            if ($c === ';') {
                if (trim($cur) !== '') {
                    $out[] = trim($cur);
                }
                $cur = '';
                continue;
            }
            $cur .= $c;
        }
        if (trim($cur) !== '') {
            $out[] = trim($cur);
        }
        return $out;
    }

    private static function markersPresent(PDO $pdo, array $markers): bool
    {
        foreach ($markers as $m) {
            if ($m[0] === 't') {
                $st = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
                $st->execute([$m[1]]);
            } else {
                [$table, $column] = explode('.', $m[1], 2);
                $st = $pdo->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
                $st->execute([$table, $column]);
            }
            $found = $st->fetchColumn();
            if ($found === false) {
                return false;
            }
            if ($m[0] === 'e' && stripos((string)$found, "'" . $m[2] . "'") === false) {
                return false;
            }
        }
        return true;
    }
}
