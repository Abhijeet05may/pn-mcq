<?php

/**
 * Course pages: one public page per course, at courses/<slug>, written by
 * an admin or the super admin (admin/course_pages.php). The only reader
 * and writer of `course_pages` (migration 033).
 *
 * The body is the blog's own Markdown, printed only through
 * Blog::render(). Facts and FAQ are plain text pairs, escaped on output.
 * A page is published only with the date its exam facts were checked,
 * which it prints: the public site claims nothing nobody has checked.
 *
 * A page is shown only while its course is active; a course switched off
 * takes its page off the site with it.
 */

declare(strict_types=1);

final class CoursePage
{
    public const HEADLINE_MAX = 160;
    public const SUMMARY_MAX = 300;
    public const FACTS_MAX = 8;
    public const FAQ_MAX = 10;
    private const RESERVED = ['index', 'page'];
    /** The starter's instruction to the writer, which must never reach the site. */
    private const STARTER_HINT = 'Write here what the exam is';

    /** The page of a course, facts and FAQ decoded; null when it has none. */
    public static function find(int $courseId): ?array
    {
        $row = Db::one('SELECT * FROM course_pages WHERE course_id = ?', [$courseId]);
        return $row ? self::decode($row) : null;
    }

    /**
     * A page by its address, with its course. Drafts only for staff
     * previewing; a switched-off course never.
     */
    public static function bySlug(string $slug, bool $withDrafts = false): ?array
    {
        $row = Db::one(
            "SELECT p.*, c.name AS course_name, c.short_name, c.badge, c.colour, c.group_label, c.sort_order AS course_order
               FROM course_pages p JOIN courses c ON c.id = p.course_id
              WHERE p.slug = ? AND c.is_active = 1" . ($withDrafts ? '' : " AND p.status = 'published'"),
            [$slug]
        );
        return $row ? self::decode($row) : null;
    }

    /** @return list<array> published pages of active courses, in course order */
    public static function published(): array
    {
        try {
            $rows = Db::all(
                "SELECT p.*, c.name AS course_name, c.short_name, c.badge, c.colour, c.group_label, c.sort_order AS course_order
                   FROM course_pages p JOIN courses c ON c.id = p.course_id
                  WHERE p.status = 'published' AND c.is_active = 1
                  ORDER BY c.sort_order, c.name"
            );
        } catch (PDOException $e) {
            // Before migration 033: no pages yet, and the site carries on.
            return [];
        }
        return array_map([self::class, 'decode'], $rows);
    }

    /** @return list<array> every course with its page's state, for staff */
    public static function forStaff(): array
    {
        return Db::all(
            'SELECT c.id AS course_id, c.name, c.short_name, c.badge, c.colour, c.is_active,
                    p.slug, p.headline, p.status, p.checked_on, p.updated_at, p.updated_by
               FROM courses c LEFT JOIN course_pages p ON p.course_id = c.id
              ORDER BY c.sort_order, c.name'
        );
    }

    public static function path(array $page): string
    {
        return 'courses/' . $page['slug'];
    }

    public static function href(array $page): string
    {
        return url(self::path($page));
    }

    /**
     * Saves a course's page from the editor.
     *
     * @param array $in headline, slug, summary, body, facts_label[], facts_value[],
     *                  faq_q[], faq_a[], official_url, checked_on, status
     * @throws RuntimeException with every problem, one per line
     */
    public static function save(int $courseId, array $in, string $by): void
    {
        $course = Course::byId($courseId);
        if (!$course || $courseId <= 0) {
            throw new RuntimeException('That course is no longer here.');
        }
        $errors = [];
        $squash = static fn($s): string => trim((string)preg_replace('/\s+/u', ' ', (string)$s));

        $headline = $squash($in['headline'] ?? '');
        if (mb_strlen($headline) < 5 || mb_strlen($headline) > self::HEADLINE_MAX) {
            $errors[] = 'The heading should be between 5 and ' . self::HEADLINE_MAX . ' characters.';
        }
        $summary = $squash($in['summary'] ?? '');
        if (mb_strlen($summary) > self::SUMMARY_MAX) {
            $errors[] = 'Keep the summary under ' . self::SUMMARY_MAX . ' characters; it is what search results show.';
        }
        $body = trim(str_replace("\r\n", "\n", (string)($in['body'] ?? '')));
        if (mb_strlen($body) > 60000) {
            $errors[] = 'The page text is too long; keep it under 60,000 characters.';
        }
        $status = ($in['status'] ?? '') === 'published' ? 'published' : 'draft';

        $slug = Blog::slugify((string)(($in['slug'] ?? '') !== '' ? $in['slug'] : $course['short_name']));
        if ($slug === '' || in_array($slug, self::RESERVED, true)) {
            $errors[] = 'Choose a different web address for the page.';
        } elseif (Db::value('SELECT 1 FROM course_pages WHERE slug = ? AND course_id <> ?', [$slug, $courseId])) {
            $errors[] = 'Another course page already uses the address courses/' . $slug . '. Change the address.';
        }

        $facts = self::pairs((array)($in['facts_label'] ?? []), (array)($in['facts_value'] ?? []), 40, 80, true);
        if (count($facts) > self::FACTS_MAX) {
            $errors[] = 'Keep to ' . self::FACTS_MAX . ' facts; the rest belong in the page text.';
        }
        $faq = self::pairs((array)($in['faq_q'] ?? []), (array)($in['faq_a'] ?? []), 200, 1500, false);
        if (count($faq) > self::FAQ_MAX) {
            $errors[] = 'Keep to ' . self::FAQ_MAX . ' questions.';
        }
        foreach (array_merge($facts, $faq) as [$a, $b]) {
            if ($a === '' || $b === '') {
                $errors[] = 'Each fact needs a label and a value, and each question an answer: "' . mb_substr($a ?: $b, 0, 40) . '".';
                break;
            }
        }

        $url = trim((string)($in['official_url'] ?? ''));
        if ($url !== '' && (mb_strlen($url) > 255 || !preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false)) {
            $errors[] = 'The official website must be a full address starting with https://.';
        }

        $checked = trim((string)($in['checked_on'] ?? ''));
        $checkedOn = null;
        if ($checked !== '') {
            $d = DateTime::createFromFormat('!Y-m-d', $checked);
            if (!$d || $d->format('Y-m-d') !== $checked) {
                $errors[] = 'The date the facts were checked is not a date.';
            } elseif ($checked > date('Y-m-d')) {
                $errors[] = 'The facts cannot have been checked on a day still to come.';
            } else {
                $checkedOn = $checked;
            }
        }

        if ($status === 'published') {
            if ($summary === '') {
                $errors[] = 'A published page needs a summary: one or two sentences for search results.';
            }
            if (mb_strlen($body) < 50) {
                $errors[] = 'Write the page text before publishing (at least a few sentences).';
            }
            if (str_contains($body, self::STARTER_HINT)) {
                $errors[] = 'Replace the starting draft\'s "Write here what the exam is…" paragraph with the exam\'s own facts before publishing.';
            }
            if ($checkedOn === null) {
                $errors[] = 'Give the date you checked the exam facts on this page. It is printed on the page, and a page is not published without it.';
            }
        }
        if ($errors) {
            throw new RuntimeException(implode("\n", array_unique($errors)));
        }

        $row = [
            'slug' => $slug, 'headline' => $headline, 'summary' => $summary, 'body' => $body,
            'facts' => $facts ? json_encode($facts, JSON_UNESCAPED_UNICODE) : null,
            'faq' => $faq ? json_encode($faq, JSON_UNESCAPED_UNICODE) : null,
            'official_url' => $url !== '' ? $url : null, 'checked_on' => $checkedOn,
            'status' => $status, 'updated_by' => mb_substr($by, 0, 120),
        ];
        if (Db::value('SELECT 1 FROM course_pages WHERE course_id = ?', [$courseId])) {
            Db::update('course_pages', $row, 'course_id = ?', [$courseId]);
        } else {
            Db::insert('course_pages', $row + ['course_id' => $courseId]);
        }
    }

    public static function delete(int $courseId): void
    {
        Db::run('DELETE FROM course_pages WHERE course_id = ?', [$courseId]);
    }

    /**
     * A first draft for a course with no page, from what the site knows
     * of it: its names, subjects and its practice pattern's marking. Every
     * line is true of this site; exam facts are left for a person to add.
     */
    public static function starter(int $courseId): array
    {
        $c = Course::byId($courseId);
        if (!$c) {
            return [];
        }
        $name = (string)$c['name'];
        $short = (string)$c['short_name'];
        $subjects = array_column(Course::subjects($courseId), 'name');
        $facts = [];
        if ($subjects) {
            $facts[] = ['Subjects', SiteProfile::listWords($subjects)];
        }
        $p = Pattern::resolvePracticePattern($name);
        $s = $p ? (Pattern::sections((int)$p['id'])[0] ?? null) : null;
        if ($s) {
            $num = static fn($n): string => rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
            $facts[] = ['Practice marking here', '+' . $num($s['marks_correct']) . ' / ' . str_replace('-', '−', $num($s['marks_wrong']))];
        }
        $stats = self::stats($name);
        if ($stats['chapters'] > 0) {
            $facts[] = ['Chapters to practise', (string)$stats['chapters']];
        }
        return [
            'headline' => $short . ' online tests: chapter practice and mock papers',
            'slug' => Blog::slugify($short),
            'summary' => 'Practise ' . $name . ' chapter by chapter and sit full mock papers on an exam-style screen, timed and marked by the server.',
            'body' => "Practise " . $name . " one chapter at a time, then sit full mock papers on a timer.\n\n"
                . "## What the exam asks\n\nWrite here what the exam is, who sits it, how many questions it has, the time and the marking. Check each number against the official notice.\n\n"
                . "## How to prepare with tests here\n\n- Practise each chapter soon after it is taught.\n- Sit a full mock paper regularly once the syllabus is covered.\n- Go through every wrong answer after each paper.",
            'facts' => $facts,
            'faq' => [],
            'official_url' => '',
            'checked_on' => '',
            'status' => 'draft',
        ];
    }

    /**
     * What a course offers here, counted live: chapters and questions a
     * student of the course can practise (its own and any bank it offers),
     * and its mock papers.
     *
     * @return array{chapters:int,questions:int,mocks:int}
     */
    public static function stats(string $course): array
    {
        $params = [];
        $in = ExamBank::sqlIn($course, 'c.category', $params);
        $row = Db::one(
            "SELECT COUNT(DISTINCT c.id) AS chapters, COUNT(q.id) AS questions
               FROM chapters c JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1
              WHERE c.is_visible = 1 AND $in",
            $params
        );
        $mocks = (int)Db::value(
            "SELECT COUNT(*) FROM exam_patterns WHERE mode = 'mock' AND is_active = 1 AND (category = ? OR category IS NULL OR category = '')",
            [$course]
        );
        return ['chapters' => (int)($row['chapters'] ?? 0), 'questions' => (int)($row['questions'] ?? 0), 'mocks' => $mocks];
    }

    /** @return list<array{0:string,1:string}> pairs from two form lists, trimmed, empty rows dropped */
    private static function pairs(array $left, array $right, int $maxLeft, int $maxRight, bool $oneLine): array
    {
        $out = [];
        foreach (array_values($left) as $i => $l) {
            $a = mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)$l)), 0, $maxLeft);
            $raw = (string)(array_values($right)[$i] ?? '');
            $b = mb_substr(trim($oneLine ? (string)preg_replace('/\s+/u', ' ', $raw) : str_replace("\r\n", "\n", $raw)), 0, $maxRight);
            if ($a !== '' || $b !== '') {
                $out[] = [$a, $b];
            }
        }
        return $out;
    }

    private static function decode(array $row): array
    {
        foreach (['facts', 'faq'] as $k) {
            $v = json_decode((string)($row[$k] ?? ''), true);
            $row[$k] = is_array($v) ? array_values(array_filter($v, static fn($p) => is_array($p) && count($p) === 2)) : [];
        }
        return $row;
    }
}
