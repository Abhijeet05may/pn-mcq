<?php

/**
 * The paper builder (Phase 4, migration 059): papers to print, made from
 * the bank by editors and admins (a DPP, a practice paper) and by teachers
 * from the bank and their own question pool. The only reader and writer of
 * print_papers and print_paper_items.
 *
 * Who may do what is decided here and nowhere else:
 * - a paper is its maker's: only they change it;
 * - an admin (and the super admin) may open and print anyone's;
 * - a teacher takes bank questions only from chapters of the subjects they
 *   teach, and pool questions only from their own pool;
 * - a bank question fixed in a group test that has not ended yet is never
 *   offered, so a printed paper cannot give away a coming test; nor is a
 *   passage's question, a teacher's test copy or a hidden question.
 *
 * Printing is the browser's (Save as PDF): Hostinger runs no PDF library.
 * Set B shuffles the questions within each section and the options of
 * single and multiple questions (never options drawn inside a figure), the
 * same way every time, and its answer key follows.
 */

declare(strict_types=1);

final class PrintPaper
{
    public const KINDS = ['dpp' => 'DPP', 'practice' => 'Practice paper', 'test' => 'Test paper'];
    public const TYPES = ['single' => 'Single correct', 'multiple' => 'One or more correct', 'numerical' => 'Numerical', 'subjective' => 'Written answer', 'passage' => 'Passage question'];
    public const LEVELS = ['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'];
    /** Questions one paper may hold. */
    public const MAX_ITEMS = 200;
    /** Questions added at random at a time. */
    public const MAX_PICK = 50;
    /** Bank questions shown per page when choosing by hand. */
    public const PAGE = 25;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'print_paper_items'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ---- who may -------------------------------------------------------------------------

    private static function isTeacher(array $staff): bool
    {
        return (string)($staff['role'] ?? '') === ROLE_TEACHER;
    }

    /** A teacher user (migration 064) rather than a staff member: $who['role'] is 'tutor'. */
    private static function isTutor(array $who): bool
    {
        return (string)($who['role'] ?? '') === 'tutor';
    }

    /** Whose papers: 'staff' or 'tutor' (owner_id points at admin_users or tutors). */
    private static function kindOf(array $who): string
    {
        return self::isTutor($who) ? 'tutor' : 'staff';
    }

    private static ?bool $kindReady = null;

    private static function kindReady(): bool
    {
        if (self::$kindReady === null) {
            try {
                self::$kindReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'print_papers' AND COLUMN_NAME = 'owner_kind'");
            } catch (PDOException $e) {
                self::$kindReady = false;
            }
        }
        return self::$kindReady;
    }

    private static function sameKind(array $who, array $p): bool
    {
        return (string)($p['owner_kind'] ?? 'staff') === self::kindOf($who);
    }

    public static function mayOpen(array $staff, array $p): bool
    {
        if (!self::sameKind($staff, $p)) {
            return false;
        }
        return (int)$p['owner_id'] === (int)$staff['id'] || in_array((string)($staff['role'] ?? ''), [ROLE_ADMIN, ROLE_SUPER], true);
    }

    public static function mayChange(array $staff, array $p): bool
    {
        return self::sameKind($staff, $p) && (int)$p['owner_id'] === (int)$staff['id'];
    }

    /** The chapters this person may take bank questions from. */
    public static function chapters(array $staff): array
    {
        if (self::isTeacher($staff)) {
            return TeacherTest::chapters((int)$staff['id']);
        }
        // A teacher user: only the chapters the institute opened to teachers (decision F4).
        // Of those, a product bought may name only some (TutorShop::chapterIds()).
        if (self::isTutor($staff)) {
            $t = Tutor::find((int)$staff['id']);
            $only = $t ? TutorShop::chapterIds($t) : [];
            if ($only === []) {
                return [];
            }
            return Db::all('SELECT c.id, c.name, c.category, c.subject_id, s.name AS subject_name
                              FROM chapters c LEFT JOIN subjects s ON s.id = c.subject_id WHERE c.tutor_open = 1 AND c.is_visible = 1'
                . ($only !== null ? ' AND c.id IN (' . implode(',', array_map('intval', $only)) . ')' : '') . ' ORDER BY ' . Tutor::CHAPTER_ORDER);
        }
        return Db::all('SELECT id, name, category, subject_id FROM chapters ORDER BY category, sort_order, name');
    }

    private static function chapterAllowed(array $staff, int $chapterId): bool
    {
        foreach (self::chapters($staff) as $c) {
            if ((int)$c['id'] === $chapterId) {
                return true;
            }
        }
        return false;
    }

    /**
     * SQL true for a bank question (alias q) that may go on a paper: live, not
     * a passage's, not a class test's copy, and not fixed in a group test
     * that has not ended.
     */
    public static function bankSql(string $q = 'q'): string
    {
        $q = preg_replace('/[^a-z0-9_]/i', '', $q);
        return "$q.passage_id IS NULL AND $q.question_type IN ('single','multiple','numerical') AND " . self::usableSql($q);
    }

    /**
     * SQL true for a passage's question that may go on a paper (1.55.0): the
     * same rules, and it goes on only with the rest of its passage
     * (addPassage()).
     */
    public static function passageSql(string $q = 'q'): string
    {
        $q = preg_replace('/[^a-z0-9_]/i', '', $q);
        return "$q.passage_id IS NOT NULL AND $q.question_type IN ('passage','single','multiple','numerical') AND " . self::usableSql($q);
    }

    private static function usableSql(string $q): string
    {
        return "$q.is_active = 1" . Question::verifiedSql($q) . ' AND ' . Question::bankSql($q) . "
                AND NOT EXISTS (SELECT 1 FROM group_test_questions gq JOIN group_tests g ON g.id = gq.group_test_id
                                 WHERE gq.question_id = $q.id AND g.status <> 'cancelled' AND g.ends_at > NOW())";
    }

    /**
     * The passages of a chapter with questions that may go on a paper, and
     * how many each has.
     *
     * @return list<array{id:int,title:?string,content:string,n:int}>
     */
    public static function passages(array $staff, int $chapterId): array
    {
        if (!self::chapterAllowed($staff, $chapterId)) {
            return [];
        }
        return Db::all('SELECT p.id, p.title, p.content, COUNT(q.id) AS n FROM passages p JOIN questions q ON q.passage_id = p.id
                         WHERE q.chapter_id = ? AND ' . self::passageSql('q') . ' GROUP BY p.id, p.title, p.content ORDER BY p.id DESC LIMIT 100', [$chapterId]);
    }

    /**
     * Add a passage with all its questions, in their order, one after the
     * other, so it prints once above them. All of it fits, or none.
     */
    public static function addPassage(array $staff, int $id, int $passageId, string $section = '', string $marks = ''): int
    {
        self::own($staff, $id);
        $rows = Db::all('SELECT q.id, q.chapter_id FROM questions q WHERE q.passage_id = ? AND ' . self::passageSql('q')
            . ' AND q.id NOT IN (SELECT bank_question_id FROM print_paper_items WHERE paper_id = ? AND bank_question_id IS NOT NULL)
              ORDER BY q.passage_order, q.id', [$passageId, $id]);
        if (!$rows) {
            throw new InvalidArgumentException('That passage has no questions that may go on a paper, or they are on it already.');
        }
        foreach ($rows as $r) {
            if (!self::chapterAllowed($staff, (int)$r['chapter_id'])) {
                throw new InvalidArgumentException('A question is from a chapter you cannot use.');
            }
        }
        if (self::room($id, count($rows)) < count($rows)) {
            throw new InvalidArgumentException('The passage has ' . count($rows) . ' questions; the paper has room for fewer.');
        }
        return self::insert($id, array_map('intval', array_column($rows, 'id')), 'bank_question_id', $section, $marks);
    }

    // ---- the paper ------------------------------------------------------------------------

    public static function blank(): array
    {
        return ['kind' => 'dpp', 'title' => '', 'header_name' => brand_name(), 'duration_min' => '', 'instructions' => '', 'show_marks' => 1];
    }

    public static function create(array $staff, array $in): int
    {
        $row = self::fields($in) + ['owner_id' => (int)$staff['id']];
        if (self::kindReady()) {
            $row['owner_kind'] = self::kindOf($staff);
        }
        if (self::isTutor($staff)) {
            // Within their access and this month's papers, counted when made (lib/Tutor.php).
            return Tutor::makePaper((int)$staff['id'], static fn(): int => Db::insert('print_papers', $row));
        }
        return Db::insert('print_papers', $row);
    }

    public static function update(array $staff, int $id, array $in): void
    {
        self::own($staff, $id);
        Db::update('print_papers', self::fields($in), 'id = ?', [$id]);
    }

    public static function delete(array $staff, int $id): void
    {
        self::own($staff, $id);
        Db::run('DELETE FROM print_papers WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed> */
    private static function fields(array $in): array
    {
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 160) {
            throw new InvalidArgumentException('Give the paper a title of up to 160 characters.');
        }
        $kind = (string)($in['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Choose what kind of paper it is.');
        }
        $min = trim((string)($in['duration_min'] ?? ''));
        if ($min !== '' && (!ctype_digit($min) || (int)$min < 1 || (int)$min > 600)) {
            throw new InvalidArgumentException('Time: minutes from 1 to 600, or leave it empty.');
        }
        $head = trim((string)preg_replace('/\s+/u', ' ', (string)($in['header_name'] ?? '')));
        return [
            'kind' => $kind,
            'title' => $title,
            'header_name' => mb_substr($head, 0, 160) ?: null,
            'duration_min' => $min === '' ? null : (int)$min,
            'instructions' => mb_substr(trim((string)($in['instructions'] ?? '')), 0, 4000) ?: null,
            'show_marks' => empty($in['show_marks']) ? 0 : 1,
        ];
    }

    private static function own(array $staff, int $id): array
    {
        $p = self::find($id);
        if (!$p || !self::mayChange($staff, $p)) {
            throw new InvalidArgumentException('That paper is not yours to change.');
        }
        return $p;
    }

    public static function find(int $id): ?array
    {
        if (!self::kindReady()) {
            return Db::one('SELECT p.*, au.display_name AS owner_name, au.role AS owner_role
                              FROM print_papers p LEFT JOIN admin_users au ON au.id = p.owner_id WHERE p.id = ?', [$id]) ?: null;
        }
        return Db::one("SELECT p.*, COALESCE(au.display_name, tu.name) AS owner_name, COALESCE(au.role, 'tutor') AS owner_role,
                               tu.email AS owner_email, tu.institute_name AS owner_institute, tu.logo_path AS owner_logo"
                               // A teacher user's paper design (migration 093), read by the print page.
                               . (Tutor::designReady() ? ', tu.paper_design AS owner_design' : '') . "
                          FROM print_papers p
                          LEFT JOIN admin_users au ON au.id = p.owner_id AND p.owner_kind = 'staff'
                          LEFT JOIN tutors tu ON tu.id = p.owner_id AND p.owner_kind = 'tutor'
                         WHERE p.id = ?", [$id]) ?: null;
    }

    /** A paper this person may open, else null. */
    public static function forStaff(array $staff, int $id): ?array
    {
        $p = self::find($id);
        return $p && self::mayOpen($staff, $p) ? $p : null;
    }

    /** Their own papers, newest first; an admin sees everyone's. */
    public static function listFor(array $staff, int $limit = 200): array
    {
        $all = in_array((string)($staff['role'] ?? ''), [ROLE_ADMIN, ROLE_SUPER], true);
        // Staff and teacher users never see each other's papers (migration 064).
        $kind = self::kindReady() ? " AND p.owner_kind = '" . self::kindOf($staff) . "'" : '';
        return Db::all('SELECT p.*, au.display_name AS owner_name,
                               (SELECT COUNT(*) FROM print_paper_items i WHERE i.paper_id = p.id) AS items
                          FROM print_papers p LEFT JOIN admin_users au ON au.id = p.owner_id'
            . ' WHERE 1=1' . $kind . ($all ? '' : ' AND p.owner_id = ' . (int)$staff['id']) . '
                         ORDER BY (p.owner_id = ' . (int)$staff['id'] . ') DESC, p.updated_at DESC LIMIT ' . max(1, $limit));
    }

    // ---- its questions ----------------------------------------------------------------------

    private static function room(int $paperId, int $want): int
    {
        $have = (int)Db::value('SELECT COUNT(*) FROM print_paper_items WHERE paper_id = ?', [$paperId]);
        $max = self::MAX_ITEMS;
        // A teacher user's paper holds what their access allows (lib/Tutor.php).
        $p = self::kindReady() ? Db::one('SELECT owner_kind, owner_id FROM print_papers WHERE id = ?', [$paperId]) : null;
        if ($p && $p['owner_kind'] === 'tutor') {
            $max = min($max, Tutor::limits((int)$p['owner_id'])['questions']);
        }
        if ($have >= $max) {
            throw new InvalidArgumentException('A paper holds at most ' . $max . ' questions.');
        }
        return min($want, $max - $have);
    }

    private static function nextPos(int $paperId): int
    {
        return (int)Db::value('SELECT COALESCE(MAX(pos), 0) + 1 FROM print_paper_items WHERE paper_id = ?', [$paperId]);
    }

    private static function cleanSection(string $s): string
    {
        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $s)), 0, 80);
    }

    private static function cleanMarks(string $m): ?float
    {
        $m = trim(str_replace(',', '.', $m));
        if ($m === '') {
            return null;
        }
        if (!is_numeric($m) || (float)$m < 0 || (float)$m > 1000) {
            throw new InvalidArgumentException('Marks: a number from 0 to 1000, or leave it empty.');
        }
        return round((float)$m, 2);
    }

    /** Add chosen bank questions. Returns how many were added. */
    public static function addBank(array $staff, int $id, array $questionIds, string $section = '', string $marks = ''): int
    {
        self::own($staff, $id);
        $ids = array_values(array_unique(array_filter(array_map('intval', $questionIds))));
        if (!$ids) {
            throw new InvalidArgumentException('Tick the questions to add.');
        }
        $rows = Db::all('SELECT q.id, q.chapter_id FROM questions q WHERE q.id IN (' . implode(',', $ids) . ') AND ' . self::bankSql('q')
            . ' AND q.id NOT IN (SELECT bank_question_id FROM print_paper_items WHERE paper_id = ? AND bank_question_id IS NOT NULL)', [$id]);
        foreach ($rows as $r) {
            if (!self::chapterAllowed($staff, (int)$r['chapter_id'])) {
                throw new InvalidArgumentException('A question is from a chapter you cannot use.');
            }
        }
        return self::insert($id, array_map('intval', array_column($rows, 'id')), 'bank_question_id', $section, $marks);
    }

    /** Add questions at random from one chapter. Returns how many were added. */
    public static function addRandom(array $staff, int $id, int $chapterId, string $type, string $level, int $count, string $section = '', string $marks = ''): int
    {
        self::own($staff, $id);
        if (!self::chapterAllowed($staff, $chapterId)) {
            throw new InvalidArgumentException('Choose a chapter you may use.');
        }
        if ($count < 1 || $count > self::MAX_PICK) {
            throw new InvalidArgumentException('Add 1 to ' . self::MAX_PICK . ' questions at a time.');
        }
        $sql = 'SELECT q.id FROM questions q WHERE q.chapter_id = ? AND ' . self::bankSql('q')
            . ' AND q.id NOT IN (SELECT bank_question_id FROM print_paper_items WHERE paper_id = ? AND bank_question_id IS NOT NULL)';
        $args = [$chapterId, $id];
        if (in_array($type, ['single', 'multiple', 'numerical'], true)) {
            $sql .= ' AND q.question_type = ?';
            $args[] = $type;
        }
        if (isset(self::LEVELS[$level])) {
            $sql .= ' AND q.difficulty = ?';
            $args[] = $level;
        }
        $ids = array_map('intval', array_column(Db::all($sql . ' ORDER BY RAND() LIMIT ' . self::room($id, $count), $args), 'id'));
        return self::insert($id, $ids, 'bank_question_id', $section, $marks);
    }

    // ---- exam patterns as templates for teacher users (1.76.0) -------------------------------

    /** Section types a template fills: a passage or a written answer is never offered to teachers. */
    private const TEMPLATE_TYPES = ['single', 'multiple', 'numerical'];

    /**
     * Exam patterns a teacher user may start a paper from: active practice
     * and mock patterns with at least one section of a type above. The marks
     * and counts are the pattern's own, so they stay what the admin set.
     * Offered: those in the setting tutor_templates (a JSON list of ids),
     * every one while it was never saved. $all gives every eligible pattern
     * with 'offered', for the super admin's page.
     *
     * @return list<array{id:int,name:string,duration_min:?int,sections:list<array{name:string,type:string,count:int,marks:float}>,total:int,marks:float,skipped:int,offered:bool}>
     */
    public static function templates(bool $all = false): array
    {
        $chosen = get_setting('tutor_templates');
        $ids = $chosen === null || $chosen === '' ? null : array_map('intval', (array)json_decode($chosen, true));
        $patterns = Db::all("SELECT id, name, duration_min FROM exam_patterns WHERE is_active = 1 AND mode IN ('practice', 'mock') ORDER BY name");
        $out = [];
        foreach ($patterns as $p) {
            $sections = [];
            $skipped = 0;
            foreach (Db::all('SELECT x.name, x.question_type, x.question_count, x.marks_correct, x.subject_id, s.name AS subject_name
                                FROM exam_sections x LEFT JOIN subjects s ON s.id = x.subject_id
                               WHERE x.pattern_id = ? ORDER BY x.sort_order, x.section_no', [(int)$p['id']]) as $s) {
                if (!in_array($s['question_type'], self::TEMPLATE_TYPES, true) || (int)$s['question_count'] < 1) {
                    $skipped++;
                    continue;
                }
                // A section of one subject (NULL: any) takes only that subject's chapters.
                $sections[] = ['name' => (string)$s['name'], 'type' => (string)$s['question_type'], 'count' => (int)$s['question_count'], 'marks' => (float)$s['marks_correct'],
                               'subject_id' => $s['subject_id'] !== null ? (int)$s['subject_id'] : null, 'subject' => (string)($s['subject_name'] ?? '')];
            }
            if (!$sections) {
                continue;
            }
            $offered = $ids === null || in_array((int)$p['id'], $ids, true);
            if (!$all && !$offered) {
                continue;
            }
            $out[] = [
                'id' => (int)$p['id'], 'name' => (string)$p['name'], 'duration_min' => $p['duration_min'] !== null ? (int)$p['duration_min'] : null,
                'sections' => $sections, 'total' => array_sum(array_column($sections, 'count')),
                'marks' => array_sum(array_map(static fn($s) => $s['count'] * $s['marks'], $sections)), 'skipped' => $skipped, 'offered' => $offered,
            ];
        }
        return $out;
    }

    /** The super admin chooses the patterns offered to teachers. A staff log line. */
    public static function setTemplates(array $staff, array $patternIds): int
    {
        $eligible = array_column(self::templates(true), 'id');
        $ids = array_values(array_intersect($eligible, array_map('intval', $patternIds)));
        set_setting('tutor_templates', json_encode($ids));
        StaffAudit::log('tutor.templates', count($ids) . ' exam patterns offered to teachers', ['patterns' => $ids], $staff);
        return count($ids);
    }

    /**
     * A teacher user's paper made from an exam pattern: one section for each
     * of the pattern's fillable sections, with its name, kind of question,
     * count and marks, filled at random from the chapters chosen, taking
     * turns between them. Refused before anything is made when the pattern
     * is larger than their papers may be. A section short of questions is
     * filled as far as it goes and reported.
     *
     * @return array{id:int,added:int,short:list<array{name:string,got:int,want:int}>}
     */
    public static function fromTemplate(array $staff, int $patternId, array $chapterIds, string $title = ''): array
    {
        if (!self::isTutor($staff)) {
            throw new InvalidArgumentException('Patterns are for teacher accounts.');
        }
        $tpl = null;
        foreach (self::templates() as $t) {
            if ($t['id'] === $patternId) {
                $tpl = $t;
            }
        }
        if ($tpl === null) {
            throw new InvalidArgumentException('Choose one of the patterns offered.');
        }
        $subjectOf = [];
        foreach (self::chapters($staff) as $c) {
            $subjectOf[(int)$c['id']] = (int)($c['subject_id'] ?? 0);
        }
        $chosen = array_values(array_intersect(array_keys($subjectOf), array_map('intval', $chapterIds)));
        if (!$chosen) {
            throw new InvalidArgumentException('Tick at least one chapter you may use.');
        }
        $max = Tutor::limits((int)$staff['id'])['questions'];
        if ($tpl['total'] > $max) {
            throw new InvalidArgumentException('This pattern has ' . $tpl['total'] . ' questions; your papers take up to ' . $max . '.');
        }
        $t = Tutor::find((int)$staff['id']) ?? [];
        // New papers start with the instructions and marks setting of their Paper design (1.80.0).
        $design = Tutor::design($t['paper_design'] ?? null);
        $id = self::create($staff, [
            'kind' => 'test', 'title' => trim($title) !== '' ? $title : $tpl['name'],
            'header_name' => (string)(($t['institute_name'] ?? '') ?: ($t['name'] ?? '')),
            'duration_min' => $tpl['duration_min'] ? (string)$tpl['duration_min'] : '', 'instructions' => $design['instructions'], 'show_marks' => $design['show_marks'],
        ]);
        $added = 0;
        $short = [];
        foreach ($tpl['sections'] as $s) {
            // A Physics section is filled from the Physics chapters ticked, never another subject's.
            $from = $s['subject_id'] === null ? $chosen : array_values(array_filter($chosen, static fn($ch) => $subjectOf[$ch] === $s['subject_id']));
            if (!$from) {
                $short[] = ['name' => $s['name'], 'got' => 0, 'want' => $s['count'], 'subject' => $s['subject'] ?: 'its subject', 'no_chapter' => true];
                continue;
            }
            // Each chapter's questions of this kind in a random order, then one from each in turn.
            $lists = [];
            foreach ($from as $ch) {
                $lists[] = array_map('intval', array_column(Db::all(
                    'SELECT q.id FROM questions q WHERE q.chapter_id = ? AND q.question_type = ? AND ' . self::bankSql('q')
                    . ' AND q.id NOT IN (SELECT bank_question_id FROM print_paper_items WHERE paper_id = ? AND bank_question_id IS NOT NULL)
                       ORDER BY RAND() LIMIT ' . (int)$s['count'], [$ch, $s['type'], $id]), 'id'));
            }
            $pick = [];
            for ($round = 0; count($pick) < $s['count'] && $lists; $round++) {
                $any = false;
                foreach ($lists as $l) {
                    if (isset($l[$round]) && count($pick) < $s['count']) {
                        $pick[] = $l[$round];
                        $any = true;
                    }
                }
                if (!$any) {
                    break;
                }
            }
            $got = $pick ? self::insert($id, $pick, 'bank_question_id', $s['name'], self::num($s['marks'])) : 0;
            $added += $got;
            if ($got < $s['count']) {
                $short[] = ['name' => $s['name'], 'got' => $got, 'want' => $s['count']];
            }
        }
        return ['id' => $id, 'added' => $added, 'short' => $short];
    }

    // ---- a quick paper for teacher users (1.78.0) ---------------------------------------------

    /**
     * A whole paper from one form: a kind, chapters, how many questions and a
     * level ('' or 'mix': any). The questions are picked first, a share from
     * each chapter in turn, and the paper is made only when at least one was
     * found, so a search that finds nothing never uses up one of the month's
     * papers. Fewer found than asked: the paper has what there was.
     *
     * @return array{id:int, added:int, want:int}
     */
    public static function quick(array $staff, string $kind, array $chapterIds, int $count, string $level, string $title = ''): array
    {
        if (!self::isTutor($staff)) {
            throw new InvalidArgumentException('A quick paper is for teacher accounts.');
        }
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Choose DPP, practice paper or test paper.');
        }
        $names = [];
        foreach (self::chapters($staff) as $c) {
            $names[(int)$c['id']] = (string)$c['name'];
        }
        $chosen = array_values(array_intersect(array_keys($names), array_map('intval', $chapterIds)));
        if (!$chosen) {
            throw new InvalidArgumentException('Tick at least one chapter you may use.');
        }
        $max = min(self::MAX_ITEMS, Tutor::limits((int)$staff['id'])['questions']);
        if ($count < 1 || $count > $max) {
            throw new InvalidArgumentException('Ask for 1 to ' . $max . ' questions.');
        }
        $byLevel = isset(self::LEVELS[$level]);
        // Each chapter's questions in a random order, then one from each in turn.
        $lists = [];
        foreach ($chosen as $ch) {
            $lists[] = array_map('intval', array_column(Db::all(
                'SELECT q.id FROM questions q WHERE q.chapter_id = ? AND ' . self::bankSql('q') . ($byLevel ? ' AND q.difficulty = ?' : '')
                . ' ORDER BY RAND() LIMIT ' . $count, $byLevel ? [$ch, $level] : [$ch]), 'id'));
        }
        $pick = [];
        for ($round = 0; count($pick) < $count; $round++) {
            $any = false;
            foreach ($lists as $l) {
                if (isset($l[$round]) && count($pick) < $count) {
                    $pick[] = $l[$round];
                    $any = true;
                }
            }
            if (!$any) {
                break;
            }
        }
        if (!$pick) {
            throw new InvalidArgumentException($byLevel
                ? 'Those chapters have no ' . strtolower(self::LEVELS[$level]) . ' questions. Try Mix, or other chapters.'
                : 'Those chapters have no questions you can use yet. Try other chapters.');
        }
        if (trim($title) === '') {
            $title = self::KINDS[$kind] . ' · ' . $names[$chosen[0]] . (count($chosen) > 1 ? ' + ' . (count($chosen) - 1) . ' more' : '') . ' · ' . date('j M');
        }
        $t = Tutor::find((int)$staff['id']) ?? [];
        // New papers start with the instructions and marks setting of their Paper design (1.80.0).
        $design = Tutor::design($t['paper_design'] ?? null);
        $id = self::create($staff, [
            'kind' => $kind, 'title' => mb_substr($title, 0, 160),
            'header_name' => (string)(($t['institute_name'] ?? '') ?: ($t['name'] ?? '')),
            'duration_min' => '', 'instructions' => $design['instructions'], 'show_marks' => $design['show_marks'],
        ]);
        return ['id' => $id, 'added' => self::insert($id, $pick, 'bank_question_id', '', ''), 'want' => $count];
    }

    /** Add questions from the teacher's own pool. Returns how many were added. */
    public static function addPool(array $staff, int $id, array $poolIds, string $section = '', string $marks = ''): int
    {
        self::own($staff, $id);
        if (!self::isTeacher($staff)) {
            throw new InvalidArgumentException('Only a teacher has a question pool.');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $poolIds))));
        if (!$ids) {
            throw new InvalidArgumentException('Tick the questions to add.');
        }
        $owned = array_map('intval', array_column(Db::all('SELECT id FROM teacher_questions WHERE owner_id = ? AND id IN (' . implode(',', $ids) . ')', [(int)$staff['id']]), 'id'));
        if (count($owned) < count($ids)) {
            throw new InvalidArgumentException('A question is not in your pool.');
        }
        $there = array_map('intval', array_column(Db::all('SELECT pool_question_id FROM print_paper_items WHERE paper_id = ? AND pool_question_id IS NOT NULL', [$id]), 'pool_question_id'));
        return self::insert($id, array_values(array_diff($owned, $there)), 'pool_question_id', $section, $marks);
    }

    private static function insert(int $id, array $ids, string $col, string $section, string $marks): int
    {
        if (!$ids) {
            return 0;
        }
        $ids = array_slice($ids, 0, self::room($id, count($ids)));
        $sec = self::cleanSection($section);
        $m = self::cleanMarks($marks);
        $pos = self::nextPos($id);
        foreach ($ids as $qid) {
            Db::insert('print_paper_items', ['paper_id' => $id, 'pos' => $pos++, 'section' => $sec, 'marks' => $m, $col => $qid]);
        }
        Db::run('UPDATE print_papers SET updated_at = NOW() WHERE id = ?', [$id]);
        return count($ids);
    }

    public static function remove(array $staff, int $id, int $itemId): void
    {
        self::own($staff, $id);
        Db::run('DELETE FROM print_paper_items WHERE id = ? AND paper_id = ?', [$itemId, $id]);
    }

    /** Move one question up (-1) or down (+1). */
    public static function move(array $staff, int $id, int $itemId, int $dir): void
    {
        self::own($staff, $id);
        $order = array_map('intval', array_column(Db::all('SELECT id FROM print_paper_items WHERE paper_id = ? ORDER BY pos, id', [$id]), 'id'));
        $at = array_search($itemId, $order, true);
        $to = $at === false ? false : $at + ($dir < 0 ? -1 : 1);
        if ($at === false || $to < 0 || $to >= count($order)) {
            return;
        }
        [$order[$at], $order[$to]] = [$order[$to], $order[$at]];
        foreach ($order as $i => $item) {
            Db::run('UPDATE print_paper_items SET pos = ? WHERE id = ?', [$i + 1, $item]);
        }
    }

    /** Save every question's section heading and marks at once. $rows: item id => [section, marks]. */
    public static function saveItems(array $staff, int $id, array $rows): void
    {
        self::own($staff, $id);
        $clean = [];
        foreach ($rows as $itemId => $r) {
            $clean[(int)$itemId] = [self::cleanSection((string)($r['section'] ?? '')), self::cleanMarks((string)($r['marks'] ?? ''))];
        }
        foreach ($clean as $itemId => [$sec, $m]) {
            Db::run('UPDATE print_paper_items SET section = ?, marks = ? WHERE id = ? AND paper_id = ?', [$sec, $m, $itemId, $id]);
        }
    }

    /**
     * The questions in order, each with its question row (bank or pool,
     * named alike), or null when it no longer exists.
     */
    public static function items(array $p): array
    {
        $rows = Db::all('SELECT * FROM print_paper_items WHERE paper_id = ? ORDER BY pos, id', [(int)$p['id']]);
        $bank = array_filter(array_column($rows, 'bank_question_id'));
        $pool = array_filter(array_column($rows, 'pool_question_id'));
        $bq = $bank ? array_column(Db::all('SELECT q.*, c.name AS chapter_name FROM questions q LEFT JOIN chapters c ON c.id = q.chapter_id
                                             WHERE q.id IN (' . implode(',', array_map('intval', $bank)) . ')'), null, 'id') : [];
        $pq = $pool ? array_column(Db::all('SELECT q.*, c.name AS chapter_name FROM teacher_questions q LEFT JOIN chapters c ON c.id = q.chapter_id
                                             WHERE q.owner_id = ? AND q.id IN (' . implode(',', array_map('intval', $pool)) . ')', [(int)$p['owner_id']]), null, 'id') : [];
        $pids = array_filter(array_map(static fn($q) => (int)($q['passage_id'] ?? 0), $bq));
        $passages = $pids ? array_column(Db::all('SELECT id, content, image FROM passages WHERE id IN (' . implode(',', array_unique($pids)) . ')'), null, 'id') : [];
        foreach ($rows as &$r) {
            $r['from'] = $r['bank_question_id'] ? 'bank' : 'pool';
            $r['q'] = $r['bank_question_id'] ? ($bq[(int)$r['bank_question_id']] ?? null) : ($pq[(int)$r['pool_question_id']] ?? null);
            $r['passage'] = $r['q'] !== null && !empty($r['q']['passage_id']) ? ($passages[(int)$r['q']['passage_id']] ?? null) : null;
            if ($r['q'] !== null && $r['from'] === 'pool' && $r['marks'] === null && $r['q']['question_type'] === 'subjective') {
                $r['marks'] = $r['q']['marks'];
            }
        }
        return $rows;
    }

    /**
     * Bank questions of one chapter to choose from by hand, PAGE at a time:
     * ['rows' => [...], 'total' => n]. Each row says whether it is already on
     * the paper.
     */
    public static function search(array $staff, array $p, int $chapterId, string $type, string $level, string $text, int $page = 1): array
    {
        if (!self::chapterAllowed($staff, $chapterId)) {
            return ['rows' => [], 'total' => 0];
        }
        $where = 'q.chapter_id = ? AND ' . self::bankSql('q');
        $args = [$chapterId];
        if (in_array($type, ['single', 'multiple', 'numerical'], true)) {
            $where .= ' AND q.question_type = ?';
            $args[] = $type;
        }
        if (isset(self::LEVELS[$level])) {
            $where .= ' AND q.difficulty = ?';
            $args[] = $level;
        }
        $text = trim($text);
        if ($text !== '') {
            $where .= ' AND q.question LIKE ?';
            $args[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($text, 0, 100)) . '%';
        }
        $total = (int)Db::value("SELECT COUNT(*) FROM questions q WHERE $where", $args);
        $page = max(1, $page);
        $rows = Db::all("SELECT q.id, q.question, q.question_type, q.difficulty, q.image, q.options_in_figure,
                                q.option1, q.option2, q.option3, q.option4, q.option5, q.option6,
                                EXISTS (SELECT 1 FROM print_paper_items i WHERE i.paper_id = ? AND i.bank_question_id = q.id) AS on_paper
                           FROM questions q WHERE $where ORDER BY q.id LIMIT " . self::PAGE . ' OFFSET ' . (($page - 1) * self::PAGE),
            array_merge([(int)$p['id']], $args));
        return ['rows' => $rows, 'total' => $total];
    }

    /** The teacher's own pool, for ticking. */
    public static function pool(int $tid): array
    {
        return Db::all('SELECT q.id, q.question, q.question_type, q.difficulty, q.marks, c.name AS chapter_name
                          FROM teacher_questions q LEFT JOIN chapters c ON c.id = q.chapter_id
                         WHERE q.owner_id = ? ORDER BY q.id DESC LIMIT 300', [$tid]);
    }

    // ---- printing -----------------------------------------------------------------------------

    /**
     * The paper as printed, set A or B: sections in order, each a list of
     * ['n', 'q', 'order' (the option numbers in printed order), 'marks'],
     * the answer key (number => what to write) and the total marks.
     */
    public static function layout(array $p, string $set = 'A'): array
    {
        $set = $set === 'B' ? 'B' : 'A';
        $sections = [];
        foreach (self::items($p) as $it) {
            if ($it['q'] === null) {
                continue;
            }
            $sections[$it['section']][] = $it;
        }
        $out = [];
        $key = [];
        $total = 0.0;
        $n = 0;
        foreach ($sections as $name => $list) {
            // A passage's questions next to each other are one unit: Set B
            // moves the unit, never splits it, and keeps their own order.
            $units = [];
            foreach ($list as $it) {
                $pid = $it['passage'] !== null ? (int)$it['q']['passage_id'] : 0;
                $last = array_key_last($units);
                if ($pid && $last !== null && $units[$last]['pid'] === $pid) {
                    $units[$last]['items'][] = $it;
                } else {
                    $units[] = ['pid' => $pid, 'key' => $pid ? 'p' . $pid : (string)$it['id'], 'items' => [$it]];
                }
            }
            if ($set === 'B') {
                $units = self::shuffled($units, 'q' . $p['id'] . '|' . $name, static fn($u) => $u['key']);
            }
            $list = [];
            foreach ($units as $u) {
                foreach ($u['items'] as $i => $it) {
                    $it['passage_first'] = $u['pid'] && $i === 0 ? count($u['items']) : 0;
                    $list[] = $it;
                }
            }
            $rows = [];
            foreach ($list as $it) {
                $n++;
                $q = $it['q'];
                $opts = [];
                if (in_array($q['question_type'], ['single', 'multiple', 'passage'], true)) {
                    for ($i = 1; $i <= 6; $i++) {
                        $text = (string)($q['option' . $i] ?? '');
                        $pic = (string)($q['option' . $i . '_image'] ?? '');
                        if ($text !== '' || $pic !== '' || ((int)$q['options_in_figure'] && $i <= 4)) {
                            $opts[] = $i;
                        }
                    }
                    if ($set === 'B' && !(int)$q['options_in_figure'] && count($opts) > 1) {
                        $opts = self::shuffled($opts, 'o' . $p['id'] . '|' . $it['id'], static fn($i) => (string)$i);
                    }
                }
                $rows[] = ['n' => $n, 'item' => $it, 'q' => $q, 'order' => $opts, 'marks' => $it['marks'] !== null ? (float)$it['marks'] : null,
                    // On the first question of a passage: the passage, and the questions it is for.
                    'passage' => $it['passage_first'] ? $it['passage'] + ['from' => $n, 'to' => $n + $it['passage_first'] - 1] : null];
                $key[$n] = self::answer($q, $opts);
                $total += (float)($it['marks'] ?? 0);
            }
            $out[] = ['name' => (string)$name, 'rows' => $rows];
        }
        return ['sections' => $out, 'key' => $key, 'total' => $total, 'count' => $n];
    }

    /** What the key says for one printed question, with the options as printed. */
    public static function answer(array $q, array $order): string
    {
        $type = (string)$q['question_type'];
        if ($type === 'numerical') {
            $tol = (float)($q['numerical_tolerance'] ?? 0);
            return self::num((float)$q['numerical_answer']) . ($tol > 0 ? ' ± ' . self::num($tol) : '');
        }
        if ($type === 'subjective') {
            return 'Written answer';
        }
        $right = parse_options((string)$q['correct_options']);
        $letters = [];
        foreach ($order as $pos => $orig) {
            if (in_array($orig, $right, true)) {
                $letters[] = '(' . option_letter($pos + 1) . ')';
            }
        }
        return $letters ? implode(' ', $letters) : '—';
    }

    /** The same order every time for the same seed: sorted by a hash, not by chance. */
    private static function shuffled(array $list, string $seed, callable $key): array
    {
        usort($list, static fn($a, $b) => strcmp(md5($seed . '|' . $key($a)), md5($seed . '|' . $key($b))));
        return $list;
    }

    public static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
