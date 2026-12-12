<?php

/**
 * The super admin's Control Panel (super/control.php): every feature that
 * can be switched off for the whole site, in one list, and the one place
 * that says whether it is on.
 *
 * Off means gone for students, admins and staff alike: out of every
 * menu, its pages answer "not available", its emails stop, and its Feature
 * access value reads as none. The super admin alone still opens its pages,
 * under a band saying it is off, to prepare it before switching it on.
 * Nothing is deleted; switching on brings it all back.
 *
 * Features that already had a switch keep their own setting (notes, AI
 * generator, AI fixer), so a feature has one switch, read here or there.
 * The others are "feature_<key>", on until switched off, so an updated site
 * looks as it did. The core (practice, mock papers, results, the bank,
 * students, settings, super admin) is never listed.
 */

declare(strict_types=1);

final class Features
{
    public const GROUPS = [
        'institute' => 'Institute',
        'students' => 'Students',
        'content'  => 'Content',
        'ai'       => 'AI',
        'money'    => 'Money',
        'public'   => 'Public site',
    ];

    /** key => [label, group, what it is, who uses it] */
    public const LIST = [
        'leave'        => ['Leave and substitutes', 'institute', 'Teachers ask for leave; the admin approves it and puts a substitute on each class.', 'Teachers and admins'],
        'payroll'      => ['Staff salaries', 'institute', 'Salary profiles (monthly, by teaching hours or by classes), each month\'s slips with unpaid leave cut, and paying them onto the book. Each staff member sees their own slips.', 'Admins and staff'],
        'ledger'       => ['Income and expenses', 'institute', 'The institute\'s book of money spent and received outside fees and plans, with bills, and each month\'s statement.', 'Admins'],
        'fees_online'  => ['Online fees', 'institute', 'Students and parents pay fee instalments online through the gateway set up under Payment settings; the receipt comes by email. Needs Institute fees.', 'Students, parents and admins'],
        'fees'         => ['Institute fees', 'institute', 'Fee structures for batches, instalments, payments recorded at the office with receipts, reminders by email.', 'Admins, students and parents'],
        'videos'       => ['Recorded lectures', 'institute', 'Lectures on unlisted YouTube or a video host (Bunny Stream, VdoCipher), for a batch, with the student\'s name over the player. Off until switched on.', 'Students and admins'],
        'zoom'         => ['Zoom classes', 'institute', 'A Zoom meeting made for a class, and its cloud recording sent to the video host as a lecture. Needs the institute\'s Zoom account. Off until switched on.', 'Teachers and students'],
        'messaging'    => ['SMS and WhatsApp to parents', 'institute', 'Absent alerts to a parent\'s mobile by SMS (MSG91, DLT templates) or WhatsApp (Cloud API), beside the email. Off until switched on.', 'Parents'],
        'crm'          => ['Enquiries and admission', 'institute', 'Enquiries from walk-ins, calls and the Contact page, follow-up days, demo classes, and admission into a student account.', 'Admins'],
        'admission'    => ['Admission desk', 'institute', 'One form admits a student: account, record and photo, documents, parent, fee account and first payment. The admin may also open an admission form for the public. Off until switched on.', 'Admins and the public'],
        'tutors'       => ['Teacher users', 'money', 'Teachers outside the institute sign up with an email code to buy the paper builder and content. They never see students. Off until switched on.', 'Outside teachers and the super admin'],
        'parents'      => ['Parent accounts', 'institute', 'Parents and guardians sign in with an email code and follow their child: attendance, homework, results, teachers\' notes. Absent alerts by email.', 'Parents and admins'],
        'class_tests'  => ['Class tests', 'institute', 'Teachers keep their own questions, build tests for their batches and publish the results.', 'Teachers, students and admins'],
        'dpp'          => ['DPP from teachers', 'institute', 'A teacher sets a DPP (daily practice problems) for their batches, from their own questions and the bank, or written by the AI from what they taught or pictures of their notes, each question checked by a second AI. Students do it online with or without a time limit and see the result at once; it prints too. Never on a report card.', 'Teachers and students'],
        'report_cards' => ['Report cards', 'institute', 'A term of a batch: each student\'s card from published tests, attendance and homework, a teacher\'s remark, published to students and parents and printed.', 'Admins, teachers, students and parents'],
        'offline_tests' => ['Offline tests', 'institute', 'Marks of tests sat on paper, typed in or taken from a list by teachers and admins; students and parents see them once published.', 'Teachers, admins, students and parents'],
        'attendance'   => ['Attendance', 'institute', 'Teachers punch in and out with their phone\'s location, take students\' attendance in each class and see their teaching hours.', 'Students, teachers and admins'],
        'timetable'    => ['Timetable and classes', 'institute', 'Each batch\'s weekly timetable, live class links, classes marked taught or cancelled, and syllabus progress.', 'Students, teachers and admins'],
        'at_risk'      => ['Students at risk', 'institute', 'A list of students who need a look, each with the reasons: attendance low, marks low or falling, no test lately, homework not handed in, a fee long overdue (never shown to teachers). Limits set by the admin; an optional weekly email with the counts.', 'Admins and teachers'],
        'surveys'      => ['Feedback surveys', 'institute', 'Anonymous surveys for a batch\'s students or parents: teachers rated, "would you recommend us", ratings and written answers. Staff see only what everyone said together, from five answers on.', 'Admins, teachers, students and parents'],
        'tickets'      => ['Tickets', 'institute', 'A student or parent raises a complaint or request with a category; the office answers, gives it to an admin and marks it resolved, with the time to answer.', 'Admins, students and parents'],
        'class_notes'  => ['Class notes', 'institute', 'After a class its teacher leaves a short note and photos or PDFs (the board, a sheet, what to do next); the batch\'s students see them on their Classes page at once. Never shown to parents. Needs the timetable.', 'Teachers, students and admins'],
        'homework'     => ['Homework', 'institute', 'Teachers set work for their batches; students hand it in as photos or a PDF and see the marks.', 'Students, teachers and admins'],
        'branches'     => ['Branches', 'institute', 'Several centres: each batch, student and staff member belongs to one; an admin can be kept to their own. Off: one centre, and the word never shows.', 'Super admin, admins and staff'],
        'daily_set'    => ['Daily revision', 'students', 'Ten questions a day from each student\'s mistakes and weak chapters.', 'Students'],
        'group_tests'  => ['Group tests', 'students', 'One paper sat together at a set time, made by students or staff.', 'Students and staff'],
        'notebook'     => ['Notebook', 'students', 'Bookmarks, "understood", retrying the questions missed and practice from the notebook.', 'Students'],
        'progress'     => ['Progress map', 'students', 'The chapter map, speed and accuracy, and "Chapters to revise" on the dashboard.', 'Students'],
        'doubts'       => ['Doubts', 'students', 'Students ask a teacher about a question; staff answer under Students, Doubts.', 'Students and staff'],
        'chat'         => ['Messages', 'institute', 'Conversations inside the app: teachers with their students and those students\' parents, students and parents with their teachers and the office. No mobile number or email is shown; the office can read them.', 'Students, parents, teachers and admins'],
        'badges'       => ['Badges', 'students', 'Badges students earn by rule: their first test, days in a row, questions answered, full marks, first in a test, lectures watched. Nothing to buy or win; marking never reads them.', 'Students, their teachers and parents'],
        'signin_news'  => ['What is new, at sign-in', 'institute', 'A window after signing in with what came since the person last looked: a student\'s or parent\'s inbox, a staff member\'s bell. Once per sign-in, only when there is news; "Got it" marks it seen, "Later" keeps it for the next sign-in. Never during a test.', 'Students, parents, teachers and staff'],
        'demo'         => ['Try the app (demo)', 'students', 'A visitor looks round the student side and sits a short demo test with no sign-up, no code and nothing typed; nothing about them is kept. Needs the demo questions chosen under Settings > Demo.', 'Visitors'],
        'result_stats' => ['How others did, on results', 'students', 'Under each question of a result: its level, and of the students who sat it the share who attempted it and who got it right (that test\'s own papers, else the whole bank\'s). Counts only, never a name; shown only with enough students.', 'Students'],
        'leaderboard'  => ['Rank and leaderboard', 'students', 'Rank and percentile on results, the mock paper leaderboard and group standings.', 'Students'],
        'exam_center'  => ['Exam Center screen', 'students', 'The computer-based exam\'s own test screen. Off: every paper uses the Modern screen.', 'Students'],
        'paper_builder' => ['Papers to print', 'content', 'Editors, admins and teachers build a DPP or paper from the bank and print it, or save it as PDF, with an answer key and a Set B.', 'Staff'],
        'notes'        => ['Study notes', 'content', 'Notes staff upload and students read on the site.', 'Students and staff'],
        'posters'      => ['Posters carousel', 'content', 'Pictures that turn at the top of the dashboard and the test lists.', 'Students and staff'],
        'ai_teacher'   => ['AI teacher (students)', 'ai', 'Explain with AI, a similar question, the test review and the weekly plan. Needs the AI helper on (AI helpers).', 'Students'],
        'own_dpp'      => ['Own DPPs with the AI', 'ai', 'A student asks the AI for a DPP of a chapter (level, length, kinds); each question is solved again by a second AI and only the ones both agree on are kept, then the student does it at once and sees the result. Never in the question bank. How many a day is set under Feature access. Needs the AI generator\'s key (AI settings).', 'Students'],
        'ai_ask'       => ['AI teacher page', 'ai', 'A page where a student asks the AI teacher any study question, typed or as a photo, and can send an answer on to a teacher as a doubt. Conversations are kept six months and the office can read them. Needs AI teacher (students) on; closed while a test of theirs is running.', 'Students and admins'],
        'ai_generator' => ['AI generator', 'ai', 'AI writes draft questions for staff to review before they reach the bank.', 'Staff'],
        'ai_fixer'     => ['AI fixer', 'ai', 'AI checks the bank (wording, LaTeX, solutions, options, keys and figures) and proposes fixes.', 'Staff'],
        'plans'        => ['Plans and online payment', 'money', 'Paid plans, checkout and receipts. Plans already bought keep working.', 'Students and staff'],
        'coupons'      => ['Offer and redeem codes', 'money', 'Discount codes at checkout and codes that start a plan.', 'Students and staff'],
        'blog'         => ['Blog', 'public', 'Articles on the public site, written under Students, Blog.', 'Public and staff'],
        'course_pages' => ['Course pages', 'public', 'A public page for each course.', 'Public and staff'],
        'pricing'      => ['Pricing page', 'public', 'The public page of plans and prices (needs plans on).', 'Public'],
        'calendar'     => ['Calendar', 'institute', 'Holidays, exams and events for everyone, a branch, a course or a batch. On a holiday the classes are off.', 'Admins, teachers, students and parents'],
        'ptm'          => ['Parent-teacher meetings', 'institute', 'Meeting days with each teacher\'s hours; parents book a time with each of their child\'s teachers, with a reminder the day before.', 'Admins, teachers and parents'],
        'bulk'         => ['Message to many', 'institute', 'Admins send one notice or email to a batch\'s students or parents, every student or parent, or enquiries.', 'Admins, students and parents'],
        'contact'      => ['Contact page', 'public', 'The public form, teacher accounts\' Help & support form, and their inbox under Students, Messages.', 'Public and staff'],
    ];

    /**
     * Features a preset never touches (decision F79): an outside service that
     * needs the owner's own account, money taken online, the owner's product
     * for outside teachers, the AI with its running cost, and branches.
     */
    public const PRESET_SKIP = ['videos', 'zoom', 'messaging', 'tutors', 'fees_online', 'branches', 'ai_teacher', 'ai_ask', 'own_dpp', 'ai_generator', 'ai_fixer'];

    /**
     * Starting sets of features for a kind of institute (F79): key => [name,
     * what it gives, the features it switches off]. Every other feature not
     * in PRESET_SKIP is switched on. A preset only switches: nothing is
     * deleted, and the switches stay the super admin's after it.
     */
    public const PRESETS = [
        'coaching' => ['Coaching institute', 'Everything: batches and classes, attendance, homework, fees, parents, class tests, practice and mock papers, plans for sale and the public site.', []],
        'school'   => ['School', 'Classes, attendance, homework, report cards, fees and parents, with practice. No ranks, group tests, exam centre screen or plans for sale.',
            ['group_tests', 'leaderboard', 'exam_center', 'plans', 'coupons', 'pricing']],
        'govt'     => ['Government exam test series', 'Online practice and mock papers, ranks, notes and plans for sale. No batches\' classes, attendance, homework, fees or parents.',
            ['leave', 'payroll', 'ledger', 'fees', 'crm', 'admission', 'parents', 'class_tests', 'dpp', 'report_cards', 'offline_tests', 'attendance', 'timetable', 'class_notes', 'homework', 'chat', 'calendar', 'ptm', 'bulk', 'at_risk', 'surveys']],
    ];

    /** The preset that fits the Site profile's kind of institute, or null. */
    public const PRESET_FOR_SITE = ['jee_neet' => 'coaching', 'school' => 'school', 'govt' => 'govt'];
    /** Staff menu keys (includes/header.php) and the feature each belongs to. */
    public const NAV = [
        'doubts' => 'doubts', 'teacher-doubts' => 'doubts', 'chat' => 'chat', 'teacher-chat' => 'chat', 'bulk' => 'bulk', 'calendar' => 'calendar', 'teacher-calendar' => 'calendar', 'ptm' => 'ptm', 'teacher-ptm' => 'ptm', 'messages' => 'contact', 'posters' => 'posters', 'blog' => 'blog',
        'course-pages' => 'course_pages', 'group-tests' => 'group_tests', 'plans' => 'plans',
        'payments' => 'plans', 'notes' => 'notes', 'note-folders' => 'notes', 'notes-review' => 'notes', 'teacher-materials' => 'notes',
        'homework' => 'homework', 'teacher-homework' => 'homework',
        'at-risk' => 'at_risk', 'teacher-at-risk' => 'at_risk',
        'surveys' => 'surveys', 'teacher-feedback' => 'surveys', 'tickets' => 'tickets',
        'timetable' => 'timetable', 'teacher-classes' => 'timetable', 'teacher-syllabus' => 'timetable', 'class-notes' => 'class_notes',
        'attendance' => 'attendance', 'teacher-punch' => 'attendance', 'teacher-hours' => 'attendance',
        'leave' => 'leave', 'teacher-leave' => 'leave',
        'class-tests' => 'class_tests', 'teacher-tests' => 'class_tests', 'teacher-questions' => 'class_tests', 'teacher-dpp' => 'dpp',
        'offline-tests' => 'offline_tests', 'teacher-offline' => 'offline_tests',
        'print-papers' => 'paper_builder', 'teacher-print-papers' => 'paper_builder',
        'report-cards' => 'report_cards', 'teacher-report-cards' => 'report_cards',
        'parents' => 'parents',
        'tutors' => 'tutors', 'tutor-products' => 'tutors',
        'enquiries' => 'crm', 'admission' => 'admission',
        'lectures' => 'videos', 'teacher-lectures' => 'videos',
        'fees' => 'fees', 'fee-structures' => 'fees', 'ledger' => 'ledger', 'payroll' => 'payroll', 'teacher-salary' => 'payroll', 'my-salary' => 'payroll',
        'ai-generate' => 'ai_generator', 'ai-review' => 'ai_generator', 'ai-questions' => 'ai_generator',
        'ai-fixed' => 'ai_fixer', 'ai-fix-run' => 'ai_fixer',
        'ai-chats' => 'ai_ask', 'ai-explanations' => 'ai_teacher',
    ];

    /** Feature access values (lib/Access.php) that read as none while their feature is off. */
    public const ACCESS = [
        'daily_set' => 'daily_set', 'group_tests' => 'group_tests', 'retry_practice' => 'notebook',
        'progress' => 'progress', 'doubts_per_day' => 'doubts', 'leaderboard' => 'leaderboard',
        'exam_center' => 'exam_center', 'notes' => 'notes', 'ai_per_day' => 'ai_teacher', 'lectures' => 'videos',
        'own_dpp' => 'own_dpp',
    ];

    /** Features whose switch is a setting of their own, off until switched on (older ones, and branches: F23). */
    private const OWN_SETTING = ['branches' => 'branches_enabled', 'notes' => 'notes_enabled', 'ai_generator' => 'aigen_enabled', 'ai_fixer' => 'aifix_enabled',
        // Outside services (migration 057): off until the owner gives the account and switches them on.
        'videos' => 'videos_enabled', 'zoom' => 'zoom_enabled', 'messaging' => 'messaging_enabled',
        // Teacher users (migration 063): a product to sell, off until the owner opens it.
        'tutors' => 'tutors_enabled',
        // Fees paid online (migration 074): real money, off until the admin's gateway is ready and it is switched on.
        'fees_online' => 'fees_online_enabled',
        // Admission (migration 085): a public form for strangers' details, off until the owner opens it.
        'admission' => 'admission_enabled'];

    /** The features switched off and opened by the super admin on this request, for the band. */
    private static array $shownOff = [];

    public static function on(string $key): bool
    {
        if (!isset(self::LIST[$key])) {
            throw new InvalidArgumentException("Unknown feature $key");
        }
        if (isset(self::OWN_SETTING[$key])) {
            return get_setting(self::OWN_SETTING[$key]) === '1';
        }
        return get_setting('feature_' . $key) !== '0';
    }

    public static function set(string $key, bool $on): void
    {
        if (!isset(self::LIST[$key])) {
            throw new InvalidArgumentException("Unknown feature $key");
        }
        set_setting(self::OWN_SETTING[$key] ?? 'feature_' . $key, $on ? '1' : '0');
    }

    /** On, or the super admin looking: whether a menu item or a link is drawn. */
    public static function visible(string $key): bool
    {
        return self::on($key) || Auth::isSuper();
    }

    /** Whether a Feature access value is held at none by a feature switched off. */
    public static function accessOff(string $feature): bool
    {
        return isset(self::ACCESS[$feature]) && !self::on(self::ACCESS[$feature]);
    }

    /** Whether a staff menu item is hidden (its feature off, and not the super admin). */
    public static function navHidden(string $navKey): bool
    {
        return isset(self::NAV[$navKey]) && !self::visible(self::NAV[$navKey]);
    }

    /** Whether a staff menu item belongs to a feature switched off (the super admin sees it, marked). */
    public static function navOff(string $navKey): bool
    {
        return isset(self::NAV[$navKey]) && !self::on(self::NAV[$navKey]);
    }

    /**
     * At the top of a feature's page. Off: "not available" to everyone but
     * the super admin, who sees the page under a band. Call it after the
     * page's own sign-in check.
     */
    public static function guard(string $key): void
    {
        if (self::on($key)) {
            return;
        }
        if (Auth::isSuper()) {
            self::$shownOff[$key] = self::LIST[$key][0];
            return;
        }
        self::notAvailable();
    }

    /** The labels of the features off on this page, for the band (includes/header.php, student_shell.php). */
    public static function shownOff(): array
    {
        return array_values(self::$shownOff);
    }

    /** A plain 404 page; a request for JSON gets JSON. */
    public static function notAvailable(): void
    {
        http_response_code(404);
        header('X-Robots-Tag: noindex');
        $wantsJson = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if ($wantsJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'This is not available.']);
            exit;
        }
        $name = e(brand_name());
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>Not available - ' . $name . '</title>' . favicon_tag()
            . '<link rel="stylesheet" href="' . e(asset_url('assets/css/tokens.css')) . '">'
            . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'font-family:var(--font-ui);background:var(--s-page);color:var(--s-ink);}'
            . '.box{max-width:420px;margin:var(--space-4);padding:var(--space-6);background:var(--s-card);'
            . 'border:1px solid var(--s-line-soft);border-radius:var(--s-radius-lg);text-align:center;}'
            . 'h1{font-size:20px;margin:0 0 8px;}p{margin:0 0 16px;color:var(--s-ink-dim);line-height:1.5;}'
            . 'a{color:var(--s-primary);font-weight:600;}</style></head><body><div class="box">'
            . '<h1>Not available</h1><p>This page is not available on ' . $name . '.</p>'
            . '<a href="' . e(url('')) . '">Go to the homepage</a></div></body></html>';
        exit;
    }

    /**
     * What switching a feature off would leave hanging, in words, for the
     * warning before it is switched off. Empty when nothing is in use.
     *
     * @return string[]
     */
    public static function inUse(string $key): array
    {
        $out = [];
        try {
            switch ($key) {
                case 'plans':
                    $n = (int)Db::value('SELECT COUNT(DISTINCT student_id) FROM plan_purchases WHERE starts_at <= NOW() AND ends_at > NOW()');
                    if ($n) {
                        $out[] = $n . ' ' . ($n === 1 ? 'user has' : 'users have') . ' a plan running. It keeps working until it ends; no new plan can be bought.';
                    }
                    break;
                case 'group_tests':
                    $n = (int)Db::value("SELECT COUNT(*) FROM group_tests WHERE status = 'scheduled' AND ends_at > NOW()");
                    if ($n) {
                        $out[] = $n . ' group ' . ($n === 1 ? 'test is' : 'tests are') . ' scheduled or running. Its members cannot open it while this is off.';
                    }
                    break;
                case 'doubts':
                    $n = (int)Db::value("SELECT COUNT(*) FROM doubts WHERE status = 'open'");
                    if ($n) {
                        $out[] = $n . ' ' . ($n === 1 ? 'doubt waits' : 'doubts wait') . ' for an answer. Staff cannot answer while this is off.';
                    }
                    break;
                case 'notes':
                    $n = (int)Db::value('SELECT COUNT(*) FROM notes WHERE is_active = 1');
                    if ($n) {
                        $out[] = $n . ' ' . ($n === 1 ? 'note is' : 'notes are') . ' shown to students now.';
                    }
                    break;
                case 'contact':
                    $n = ContactMessage::waiting();
                    if ($n) {
                        $out[] = $n . ' contact ' . ($n === 1 ? 'message waits' : 'messages wait') . ' in the inbox.';
                    }
                    break;
                case 'blog':
                    $n = (int)Db::value("SELECT COUNT(*) FROM blog_posts WHERE status = 'published'");
                    if ($n) {
                        $out[] = $n . ' published ' . ($n === 1 ? 'article goes' : 'articles go') . ' off the site, and out of search results in time.';
                    }
                    break;
                case 'course_pages':
                    $n = (int)Db::value("SELECT COUNT(*) FROM course_pages WHERE status = 'published'");
                    if ($n) {
                        $out[] = $n . ' published course ' . ($n === 1 ? 'page goes' : 'pages go') . ' off the site.';
                    }
                    break;
            }
        } catch (Throwable $e) {
            error_log('feature in use: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * What a preset would change now: key => [name, on now, on after], only
     * the switches that move. Changes nothing.
     */
    public static function presetPlan(string $preset): array
    {
        if (!isset(self::PRESETS[$preset])) {
            throw new InvalidArgumentException('Choose one of the presets.');
        }
        $off = self::PRESETS[$preset][2];
        $plan = [];
        foreach (self::LIST as $key => $f) {
            if (in_array($key, self::PRESET_SKIP, true)) {
                continue;
            }
            $now = self::on($key);
            $after = !in_array($key, $off, true);
            if ($now !== $after) {
                $plan[$key] = [$f[0], $now, $after];
            }
        }
        return $plan;
    }

    /**
     * Apply a plan made by presetPlan() and shown to the super admin: exactly
     * those switches, one line in Staff activity.
     */
    public static function applyPreset(string $preset, array $plan, ?array $staff = null): int
    {
        if (!isset(self::PRESETS[$preset])) {
            throw new InvalidArgumentException('Choose one of the presets.');
        }
        $n = 0;
        foreach ($plan as $key => [, , $after]) {
            if (isset(self::LIST[$key]) && !in_array($key, self::PRESET_SKIP, true)) {
                self::set($key, (bool)$after);
                $n++;
            }
        }
        $on = array_keys(array_filter($plan, static fn($p) => $p[2]));
        $off = array_keys(array_filter($plan, static fn($p) => !$p[2]));
        StaffAudit::log('control.preset', self::PRESETS[$preset][0], ['on' => implode(', ', $on), 'off' => implode(', ', $off)], $staff);
        return $n;
    }
}
