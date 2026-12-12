<?php

declare(strict_types=1);

/**
 * The public site: the homepage and the pages anyone can read without
 * signing in (features, exams, pricing, blog, contact and the rest).
 *
 * Which pages exist, what they are called, the live numbers they quote
 * and the structured data they carry are decided here, so the menu, the
 * sitemap, llms.txt and the noindex rule in config.php can never
 * disagree about them. Every word of the pages themselves is in
 * includes/home_content.php; the markup they share is
 * includes/public_shell.php.
 *
 * Numbers are never typed in: they are counted from the database and
 * rounded down ("24,000+"), so the site cannot claim more than it has
 * and needs no editing as the bank grows.
 */
final class PublicSite
{
    /**
     * key => [path as linked, file, menu label]. A page whose file is not
     * there (yet) is left out of the menu and the sitemap.
     */
    public const PAGES = [
        'home'         => ['',             'index.php',        'Home'],
        'features'     => ['features',     'features.php',     'Features'],
        'why-us'       => ['why-us',       'why-us.php',       'Why us'],
        'exams'        => ['exams',        'exams.php',        'Exams'],
        'courses'      => ['courses/',     'courses/index.php', 'Courses'],
        'how-it-works' => ['how-it-works', 'how-it-works.php', 'How it works'],
        'group-tests'  => ['group-tests',  'group-tests.php',  'Group tests'],
        'chapters'     => ['chapters',     'chapters.php',     'Chapters'],
        'pricing'      => ['pricing',      'pricing.php',      'Pricing'],
        'guide'        => ['guide',        'guide.php',        'Study guide'],
        'faq'          => ['faq',          'faq.php',          'FAQ'],
        'blog'         => ['blog/',        'blog/index.php',   'Blog'],
        'about'        => ['about',        'about.php',        'About'],
        'admission'    => ['admission',    'admission.php',    'Admission'],
        'contact'      => ['contact',      'contact.php',      'Contact'],
    ];

    /** The top bar; the rest are in the footer. */
    private const TOP_NAV = ['features', 'exams', 'courses', 'pricing', 'blog', 'about', 'contact'];

    /** Files outside PAGES that also belong in search results. */
    private const ALSO_INDEXED = ['robots.php', 'sitemap.php', 'llms.php', 'blog/post.php', 'courses/page.php'];

    /** How long the counted people and papers are kept before counting again. */
    private const STATS_TTL = 1800;

    private static ?array $ctx = null;

    // ---- pages ---------------------------------------------------------------------------

    /** Whether config.php may leave this page open to search engines. */
    public static function indexable(string $appPage): bool
    {
        if (in_array($appPage, self::ALSO_INDEXED, true)) {
            return true;
        }
        foreach (self::PAGES as [, $file]) {
            if ($appPage === $file) {
                return true;
            }
        }
        return false;
    }

    /** Whether a page is offered at all with today's files and settings. */
    public static function has(string $key): bool
    {
        if (!isset(self::PAGES[$key]) || !is_file(APP_ROOT . '/' . self::PAGES[$key][1])) {
            return false;
        }
        // A feature switched off in the Control Panel takes its page with it
        // (the super admin still sees it, to prepare it).
        $feature = ['group-tests' => 'group_tests', 'pricing' => 'pricing', 'courses' => 'course_pages', 'blog' => 'blog', 'contact' => 'contact'][$key] ?? null;
        if ($feature !== null && !Features::visible($feature)) {
            return false;
        }
        $x = self::ctx();
        return match ($key) {
            'group-tests' => $x['accounts'],
            'pricing'     => (bool)$x['plans'],
            // Exam facts and the study guide exist only in the words written
            // for the exams; the generic words leave them out.
            'exams'       => !empty($x['c']['exams']['items']),
            'guide'       => !empty($x['c']['guide']['items']),
            // Written by the institute (admin/course_pages.php); none published, no page.
            'courses'     => $x['coursePages'] !== [],
            // Open only while an admin has opened the form for a batch (migration 085).
            'admission'   => Admission::publicOpen(),
            default       => true,
        };
    }

    public static function href(string $key, string $hash = ''): string
    {
        return url(self::PAGES[$key][0]) . ($hash !== '' ? '#' . $hash : '');
    }

    public static function abs(string $key): string
    {
        return public_url(self::PAGES[$key][0]);
    }

    public static function label(string $key): string
    {
        return self::PAGES[$key][2];
    }

    /** @return array<int, array{0:string,1:string,2:string}> key, label, href */
    public static function nav(): array
    {
        $out = [];
        foreach (self::TOP_NAV as $key) {
            if (self::has($key)) {
                $out[] = [$key, self::label($key), self::href($key)];
            }
        }
        return $out;
    }

    // ---- what every page needs ----------------------------------------------------------

    /**
     * Everything the public pages read, worked out once per request.
     */
    public static function ctx(): array
    {
        if (self::$ctx !== null) {
            return self::$ctx;
        }
        $brand = brand_name();
        $loginMode = Student::loginMode();

        $chapterRows = [];
        $mockCount = 0;
        try {
            $chapterRows = Db::all(
                "SELECT c.category, c.name, COUNT(q.id) AS n
                   FROM chapters c
                   JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1
                  WHERE c.is_visible = 1
                  GROUP BY c.id
                  ORDER BY c.category, c.sort_order, c.name"
            );
            $mockCount = (int)Db::value("SELECT COUNT(*) FROM exam_patterns WHERE mode = 'mock' AND is_active = 1");
        } catch (Throwable $e) {
            // The pages still work without the numbers; the parts that
            // need them hide themselves.
            error_log('public counts: ' . $e->getMessage());
        }
        $byCategory = [];
        $questionCount = 0;
        foreach ($chapterRows as $r) {
            $byCategory[$r['category']][] = $r;
            $questionCount += (int)$r['n'];
        }

        $phone    = trim((string)get_setting('contact_phone'));
        $email    = trim((string)get_setting('contact_email'));
        $whatsapp = preg_replace('/\D+/', '', (string)get_setting('contact_whatsapp'));

        $accounts = $loginMode !== Student::LOGIN_OFF;
        $studentSignedIn = Student::id() !== null;
        // A guest's details count only while guests may still sit tests.
        $studentKnown = $studentSignedIn
            || (!empty($_SESSION['student']) && $loginMode !== Student::LOGIN_REQUIRED);
        $signupOpen = !$studentSignedIn && Student::signupOpen();

        $selfAccounts = false;
        $plans = [];
        try {
            $selfAccounts = $signupOpen
                || (bool)Db::value("SELECT 1 FROM students WHERE signup_source <> 'staff' AND is_active = 1 LIMIT 1");
            if ($accounts && $selfAccounts) {
                $plans = Plans::all(true);
            }
        } catch (Throwable $e) {
            error_log('public plans: ' . $e->getMessage());
        }

        $file = SiteProfile::publicContent() === 'generic' ? 'home_content_generic.php' : 'home_content.php';
        $build = require APP_ROOT . '/includes/' . $file;
        $c = $build([
            'brand'         => $brand,
            'loginMode'     => $loginMode,
            // What the site offers anyone, not whether this visitor is signed in.
            'signup'        => Student::signupOpen(),
            'guestVerify'   => Student::guestMustVerify(),
            'showResult'    => get_setting('show_result_to_student') === '1',
            'showSolutions' => get_setting('show_solutions_after') === '1',
            'ai'            => Ai::enabled(),
            'leaderboard'   => StudentStats::leaderboardOn(),
            'phone'         => $phone,
            'email'         => $email,
            'whatsapp'      => $whatsapp,
            'plans'         => (bool)$plans,
            'payOnline'     => $plans && Payments::ready(),
            // For the generic words: what this copy teaches, from the database.
            'subjects'      => self::subjectNames(),
            'courses'       => array_column(Course::all(true), 'short_name'),
            'about'         => SiteProfile::about(),
            'city'          => SiteProfile::city(),
        ]);

        $stats = self::stats();

        self::$ctx = [
            'brand'          => $brand,
            'loginMode'      => $loginMode,
            'accounts'       => $accounts,
            'c'              => $c,
            'chapterRows'    => $chapterRows,
            'byCategory'     => $byCategory,
            'questionCount'  => $questionCount,
            'chapterCount'   => count($chapterRows),
            'mockCount'      => $mockCount,
            'people'         => $stats['people'],
            'papers'         => $stats['papers'],
            'phone'          => $phone,
            'email'          => $email,
            'whatsapp'       => $whatsapp,
            'telHref'        => $phone !== '' ? 'tel:' . preg_replace('/[^0-9+]/', '', $phone) : null,
            'waHref'         => $whatsapp !== ''
                ? 'https://wa.me/' . $whatsapp . '?text=' . rawurlencode('Hello, I have a question about the ' . $brand . ' test portal.')
                : null,
            'mailHref'       => $email !== '' ? 'mailto:' . $email : null,
            'studentSignedIn' => $studentSignedIn,
            'studentKnown'   => $studentKnown,
            'signupOpen'     => $signupOpen,
            'selfAccounts'   => $selfAccounts,
            // One "Sign in" for students, parents and teachers (signin.php); shown while any tab is open.
            'showSignIn'     => !$studentSignedIn && self::waysIn('signin') !== [],
            'showSignUp'     => !$studentSignedIn && self::waysIn('signup') !== [],
            'plans'          => $plans,
            'practiceUrl'    => url('student/select.php?mode=practice'),
            'mockUrl'        => url('student/select.php?mode=mock'),
            'staffHome'      => Auth::check() ? url(Auth::homeFor(Auth::role())) : null,
            // Parents sign in apart (parent/, an email code); shown while the Control Panel has parents on.
            'parentSignIn'   => Guardian::on(),
            'coursePages'    => CoursePage::published(),
        ];
        return self::$ctx;
    }

    /** Fill {brand}, {questions} and the other live values into content text. */
    public static function fill(string $s): string
    {
        $x = self::ctx();
        return strtr($s, [
            '{brand}'       => $x['brand'],
            '{questions}'   => self::indian($x['questionCount']),
            '{questions+}'  => self::approx($x['questionCount']),
            '{chapters}'    => (string)$x['chapterCount'],
            '{mocks}'       => (string)$x['mockCount'],
            '{people+}'     => self::approx($x['people']),
            '{papers+}'     => self::approx($x['papers']),
            '{gmax}'        => (string)GroupTest::MAX_MEMBERS,
            '{glead}'       => (string)GroupTest::MIN_LEAD_MIN,
        ]);
    }

    /**
     * The ways in, for the one sign-in page and the one sign-up page (owner's
     * request, 1.63.0): each is a tab, and each tab is its own page as before.
     * A tab is offered only while its way in is open. This is the one list:
     * the tab bar (includes/entry_shell.php), signin.php, signup.php and the
     * homepage all read it.
     *
     * @param string $kind 'signin' or 'signup'
     * @return array<string, array{0:string,1:string}> key => [label, path]
     */
    public static function waysIn(string $kind): array
    {
        $tabs = [];
        if ($kind === 'signup') {
            if (Student::signupOpen()) {
                $tabs['student'] = ['Student account', 'student/signup.php'];
            }
            if (Tutor::on()) {
                $tabs['teacher'] = ['Teacher account', 'tutor/login.php?new=1'];
            }
            return $tabs;
        }
        if (Student::loginMode() !== Student::LOGIN_OFF) {
            $tabs['student'] = ['Student', 'student/login.php'];
        }
        if (Guardian::on()) {
            $tabs['parent'] = ['Parent', 'parent/login.php'];
        }
        if (Tutor::on()) {
            $tabs['teacher'] = ['Teacher', 'tutor/login.php'];
        }
        return $tabs;
    }

    /**
     * Where "Start a test" goes, and what it says. On the homepage the
     * choice is in the hero itself, so the button scrolls to it.
     *
     * @return array{0:string,1:string} href, label
     */
    public static function start(bool $onHome): array
    {
        $x = self::ctx();
        if ($x['studentSignedIn']) {
            return [url('student/home.php'), 'My dashboard'];
        }
        if ($x['studentKnown']) {
            return [url('student/select.php'), 'Choose a test'];
        }
        if ($onHome) {
            return ['#start', $x['loginMode'] === Student::LOGIN_REQUIRED ? 'Sign in to start' : 'Start a test'];
        }
        return [url('') . '#start', $x['loginMode'] === Student::LOGIN_REQUIRED ? 'Sign in to start' : 'Start free'];
    }

    // ---- numbers ---------------------------------------------------------------------------

    /**
     * People who have used the site (accounts, and guests who finished a
     * paper, each counted once) and papers handed in. Counted at most
     * every half hour; the figure on the page is rounded down anyway.
     *
     * @return array{people:int, papers:int}
     */
    public static function stats(): array
    {
        $cached = json_decode((string)get_setting('public_stats'), true);
        if (is_array($cached) && ($cached['at'] ?? 0) > time() - self::STATS_TTL) {
            return ['people' => (int)$cached['people'], 'papers' => (int)$cached['papers']];
        }
        $people = 0;
        $papers = 0;
        try {
            $people = (int)Db::value('SELECT COUNT(*) FROM students') + Guest::countPeople();
            $papers = (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE status IN ('submitted', 'expired')");
            set_setting('public_stats', json_encode(['at' => time(), 'people' => $people, 'papers' => $papers]));
        } catch (Throwable $e) {
            error_log('public stats: ' . $e->getMessage());
        }
        return ['people' => $people, 'papers' => $papers];
    }

    /** 1234567 => "12,34,567", the way numbers are read in India. */
    public static function indian(int $n): string
    {
        $s = (string)abs($n);
        if (strlen($s) > 3) {
            $head = substr($s, 0, -3);
            $head = (string)preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $head);
            $s = $head . ',' . substr($s, -3);
        }
        return ($n < 0 ? '-' : '') . $s;
    }

    /**
     * Rounded down, with a plus: 24,070 => "24,000+". Never rounds up, so
     * the figure is always true. Below a hundred the exact number.
     */
    public static function approx(int $n): string
    {
        if ($n < 100) {
            return (string)max(0, $n);
        }
        $step = $n >= 100000 ? 10000 : ($n >= 10000 ? 1000 : ($n >= 1000 ? 100 : 10));
        return self::indian(intdiv($n, $step) * $step) . '+';
    }

    /**
     * The figures for the numbers band, largest claim first. A count too
     * small to be worth showing is left out rather than shown small.
     *
     * @return array<int, array{0:int,1:string,2:string}> value, shown, label
     */
    public static function figures(): array
    {
        $x = self::ctx();
        $out = [];
        if ($x['questionCount'] > 0) {
            $out[] = [$x['questionCount'], self::approx($x['questionCount']), self::word('questions')];
        }
        if ($x['chapterCount'] > 0) {
            $out[] = [$x['chapterCount'], (string)$x['chapterCount'], 'chapters to practise'];
        }
        $courses = count(Course::all(true));
        if ($courses > 0) {
            $out[] = [$courses, (string)$courses, self::word('patterns')];
        }
        if ($x['people'] >= 50) {
            $out[] = [$x['people'], self::approx($x['people']), 'students have practised'];
        }
        if ($x['papers'] >= 100) {
            $out[] = [$x['papers'], self::approx($x['papers']), 'papers handed in'];
        } elseif ($x['mockCount'] > 0) {
            $out[] = [$x['mockCount'], (string)$x['mockCount'], 'mock papers'];
        }
        return $out;
    }

    // ---- structured data -----------------------------------------------------------------

    /** The institute, as every page's structured data names it. */
    public static function organization(): array
    {
        $x = self::ctx();
        $home = public_url('');
        $about = $x['c']['about'];
        $addr = array_filter($about['address'] ?? []);
        $org = [
            '@type'       => 'EducationalOrganization',
            '@id'         => $home . '#organization',
            'name'        => $x['brand'],
            'url'         => $home,
            'description' => self::fill($about['text']),
        ];
        $logo = self::logoAbs();
        if ($logo) {
            $org['logo'] = $logo;
        }
        if ($x['phone'] !== '') {
            $org['telephone'] = $x['phone'];
        }
        if ($x['email'] !== '') {
            $org['email'] = $x['email'];
        }
        if ($x['phone'] !== '' || $x['email'] !== '') {
            $org['contactPoint'] = array_filter([
                '@type'             => 'ContactPoint',
                'contactType'       => 'admissions',
                'telephone'         => $x['phone'] !== '' ? $x['phone'] : null,
                'email'             => $x['email'] !== '' ? $x['email'] : null,
                'areaServed'        => 'IN',
                'availableLanguage' => ['English', 'Hindi'],
            ]);
        }
        if ($about['founded'] !== '') {
            $org['foundingDate'] = $about['founded'];
        }
        if ($addr) {
            $org['address'] = array_filter([
                '@type'           => 'PostalAddress',
                'streetAddress'   => $addr['street'] ?? null,
                'addressLocality' => $addr['locality'] ?? null,
                'addressRegion'   => $addr['region'] ?? null,
                'postalCode'      => $addr['postcode'] ?? null,
                'addressCountry'  => $addr['country'] ?? null,
            ]);
        }
        if ($about['map_url'] !== '') {
            $org['hasMap'] = $about['map_url'];
        }
        if ($about['social']) {
            $org['sameAs'] = array_values($about['social']);
        }
        return $org;
    }

    public static function logoAbs(): ?string
    {
        $stored = trim((string)get_setting('brand_logo'));
        return $stored !== '' ? public_url(ltrim((string)preg_replace('#^(\.\./)+#', '', $stored), '/')) : null;
    }

    /** The picture a shared link shows: the logo's big brother, made once. */
    public static function shareImage(): string
    {
        // The picture that ships names the original institute and its exams.
        if (SiteProfile::publicContent() === 'original') {
            return public_url('assets/img/og-default.png');
        }
        return self::logoAbs() ?? '';
    }

    /**
     * A word the page code needs that differs between the original and
     * the generic words ('words' in the content file), such as what the
     * questions are called in the numbers band.
     */
    public static function word(string $key): string
    {
        return (string)(self::ctx()['c']['words'][$key] ?? '');
    }

    /** The sample question or the marks calculator, when the words have them. */
    public static function hasPlay(): bool
    {
        $c = self::ctx()['c'];
        return !empty($c['try']) || !empty($c['calc']);
    }

    /** @return list<string> active subjects that hold visible chapters, else every active subject */
    private static function subjectNames(): array
    {
        try {
            $names = array_column(Db::all(
                'SELECT DISTINCT s.name, s.sort_order FROM subjects s JOIN chapters c ON c.subject_id = s.id
                  WHERE s.is_active = 1 AND c.is_visible = 1 ORDER BY s.sort_order, s.name'
            ), 'name');
            return $names ?: array_values(Subject::options());
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * The whole graph for one page: the institute, the site, this page,
     * its breadcrumb, and whatever the page adds (FAQ, article, offers).
     *
     * @param array $page  url (absolute), title, description, crumbs [[label, abs url]], updated
     * @param array $extra more schema.org nodes
     */
    public static function graph(array $page, array $extra = []): array
    {
        $home = public_url('');
        $nodes = [
            self::organization(),
            ['@type' => 'WebSite', '@id' => $home . '#website', 'url' => $home, 'name' => self::ctx()['brand'],
             'publisher' => ['@id' => $home . '#organization'], 'inLanguage' => 'en-IN'],
        ];
        $webPage = [
            '@type' => $page['type'] ?? 'WebPage', '@id' => $page['url'] . '#webpage', 'url' => $page['url'],
            'name' => $page['title'], 'description' => $page['description'],
            'isPartOf' => ['@id' => $home . '#website'], 'about' => ['@id' => $home . '#organization'],
            'inLanguage' => 'en-IN',
        ];
        if (self::shareImage() !== '') {
            $webPage['primaryImageOfPage'] = self::shareImage();
        }
        if (!empty($page['updated'])) {
            $webPage['dateModified'] = $page['updated'];
        }
        if (!empty($page['crumbs'])) {
            $items = [];
            foreach ($page['crumbs'] as $i => [$label, $abs]) {
                $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $label, 'item' => $abs];
            }
            $webPage['breadcrumb'] = ['@id' => $page['url'] . '#breadcrumb'];
            $nodes[] = ['@type' => 'BreadcrumbList', '@id' => $page['url'] . '#breadcrumb', 'itemListElement' => $items];
        }
        $nodes[] = $webPage;
        return ['@context' => 'https://schema.org', '@graph' => array_merge($nodes, $extra)];
    }

    /** FAQPage node from [question, answer] pairs. */
    public static function faqNode(string $id, array $pairs): array
    {
        $q = [];
        foreach ($pairs as [$question, $answer]) {
            $q[] = ['@type' => 'Question', 'name' => self::fill($question),
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => self::fill($answer)]];
        }
        return ['@type' => 'FAQPage', '@id' => $id, 'mainEntity' => $q];
    }

    /** For tests: forget what this request has worked out. */
    public static function forget(): void
    {
        self::$ctx = null;
    }
}
