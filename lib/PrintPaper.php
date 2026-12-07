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
            // Each chapter's questions of this kind, the ones never on their papers first (1.88.0), one from each in turn.
            $lists = [];
            foreach ($from as $ch) {
                $lists[] = array_column(self::pick($staff, $id, (int)$ch, $s['type'], '', (int)$s['count'], true), 'id');
            }
            $pick = self::roundRobin($lists, (int)$s['count']);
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
     * level: '' or 'mix' (any), one level, a ready mix of self::MIXES, or
     * 'custom' with the teacher's own number of each ($own; the count is
     * their sum). A mix that runs short at one level is made up from the
     * others. With $fresh (1.88.0) the questions never on their papers come
     * first. The questions are picked first, a share from each chapter in
     * turn, and the paper is made only when at least one was found, so a
     * search that finds nothing never uses up one of the month's papers.
     * A DPP with no title is numbered after their last one.
     *
     * @return array{id:int, added:int, want:int, reused:int, short:array}
     */
    public static function quick(array $staff, string $kind, array $chapterIds, int $count, string $level, string $title = '', bool $fresh = true, array $own = []): array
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
        $targets = self::levelTargets($level, $count, $own);
        $count = array_sum($targets);
        if ($count < 1 || $count > $max) {
            throw new InvalidArgumentException('Ask for 1 to ' . $max . ' questions.');
        }
        $byLevel = isset(self::LEVELS[$level]);
        $got = self::pickMix($staff, 0, $chosen, '', $targets, $fresh, !$byLevel);
        if (!$got['ids']) {
            throw new InvalidArgumentException($byLevel
                ? 'Those chapters have no ' . strtolower(self::LEVELS[$level]) . ' questions. Try Mix, or other chapters.'
                : 'Those chapters have no questions you can use yet. Try other chapters.');
        }
        if (trim($title) === '') {
            $about = $names[$chosen[0]] . (count($chosen) > 1 ? ' + ' . (count($chosen) - 1) . ' more' : '');
            $title = $kind === 'dpp'
                ? 'DPP ' . self::nextNumber($staff, 'dpp') . ' · ' . $about
                : self::KINDS[$kind] . ' · ' . $about . ' · ' . date('j M');
        }
        $t = Tutor::find((int)$staff['id']) ?? [];
        // New papers start with the instructions and marks setting of their Paper design (1.80.0).
        $design = Tutor::design($t['paper_design'] ?? null);
        $id = self::create($staff, [
            'kind' => $kind, 'title' => mb_substr($title, 0, 160),
            'header_name' => (string)(($t['institute_name'] ?? '') ?: ($t['name'] ?? '')),
            'duration_min' => '', 'instructions' => $design['instructions'], 'show_marks' => $design['show_marks'],
        ]);
        return ['id' => $id, 'added' => self::insert($id, $got['ids'], 'bank_question_id', '', ''), 'want' => $count, 'reused' => $got['reused'], 'short' => $got['short']];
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
        self::normalize($id);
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
        self::writeOrder($id, $order);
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
        self::normalize($id);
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
    public static function search(array $staff, array $p, int $chapterId, string $type, string $level, string $text, int $page = 1, bool $onlyNew = false): array
    {
        if (!self::chapterAllowed($staff, $chapterId)) {
            return ['rows' => [], 'total' => 0];
        }
        $where = 'q.chapter_id = ? AND ' . self::bankSql('q');
        $args = [$chapterId];
        // Only the ones never on their other papers (1.88.0).
        if ($onlyNew) {
            $kind = self::kindReady() ? ' AND pp.owner_kind = ' . Db::pdo()->quote(self::kindOf($staff)) : '';
            $where .= ' AND NOT EXISTS (SELECT 1 FROM print_paper_items ui JOIN print_papers pp ON pp.id = ui.paper_id WHERE ui.bank_question_id = q.id AND pp.owner_id = ?' . $kind . ' AND pp.id <> ?)';
            $args[] = (int)$staff['id'];
            $args[] = (int)$p['id'];
        }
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

    // ---- picking: new questions first, level mixes (1.88.0) -----------------------------------

    /** Ready level mixes: shares of easy, medium and hard in a hundred. */
    public const MIXES = [
        'balanced' => ['Balanced', ['easy' => 40, 'medium' => 40, 'hard' => 20]],
        'easier'   => ['More easy', ['easy' => 60, 'medium' => 30, 'hard' => 10]],
        'harder'   => ['More hard', ['easy' => 20, 'medium' => 40, 'hard' => 40]],
    ];

    /**
     * Their own earlier use of each question: a LEFT JOIN giving u.last_at (the
     * newest paper of theirs that has it, other than $exceptPaper), so picks can
     * take the questions they have never used first. Read from the papers they
     * keep: a deleted paper's questions count as new again.
     *
     * @return array{0:string,1:array}
     */
    private static function usageJoin(array $who, int $exceptPaper): array
    {
        $kind = self::kindReady() ? ' AND pp.owner_kind = ?' : '';
        $args = [(int)$who['id']];
        if ($kind !== '') {
            $args[] = self::kindOf($who);
        }
        $args[] = $exceptPaper;
        return [' LEFT JOIN (SELECT i.bank_question_id AS qid, MAX(pp.created_at) AS last_at FROM print_paper_items i JOIN print_papers pp ON pp.id = i.paper_id
                              WHERE pp.owner_id = ?' . $kind . ' AND pp.id <> ? AND i.bank_question_id IS NOT NULL GROUP BY i.bank_question_id) u ON u.qid = q.id', $args];
    }

    /**
     * Up to $limit bank questions of one chapter for a paper: not on it, not in
     * $exclude, of a kind and level ('' any). With $fresh, the ones never on
     * their papers come first (at random), then the ones used longest ago.
     *
     * @return list<array{id:int,used:bool}>
     */
    private static function pick(array $who, int $paperId, int $chapterId, string $type, string $level, int $limit, bool $fresh, array $exclude = []): array
    {
        if ($limit < 1) {
            return [];
        }
        [$join, $args] = self::usageJoin($who, $paperId);
        $where = 'q.chapter_id = ? AND ' . self::bankSql('q');
        $args[] = $chapterId;
        if (in_array($type, ['single', 'multiple', 'numerical'], true)) {
            $where .= ' AND q.question_type = ?';
            $args[] = $type;
        }
        if (isset(self::LEVELS[$level])) {
            $where .= ' AND q.difficulty = ?';
            $args[] = $level;
        }
        if ($paperId > 0) {
            $where .= ' AND q.id NOT IN (SELECT bank_question_id FROM print_paper_items WHERE paper_id = ? AND bank_question_id IS NOT NULL)';
            $args[] = $paperId;
        }
        $exclude = array_values(array_filter(array_map('intval', $exclude)));
        if ($exclude) {
            $where .= ' AND q.id NOT IN (' . implode(',', $exclude) . ')';
        }
        $rows = Db::all('SELECT q.id, u.last_at FROM questions q' . $join . ' WHERE ' . $where
            . ' ORDER BY ' . ($fresh ? '(u.last_at IS NOT NULL), u.last_at, ' : '') . 'RAND() LIMIT ' . (int)$limit, $args);
        return array_map(static fn($r) => ['id' => (int)$r['id'], 'used' => $r['last_at'] !== null], $rows);
    }

    /** One from each list in turn until $count are taken. */
    private static function roundRobin(array $lists, int $count): array
    {
        $out = [];
        for ($round = 0; count($out) < $count; $round++) {
            $any = false;
            foreach ($lists as $l) {
                if (isset($l[$round]) && count($out) < $count) {
                    $out[] = $l[$round];
                    $any = true;
                }
            }
            if (!$any) {
                break;
            }
        }
        return $out;
    }

    /**
     * How many of each level a paper of $count asks for: one level, a ready
     * mix (largest remainders, so they add up), or the teacher's own numbers.
     * 'any' is no level.
     *
     * @return array<string,int>
     */
    public static function levelTargets(string $level, int $count, array $own = []): array
    {
        if (isset(self::LEVELS[$level])) {
            return [$level => $count];
        }
        if ($level === 'custom') {
            $out = [];
            foreach (array_keys(self::LEVELS) as $l) {
                $n = (int)($own[$l] ?? 0);
                if ($n < 0 || $n > self::MAX_ITEMS) {
                    throw new InvalidArgumentException('Give each level a number from 0 to ' . self::MAX_ITEMS . '.');
                }
                if ($n > 0) {
                    $out[$l] = $n;
                }
            }
            if (!$out) {
                throw new InvalidArgumentException('Give at least one level a number.');
            }
            return $out;
        }
        if (!isset(self::MIXES[$level])) {
            return ['any' => $count];
        }
        $shares = self::MIXES[$level][1];
        $out = [];
        $rest = [];
        foreach ($shares as $l => $s) {
            $exact = $count * $s / 100;
            $out[$l] = (int)floor($exact);
            $rest[$l] = $exact - $out[$l];
        }
        arsort($rest);
        foreach (array_keys($rest) as $l) {
            if (array_sum($out) >= $count) {
                break;
            }
            $out[$l]++;
        }
        return array_filter($out);
    }

    /**
     * Pick a level mix from chapters, a share from each chapter in turn for
     * each level. With $topUp, a level that runs short is made up from any
     * level so the paper still has $count.
     *
     * @return array{ids:list<int>,reused:int,short:array<string,array{0:int,1:int}>}
     */
    private static function pickMix(array $who, int $paperId, array $chapterIds, string $type, array $targets, bool $fresh, bool $topUp): array
    {
        $chosen = [];
        $reused = 0;
        $short = [];
        foreach ($targets as $l => $n) {
            $lists = [];
            foreach ($chapterIds as $ch) {
                $lists[] = self::pick($who, $paperId, (int)$ch, $type, $l === 'any' ? '' : $l, $n, $fresh, array_column($chosen, 'id'));
            }
            $got = self::roundRobin($lists, $n);
            $chosen = array_merge($chosen, $got);
            if (count($got) < $n) {
                $short[$l] = [count($got), $n];
            }
        }
        $want = array_sum($targets);
        if ($topUp && count($chosen) < $want) {
            $lists = [];
            foreach ($chapterIds as $ch) {
                $lists[] = self::pick($who, $paperId, (int)$ch, $type, '', $want - count($chosen), $fresh, array_column($chosen, 'id'));
            }
            $chosen = array_merge($chosen, self::roundRobin($lists, $want - count($chosen)));
        }
        foreach ($chosen as $c) {
            $reused += $c['used'] ? 1 : 0;
        }
        return ['ids' => array_column($chosen, 'id'), 'reused' => $reused, 'short' => $short];
    }

    /**
     * Add questions of one chapter by level: $counts is level => how many
     * ('any' for no level), easy ones first. New ones first with $fresh.
     *
     * @return array{added:int,reused:int,short:array<string,array{0:int,1:int}>}
     */
    public static function addMix(array $who, int $id, int $chapterId, string $type, array $counts, string $section = '', string $marks = '', bool $fresh = true): array
    {
        self::own($who, $id);
        if (!self::chapterAllowed($who, $chapterId)) {
            throw new InvalidArgumentException('Choose a chapter you may use.');
        }
        $targets = [];
        foreach (array_merge(array_keys(self::LEVELS), ['any']) as $l) {
            $n = (int)($counts[$l] ?? 0);
            if ($n < 0) {
                throw new InvalidArgumentException('Numbers cannot be below 0.');
            }
            if ($n > 0) {
                $targets[$l] = $n;
            }
        }
        $total = array_sum($targets);
        if ($total < 1 || $total > self::MAX_PICK) {
            throw new InvalidArgumentException('Add 1 to ' . self::MAX_PICK . ' questions at a time.');
        }
        self::room($id, $total);
        $got = self::pickMix($who, $id, [$chapterId], $type, $targets, $fresh, false);
        $added = self::insert($id, $got['ids'], 'bank_question_id', $section, $marks);
        return ['added' => $added, 'reused' => $got['reused'], 'short' => $got['short']];
    }

    /**
     * Their earlier papers that had these questions: question id => the newest
     * such paper's title. $exceptPaper is left out.
     *
     * @return array<int,string>
     */
    public static function usedOn(array $who, array $questionIds, int $exceptPaper = 0): array
    {
        $ids = array_values(array_filter(array_map('intval', $questionIds)));
        if (!$ids) {
            return [];
        }
        $kind = self::kindReady() ? ' AND p.owner_kind = ' . Db::pdo()->quote(self::kindOf($who)) : '';
        $out = [];
        foreach (Db::all('SELECT i.bank_question_id AS qid, p.title FROM print_paper_items i JOIN print_papers p ON p.id = i.paper_id
                           WHERE p.owner_id = ?' . $kind . ' AND p.id <> ? AND i.bank_question_id IN (' . implode(',', $ids) . ')
                           ORDER BY p.created_at, p.id', [(int)$who['id'], $exceptPaper]) as $r) {
            $out[(int)$r['qid']] = (string)$r['title'];
        }
        return $out;
    }

    /**
     * Their chapters with what is in the bank and what they have used:
     * chapter id => [level => [all, used]], 'all', 'used', 'passages'.
     *
     * @return array<int,array>
     */
    public static function coverage(array $who): array
    {
        $ids = array_map(static fn($c) => (int)$c['id'], self::chapters($who));
        if (!$ids) {
            return [];
        }
        $in = implode(',', $ids);
        [$join, $args] = self::usageJoin($who, 0);
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['easy' => [0, 0], 'medium' => [0, 0], 'hard' => [0, 0], 'all' => 0, 'used' => 0, 'passages' => 0];
        }
        foreach (Db::all('SELECT q.chapter_id, q.difficulty, COUNT(*) AS n, SUM(u.qid IS NOT NULL) AS used FROM questions q' . $join
                         . ' WHERE q.chapter_id IN (' . $in . ') AND ' . self::bankSql('q') . ' GROUP BY q.chapter_id, q.difficulty', $args) as $r) {
            $c = (int)$r['chapter_id'];
            $l = isset(self::LEVELS[$r['difficulty']]) ? (string)$r['difficulty'] : 'medium';
            $out[$c][$l][0] += (int)$r['n'];
            $out[$c][$l][1] += (int)$r['used'];
            $out[$c]['all'] += (int)$r['n'];
            $out[$c]['used'] += (int)$r['used'];
        }
        foreach (Db::all('SELECT q.chapter_id, COUNT(DISTINCT q.passage_id) AS n FROM questions q WHERE q.chapter_id IN (' . $in . ') AND ' . self::passageSql('q')
                         . ' GROUP BY q.chapter_id') as $r) {
            $out[(int)$r['chapter_id']]['passages'] = (int)$r['n'];
        }
        return $out;
    }

    // ---- changing one question, and series (1.88.0) ------------------------------------------

    /**
     * Put another question in one question's place: the same chapter and kind,
     * at the same level, or one easier or harder ($to 'easier' / 'harder'),
     * never on the paper, new ones first. Section, marks and place stay. A
     * passage's question is never swapped alone.
     */
    public static function swap(array $who, int $id, int $itemId, string $to = ''): int
    {
        self::own($who, $id);
        $it = Db::one('SELECT i.id, i.bank_question_id, q.chapter_id, q.question_type, q.difficulty, q.passage_id
                         FROM print_paper_items i JOIN questions q ON q.id = i.bank_question_id WHERE i.id = ? AND i.paper_id = ?', [$itemId, $id]);
        if (!$it) {
            throw new InvalidArgumentException('That question is not on the paper, or is not from the bank.');
        }
        if (!empty($it['passage_id'])) {
            throw new InvalidArgumentException('A passage\'s questions go together: remove the passage and add another.');
        }
        if (!self::chapterAllowed($who, (int)$it['chapter_id'])) {
            throw new InvalidArgumentException('That chapter is no longer open to you.');
        }
        $order = array_keys(self::LEVELS);
        $at = array_search((string)$it['difficulty'], $order, true);
        $at = $at === false ? 1 : $at;
        $want = $to === 'easier' ? $at - 1 : ($to === 'harder' ? $at + 1 : $at);
        if ($want < 0 || $want >= count($order)) {
            throw new InvalidArgumentException($to === 'easier' ? 'This one is already easy.' : 'This one is already hard.');
        }
        $level = $order[$want];
        $got = self::pick($who, $id, (int)$it['chapter_id'], (string)$it['question_type'], $level, 1, true);
        if (!$got) {
            throw new InvalidArgumentException('No other ' . strtolower(self::LEVELS[$level]) . ' ' . strtolower(self::TYPES[$it['question_type']] ?? 'question') . ' question in this chapter.');
        }
        Db::update('print_paper_items', ['bank_question_id' => $got[0]['id']], 'id = ? AND paper_id = ?', [$itemId, $id]);
        Db::run('UPDATE print_papers SET updated_at = NOW() WHERE id = ?', [$id]);
        return $got[0]['id'];
    }

    /** A paper number moved on by one, keeping its zeros: 07 → 08. */
    private static function bump(string $n): string
    {
        return str_pad((string)((int)$n + 1), strlen($n), '0', STR_PAD_LEFT);
    }

    /** The number written after DPP, Test, Sheet… in a title, or null. */
    private static function titleNumber(string $title): ?array
    {
        return preg_match('/^(.*?\b(?:DPP|Test|Paper|Practice|Sheet|Worksheet|Assignment)\s*(?:No\.?\s*)?[-#:.]?\s*)(\d{1,4})(.*)$/iu', $title, $m) ? $m : null;
    }

    /**
     * The title of the next paper of a series: the number after DPP, Test,
     * Sheet… moved on by one ("DPP 07: Motion" → "DPP 08: Motion"); else the
     * last number in it; else " 2" added. A date this app wrote at the end is
     * made today's.
     */
    public static function nextTitle(string $title): string
    {
        if ($m = self::titleNumber($title)) {
            return mb_substr($m[1] . self::bump($m[2]) . $m[3], 0, 160);
        }
        $base = (string)preg_replace('/ · \d{1,2} [A-Z][a-z]{2}$/u', '', $title);
        $date = $base !== $title ? ' · ' . date('j M') : '';
        if (preg_match('/^(.*?)(\d{1,4})(\D*)$/u', $base, $m)) {
            return mb_substr($m[1] . self::bump($m[2]) . $m[3] . $date, 0, 160);
        }
        return mb_substr($base . ' 2' . $date, 0, 160);
    }

    /** The next number for their papers of a kind: one more than the highest written after DPP, Test… ("01" for the first). */
    public static function nextNumber(array $who, string $kind): string
    {
        $kindSql = self::kindReady() ? ' AND owner_kind = ' . Db::pdo()->quote(self::kindOf($who)) : '';
        $max = 0;
        $width = 2;
        foreach (Db::all('SELECT title FROM print_papers WHERE owner_id = ? AND kind = ?' . $kindSql, [(int)$who['id'], $kind]) as $r) {
            if (($m = self::titleNumber((string)$r['title'])) && (int)$m[2] >= $max) {
                $max = (int)$m[2];
                $width = max(2, strlen($m[2]));
            }
        }
        return str_pad((string)($max + 1), $width, '0', STR_PAD_LEFT);
    }

    /**
     * The next paper of a series: the same kind, top line, time, instructions,
     * marks setting, sections and marks, and for each question one of the same
     * chapter, kind and level, new ones first and never one of the paper it
     * follows (a passage: another passage of its chapter). The title's number moves on. Made only when something was
     * found, and it is one of the month's papers like any other.
     *
     * @return array{id:int,added:int,want:int,reused:int}
     */
    public static function next(array $who, int $id): array
    {
        $p = self::own($who, $id);
        $plan = [];
        $want = [];
        $seenPassage = [];
        $wantTotal = 0;
        foreach (self::items($p) as $it) {
            $q = $it['q'];
            if ($q === null || $it['from'] !== 'bank') {
                continue;
            }
            $wantTotal++;
            $marks = $it['marks'] !== null ? self::num((float)$it['marks']) : '';
            if (!empty($q['passage_id'])) {
                $pid = (int)$q['passage_id'];
                if (!isset($seenPassage[$pid])) {
                    $seenPassage[$pid] = true;
                    $plan[] = ['passage', (int)$q['chapter_id'], $pid, (string)$it['section'], $marks];
                }
                continue;
            }
            $key = (int)$q['chapter_id'] . '|' . $q['question_type'] . '|' . $q['difficulty'];
            $want[$key] = ($want[$key] ?? 0) + 1;
            $plan[] = ['q', $key, (string)$it['section'], $marks];
        }
        if (!$plan) {
            throw new InvalidArgumentException('This paper has no bank questions to follow.');
        }
        $lists = [];
        $chosen = [];
        $reused = 0;
        // Never a question of the paper it follows: fewer, and said so, rather than the same again.
        $exclude = array_values(array_filter(array_map(static fn($it) => (int)$it['bank_question_id'], self::items($p))));
        foreach ($want as $key => $n) {
            [$ch, $type, $level] = explode('|', $key);
            $lists[$key] = [];
            if (self::chapterAllowed($who, (int)$ch)) {
                foreach (self::pick($who, 0, (int)$ch, $type, $level, $n, true, array_merge($exclude, $chosen)) as $r) {
                    $lists[$key][] = $r['id'];
                    $chosen[] = $r['id'];
                    $reused += $r['used'] ? 1 : 0;
                }
            }
        }
        // Another passage of the chapter: one never on their papers first, never the same one.
        $usedPassages = [];
        if ($seenPassage) {
            $kind = self::kindReady() ? ' AND p.owner_kind = ' . Db::pdo()->quote(self::kindOf($who)) : '';
            $usedPassages = array_map('intval', array_column(Db::all('SELECT DISTINCT q.passage_id FROM print_paper_items i JOIN print_papers p ON p.id = i.paper_id
                JOIN questions q ON q.id = i.bank_question_id WHERE p.owner_id = ?' . $kind . ' AND q.passage_id IS NOT NULL', [(int)$who['id']]), 'passage_id'));
        }
        $passageFor = [];
        foreach ($plan as $i => $step) {
            if ($step[0] !== 'passage') {
                continue;
            }
            $best = null;
            foreach (self::passages($who, $step[1]) as $ps) {
                $pid = (int)$ps['id'];
                if ($pid === $step[2] || in_array($pid, $passageFor, true)) {
                    continue;
                }
                if (!in_array($pid, $usedPassages, true)) {
                    $best = $pid;
                    break;
                }
                $best ??= $pid;
            }
            if ($best !== null) {
                $passageFor[$i] = $best;
            }
        }
        if (!$chosen && !$passageFor) {
            throw new InvalidArgumentException('The chapters of this paper have no other questions of those kinds and levels.');
        }
        $new = self::create($who, [
            'kind' => $p['kind'], 'title' => self::nextTitle((string)$p['title']), 'header_name' => (string)$p['header_name'],
            'duration_min' => $p['duration_min'] !== null ? (string)$p['duration_min'] : '', 'instructions' => (string)$p['instructions'], 'show_marks' => (int)$p['show_marks'],
        ]);
        if (self::optionsReady() && !empty($p['options'])) {
            // The print choices come along; the test date is the new paper's own.
            self::writeOptions($new, ['date' => ''] + self::options($p));
        }
        $added = 0;
        foreach ($plan as $i => $step) {
            if ($step[0] === 'q') {
                $qid = array_shift($lists[$step[1]]);
                if ($qid !== null) {
                    $added += self::insert($new, [$qid], 'bank_question_id', $step[2], $step[3]);
                }
                continue;
            }
            if (isset($passageFor[$i])) {
                try {
                    $added += self::addPassage($who, $new, $passageFor[$i], $step[3], $step[4]);
                } catch (InvalidArgumentException $e) {
                    // No room or nothing left: the paper keeps what it has.
                }
            }
        }
        return ['id' => $new, 'added' => $added, 'want' => $wantTotal, 'reused' => $reused];
    }

    // ---- arranging the paper (1.88.0) --------------------------------------------------------

    /** The section headings in the order they print (first use). */
    public static function sectionNames(int $id): array
    {
        $out = [];
        foreach (Db::all('SELECT section FROM print_paper_items WHERE paper_id = ? ORDER BY pos, id', [$id]) as $r) {
            $out[(string)$r['section']] = true;
        }
        return array_map('strval', array_keys($out));
    }

    /** Write the items' places in this order (item ids). */
    private static function writeOrder(int $id, array $itemIds): void
    {
        foreach (array_values($itemIds) as $i => $item) {
            Db::run('UPDATE print_paper_items SET pos = ? WHERE id = ? AND paper_id = ?', [$i + 1, (int)$item, $id]);
        }
        self::normalize($id);
    }

    /**
     * Keep each section's questions together, sections in the order they
     * first appear, so the list's numbers are the printed ones (the print
     * groups by section).
     */
    private static function normalize(int $id): void
    {
        $rows = Db::all('SELECT id, section, pos FROM print_paper_items WHERE paper_id = ? ORDER BY pos, id', [$id]);
        $groups = [];
        foreach ($rows as $r) {
            $groups[(string)$r['section']][] = $r;
        }
        $i = 0;
        foreach ($groups as $list) {
            foreach ($list as $r) {
                if ((int)$r['pos'] !== ++$i) {
                    Db::run('UPDATE print_paper_items SET pos = ? WHERE id = ?', [$i, (int)$r['id']]);
                }
            }
        }
        Db::run('UPDATE print_papers SET updated_at = NOW() WHERE id = ?', [$id]);
    }

    /** Put the questions in this order: every question of the paper, each once (item ids). */
    public static function reorder(array $who, int $id, array $itemIds): void
    {
        self::own($who, $id);
        $have = array_map('intval', array_column(Db::all('SELECT id FROM print_paper_items WHERE paper_id = ?', [$id]), 'id'));
        $ids = array_values(array_unique(array_map('intval', $itemIds)));
        sort($have);
        $check = $ids;
        sort($check);
        if ($check !== $have) {
            throw new InvalidArgumentException('The paper changed meanwhile. Open it again.');
        }
        self::writeOrder($id, $ids);
    }

    /** Give every question of one section a new heading ('' for none). */
    public static function renameSection(array $who, int $id, string $from, string $to): void
    {
        self::own($who, $id);
        Db::run('UPDATE print_paper_items SET section = ? WHERE paper_id = ? AND section = ?', [self::cleanSection($to), $id, $from]);
        self::onRename($id, $from, self::cleanSection($to));
    }

    /** The same marks for every question of one section ('' clears them). */
    public static function sectionMarks(array $who, int $id, string $section, string $marks): int
    {
        self::own($who, $id);
        return Db::run('UPDATE print_paper_items SET marks = ? WHERE paper_id = ? AND section = ?', [self::cleanMarks($marks), $id, $section])->rowCount();
    }

    /** Move a whole section before the one above it (-1) or after the one below (+1). */
    public static function moveSection(array $who, int $id, string $section, int $dir): void
    {
        self::own($who, $id);
        $names = self::sectionNames($id);
        $at = array_search($section, $names, true);
        $to = $at === false ? false : $at + ($dir < 0 ? -1 : 1);
        if ($at === false || $to < 0 || $to >= count($names)) {
            return;
        }
        [$names[$at], $names[$to]] = [$names[$to], $names[$at]];
        $rows = Db::all('SELECT id, section FROM print_paper_items WHERE paper_id = ? ORDER BY pos, id', [$id]);
        $order = [];
        foreach ($names as $n) {
            foreach ($rows as $r) {
                if ((string)$r['section'] === $n) {
                    $order[] = (int)$r['id'];
                }
            }
        }
        self::writeOrder($id, $order);
    }

    /** Put one question at a place (1 = first), the others closing up around it. */
    public static function moveTo(array $who, int $id, int $itemId, int $place): void
    {
        self::own($who, $id);
        $order = array_map('intval', array_column(Db::all('SELECT id FROM print_paper_items WHERE paper_id = ? ORDER BY pos, id', [$id]), 'id'));
        $at = array_search($itemId, $order, true);
        if ($at === false) {
            return;
        }
        array_splice($order, $at, 1);
        array_splice($order, max(0, min(count($order), $place - 1)), 0, [$itemId]);
        self::writeOrder($id, $order);
    }

    public const ARRANGE = ['level' => 'Easy first', 'chapter' => 'By chapter', 'shuffle' => 'Shuffle'];

    /**
     * Arrange the questions inside each section: easy first, by chapter, or
     * shuffled. Sections keep their order and a passage's questions stay
     * together in their own order.
     */
    public static function arrange(array $who, int $id, string $how): void
    {
        $p = self::own($who, $id);
        if (!isset(self::ARRANGE[$how])) {
            throw new InvalidArgumentException('Choose how to arrange the questions.');
        }
        $rank = array_flip(array_keys(self::LEVELS));
        $units = [];
        foreach (self::items($p) as $it) {
            $sec = (string)$it['section'];
            $pid = $it['q'] !== null ? (int)($it['q']['passage_id'] ?? 0) : 0;
            $last = isset($units[$sec]) ? array_key_last($units[$sec]) : null;
            if ($pid && $last !== null && $units[$sec][$last]['pid'] === $pid) {
                $units[$sec][$last]['ids'][] = (int)$it['id'];
                continue;
            }
            $units[$sec][] = ['pid' => $pid, 'ids' => [(int)$it['id']], 'n' => count($units[$sec] ?? []),
                'level' => $rank[(string)($it['q']['difficulty'] ?? 'medium')] ?? 1, 'chapter' => (string)($it['q']['chapter_name'] ?? '')];
        }
        $order = [];
        foreach ($units as $list) {
            if ($how === 'shuffle') {
                shuffle($list);
            } else {
                usort($list, static fn($a, $b) => ($how === 'level' ? $a['level'] <=> $b['level'] : strcasecmp($a['chapter'], $b['chapter'])) ?: $a['n'] <=> $b['n']);
            }
            foreach ($list as $u) {
                array_push($order, ...$u['ids']);
            }
        }
        self::writeOrder($id, $order);
    }

    /** A section renamed: what is kept per section follows it (migration 095). */
    private static function onRename(int $id, string $from, string $to): void
    {
        if ($from === $to || !self::optionsReady()) {
            return;
        }
        $p = self::find($id);
        $o = $p ? self::options($p) : null;
        if ($o === null || !isset($o['sections'][$from])) {
            return;
        }
        // Merged into a section that has its own choices: those stay.
        $o['sections'][$to] ??= $o['sections'][$from];
        unset($o['sections'][$from]);
        self::writeOptions($id, $o);
    }

    // ---- how it prints (migration 095, 1.89.0) -----------------------------------------------

    /** What a paper with no choices prints as: as every paper did before 095. */
    public const OPTION_DEFAULTS = ['date' => '', 'space' => 'none', 'section_page' => 0, 'key' => 'solutions', 'sections' => []];
    /** Room to work after each question, in millimetres on the page. */
    public const SPACES = ['none' => ['None', 0], 'small' => ['A little', 14], 'large' => ['A lot', 34]];
    public const KEYS = ['solutions' => 'Answers and worked solutions', 'answers' => 'Answers only'];
    public const NOTE_MAX = 160;

    private static ?bool $optionsReady = null;

    public static function optionsReady(): bool
    {
        if (self::$optionsReady === null) {
            try {
                self::$optionsReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'print_papers' AND COLUMN_NAME = 'options'");
            } catch (PDOException $e) {
                self::$optionsReady = false;
            }
        }
        return self::$optionsReady;
    }

    /**
     * A paper's print choices, every key present and in range. 'sections' is
     * heading => ['neg' => marks lost for a wrong answer or null, 'note' => a
     * line under the heading].
     */
    public static function options(array $p): array
    {
        $raw = json_decode((string)($p['options'] ?? ''), true);
        $raw = is_array($raw) ? $raw : [];
        $o = self::OPTION_DEFAULTS;
        if (isset($raw['date']) && is_string($raw['date']) && self::validDate($raw['date'])) {
            $o['date'] = $raw['date'];
        }
        if (isset($raw['space'], self::SPACES[$raw['space']])) {
            $o['space'] = (string)$raw['space'];
        }
        $o['section_page'] = empty($raw['section_page']) ? 0 : 1;
        if (isset($raw['key'], self::KEYS[$raw['key']])) {
            $o['key'] = (string)$raw['key'];
        }
        foreach ((array)($raw['sections'] ?? []) as $name => $sec) {
            if (!is_array($sec)) {
                continue;
            }
            $neg = isset($sec['neg']) && is_numeric($sec['neg']) && (float)$sec['neg'] > 0 ? round((float)$sec['neg'], 2) : null;
            $note = mb_substr(trim((string)($sec['note'] ?? '')), 0, self::NOTE_MAX);
            if ($neg !== null || $note !== '') {
                $o['sections'][(string)$name] = ['neg' => $neg, 'note' => $note];
            }
        }
        return $o;
    }

    private static function validDate(string $d): bool
    {
        return (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && (int)$m[1] >= 2000 && (int)$m[1] <= 2100;
    }

    private static function writeOptions(int $id, array $o): void
    {
        $o['sections'] = array_filter($o['sections'], static fn($s) => $s['neg'] !== null || $s['note'] !== '');
        Db::update('print_papers', ['options' => $o === self::OPTION_DEFAULTS ? null : json_encode($o, JSON_UNESCAPED_UNICODE)], 'id = ?', [$id]);
    }

    /** The paper's own choices: date, room to work, sections on new pages, the key. */
    public static function setOptions(array $who, int $id, array $in): void
    {
        $p = self::own($who, $id);
        if (!self::optionsReady()) {
            throw new RuntimeException('These choices need the database update (migration 095).');
        }
        $o = self::options($p);
        $date = trim((string)($in['test_date'] ?? ''));
        if ($date !== '' && !self::validDate($date)) {
            throw new InvalidArgumentException('Give the test date as a day of the calendar, or leave it empty.');
        }
        $space = (string)($in['space'] ?? 'none');
        $key = (string)($in['key'] ?? 'solutions');
        $o['date'] = $date;
        $o['space'] = isset(self::SPACES[$space]) ? $space : 'none';
        $o['section_page'] = empty($in['section_page']) ? 0 : 1;
        $o['key'] = isset(self::KEYS[$key]) ? $key : 'solutions';
        self::writeOptions($id, $o);
    }

    /** One section's marks lost for a wrong answer ('' none) and the line under its heading. */
    public static function setSectionOptions(array $who, int $id, string $section, string $neg, string $note): void
    {
        $p = self::own($who, $id);
        if (!self::optionsReady()) {
            throw new RuntimeException('These choices need the database update (migration 095).');
        }
        if (!in_array($section, self::sectionNames($id), true)) {
            throw new InvalidArgumentException('That section is not on the paper.');
        }
        $neg = trim(str_replace(',', '.', ltrim(trim($neg), '-−')));
        if ($neg !== '' && (!is_numeric($neg) || (float)$neg < 0 || (float)$neg > 1000)) {
            throw new InvalidArgumentException('Marks lost: a number from 0 to 1000, or leave it empty.');
        }
        $note = trim((string)preg_replace('/\s+/u', ' ', $note));
        if (mb_strlen($note) > self::NOTE_MAX) {
            throw new InvalidArgumentException('The line under a heading is up to ' . self::NOTE_MAX . ' characters.');
        }
        $o = self::options($p);
        $o['sections'][$section] = ['neg' => $neg === '' || (float)$neg == 0.0 ? null : round((float)$neg, 2), 'note' => $note];
        self::writeOptions($id, $o);
    }

    /**
     * What a section's heading says about marking: "+4, −1 for a wrong answer"
     * when every question has the same marks, else "−1 for a wrong answer";
     * '' with no marks lost.
     */
    public static function markingLine(array $rows, ?float $neg): string
    {
        if ($neg === null) {
            return '';
        }
        $marks = array_values(array_unique(array_map(static fn($r) => $r['marks'] === null ? 'x' : self::num((float)$r['marks']), $rows)));
        $lose = '−' . self::num($neg) . ' for a wrong answer';
        return count($marks) === 1 && $marks[0] !== 'x' ? '+' . $marks[0] . ' for a right answer, ' . $lose : $lose;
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
