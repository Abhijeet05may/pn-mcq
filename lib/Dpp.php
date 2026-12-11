<?php

/**
 * A teacher's DPP written with the AI (migration 097, release 2.5.0). The
 * teacher says what was taught (a chapter, a topic, their own words, or
 * pictures of the notes), the generator's model writes the questions with
 * their key and solution, and the reviewer's model solves each without the
 * key (AiGenerator::judge()). A question the reviewer answers differently
 * is marked "Check this"; nothing is changed by the AI after it is written.
 *
 * The only reader and writer of dpp_drafts and dpp_draft_items. Questions
 * wait here until the teacher has read them, changed or replaced the ones
 * they want and pressed "Make the DPP": only then are they copied into the
 * teacher's own pool (TeacherTest::poolFromAi(), source 'ai'), never the
 * bank, and a DPP (teacher_tests.kind 'dpp') is made from them as a draft
 * for the teacher to send.
 *
 * Like the generator, a draft is stepped by the browser: one model call per
 * request (teacher/dpp_step.php). Pictures of the notes are read once into
 * text and deleted; they are sent to the AI and never shown to anyone.
 */

declare(strict_types=1);

final class Dpp
{
    public const TYPES = ['single' => 'Single correct', 'multiple' => 'One or more correct', 'numerical' => 'Numerical'];
    public const LEVELS = ['mix' => 'A mix of levels', 'easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'];
    /** Questions in one DPP written with the AI. */
    public const MIN_COUNT = 5;
    public const MAX_COUNT = 25;
    /** Questions one writing call asks for. */
    public const PER_CALL = 5;
    /** Pictures of the notes, and the size of each as it arrives (the browser makes it smaller first). */
    public const MAX_PICTURES = 5;
    public const PICTURE_BYTES = 4 * 1024 * 1024;
    /** What the teacher may type. */
    public const NOTES_MAX = 8000;
    /** Questions the AI may write for one teacher in a day. */
    public const PER_DAY = 100;
    /** A draft not made into a DPP is deleted after this. */
    public const KEEP_DAYS = 14;
    /** Levels of a "mix", as shares of the DPP. */
    private const MIX = ['easy' => 0.3, 'medium' => 0.4, 'hard' => 0.3];

    private const READ_SYSTEM = <<<'TXT'
You read a teacher's class notes: photos or scanned pages of what was taught in a {subject} class for {exam}.

Copy out, as plain text, everything that was taught: headings, definitions, laws, formulas, worked examples with their numbers and steps, and any questions written on the pages. Keep the teacher's order.
Write mathematics in KaTeX-compatible LaTeX between single dollar signs, like $F = ma$. Describe a diagram in one line in square brackets, like [Diagram: a block on an incline at 30 degrees]. Leave out anything you cannot read rather than guess.

Reply with JSON only, in exactly this shape:
{"notes":"..."}
TXT;

    private const WRITE_SYSTEM = <<<'TXT'
You are an experienced Indian {subject} teacher. You write a DPP (daily practice problems) for your own students on what was just taught in class, for {exam}.

Question kinds:
- "single": exactly 4 options, exactly one right.
- "multiple": exactly 4 options, two or three right, never all four.
- "numerical": no options. "options" and "correct" are [] and "answer" is the answer as a plain number, in the unit the question asks for (say the unit in the question). Prefer answers that are integers or have at most two decimal places.

Rules for every question:
- It tests what the teacher's notes cover. When notes are given, stay inside them: the same ideas, formulas and kinds of problem, with new numbers and new situations. Never copy a worked example from the notes.
- When no notes are given, use the chapter and the topic.
- Distractors are plausible: each is the answer a student gets from a common mistake (wrong sign, a missed factor of 2, the wrong formula, a unit slip).
- Write all mathematics in KaTeX-compatible LaTeX between single dollar signs, like $v = u + at$ or $\frac{1}{2}mv^2$. Never use \href, \url, \input, \def or any macro definition.
- No figures and no tables: everything the student needs is in the words of the question.
- Choose numbers so the answer comes out clean. SI units.
- The solution is step by step and ends at exactly the keyed answer.
- Never use "all of the above" or "none of the above". Never mention any book, coaching institute or exam year.
- Every question is different from the others in the DPP and from the questions listed as already written.

Levels:
- easy: one concept, a direct formula.
- medium: two steps or two concepts.
- hard: several concepts, not obvious, still solvable in about 3 minutes.

Reply with JSON only, in exactly this shape:
{"questions":[{"kind":"single","level":"easy","question":"...","options":["...","...","...","..."],"correct":[1],"answer":null,"solution":"..."}]}
"correct" lists the 1-based numbers of the right options; "answer" is null except for a numerical question.
TXT;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dpp_drafts'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Why the AI cannot write a DPP here now, or null. */
    public static function whyNot(): ?string
    {
        if (!self::ready() || !TeacherTest::kindReady()) {
            return 'Writing a DPP with the AI needs the database update (migration 097).';
        }
        [$provider] = AiGenerator::generatorModel();
        if (Ai::apiKey($provider) === null) {
            return 'The AI is not set up on this site yet. Ask the office to add an AI key.';
        }
        return null;
    }

    public static function offered(): bool
    {
        return Features::on('dpp') && self::whyNot() === null;
    }

    /** Questions the AI has written for this teacher today. */
    public static function usedToday(int $tid): int
    {
        return AiClient::itemsToday('dpp:' . $tid);
    }

    public static function leftToday(int $tid): int
    {
        return max(0, self::PER_DAY - self::usedToday($tid));
    }

    // ---- making a draft ---------------------------------------------------------------

    /**
     * Start a draft from the teacher's form. $pictures are uploaded files
     * (each ['tmp_name', 'error', 'size']), pictures of the notes.
     *
     * @throws InvalidArgumentException with a message for the form
     */
    public static function start(int $tid, array $in, array $pictures = []): int
    {
        if (($why = self::whyNot()) !== null) {
            throw new InvalidArgumentException($why);
        }
        $chapterId = (int)($in['chapter_id'] ?? 0);
        $chapter = null;
        foreach (TeacherTest::chapters($tid) as $c) {
            if ((int)$c['id'] === $chapterId) {
                $chapter = $c;
            }
        }
        if (!$chapter) {
            throw new InvalidArgumentException('Choose a chapter of a subject you teach.');
        }
        $topicId = (int)($in['topic_id'] ?? 0);
        if ($topicId > 0 && (!Question::topicReady() || !Db::value('SELECT 1 FROM topics WHERE id = ? AND chapter_id = ?', [$topicId, $chapterId]))) {
            throw new InvalidArgumentException('Choose a topic of that chapter.');
        }
        $level = (string)($in['level'] ?? 'mix');
        if (!isset(self::LEVELS[$level])) {
            throw new InvalidArgumentException('Choose the level.');
        }
        $count = (int)($in['count'] ?? 0);
        if ($count < self::MIN_COUNT || $count > self::MAX_COUNT) {
            throw new InvalidArgumentException('A DPP written with the AI has ' . self::MIN_COUNT . ' to ' . self::MAX_COUNT . ' questions.');
        }
        $left = self::leftToday($tid);
        if ($count > $left) {
            throw new InvalidArgumentException($left > 0
                ? 'The AI can write ' . $left . ' more question' . ($left === 1 ? '' : 's') . ' for you today. Ask for fewer, or try again tomorrow.'
                : 'The AI has written its ' . self::PER_DAY . ' questions for you today. Try again tomorrow.');
        }
        $types = array_values(array_intersect(array_keys(self::TYPES), array_map('strval', (array)($in['types'] ?? []))));
        if (!$types) {
            throw new InvalidArgumentException('Tick at least one kind of question.');
        }
        $batchIds = array_values(array_unique(array_filter(array_map('intval', (array)($in['batch_ids'] ?? [])))));
        if (!$batchIds) {
            throw new InvalidArgumentException('Choose at least one of your batches.');
        }
        foreach ($batchIds as $b) {
            if (!Teacher::hasBatch($tid, $b)) {
                throw new InvalidArgumentException('Choose only batches you teach.');
            }
        }
        $notes = trim(str_replace("\r\n", "\n", (string)($in['notes'] ?? '')));
        if (mb_strlen($notes) > self::NOTES_MAX) {
            throw new InvalidArgumentException('What you write for the AI may be up to ' . number_format(self::NOTES_MAX) . ' characters.');
        }

        // Pictures of the notes: checked by their content, kept by our own names until read.
        $files = [];
        foreach ($pictures as $f) {
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
                throw new InvalidArgumentException('A picture of the notes did not arrive. Try again.');
            }
            $files[] = (string)$f['tmp_name'];
        }
        if (count($files) > self::MAX_PICTURES) {
            throw new InvalidArgumentException('Give at most ' . self::MAX_PICTURES . ' pages of notes.');
        }
        $token = 'dpp-' . $tid . '-' . bin2hex(random_bytes(6));
        $kept = [];
        try {
            foreach ($files as $tmp) {
                $kept[] = ImageExtractor::stageBytes($token, (string)file_get_contents($tmp), self::PICTURE_BYTES);
            }
        } catch (RuntimeException $e) {
            self::dropPictures($kept);
            throw new InvalidArgumentException(error_text($e));
        }

        return Db::insert('dpp_drafts', [
            'teacher_id' => $tid,
            'chapter_id' => $chapterId,
            'topic_id' => $topicId ?: null,
            'level' => $level,
            'want_count' => $count,
            'types' => implode(',', $types),
            'batch_ids' => implode(',', $batchIds),
            'notes' => $notes !== '' ? $notes : null,
            'pictures' => $kept ? json_encode($kept) : null,
            'stage' => $kept ? 'read' : 'write',
            'status' => 'writing',
        ]);
    }

    /** The teacher's own draft. */
    public static function find(int $tid, int $id): ?array
    {
        if (!self::ready() || $id <= 0) {
            return null;
        }
        $d = Db::one('SELECT d.*, c.name AS chapter_name, c.category, s.name AS subject_name, t.name AS topic_name
                        FROM dpp_drafts d JOIN chapters c ON c.id = d.chapter_id
                        LEFT JOIN subjects s ON s.id = c.subject_id
                        LEFT JOIN topics t ON t.id = d.topic_id
                       WHERE d.id = ?', [$id]);
        return $d && (int)$d['teacher_id'] === $tid ? $d : null;
    }

    private static function own(int $tid, int $id): array
    {
        $d = self::find($tid, $id);
        if (!$d) {
            throw new InvalidArgumentException('That draft is not yours.');
        }
        if ($d['status'] === 'used') {
            throw new InvalidArgumentException('This draft is already a DPP.');
        }
        return $d;
    }

    /** The teacher's drafts not yet made into a DPP, newest first. */
    public static function forTeacher(int $tid): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all("SELECT d.*, c.name AS chapter_name, t.name AS topic_name,
                               (SELECT COUNT(*) FROM dpp_draft_items i WHERE i.draft_id = d.id) AS written
                          FROM dpp_drafts d JOIN chapters c ON c.id = d.chapter_id LEFT JOIN topics t ON t.id = d.topic_id
                         WHERE d.teacher_id = ? AND d.status <> 'used' ORDER BY d.id DESC LIMIT 20", [$tid]);
    }

    public static function items(int $draftId): array
    {
        return Db::all('SELECT * FROM dpp_draft_items WHERE draft_id = ? ORDER BY pos, id', [$draftId]);
    }

    /** @return list<int> */
    public static function batchIds(array $d): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string)$d['batch_ids']))));
    }

    /** Where a draft stands, for the page and its script. */
    public static function progress(array $d): array
    {
        $items = self::items((int)$d['id']);
        $reviewed = count(array_filter($items, static fn($i) => $i['review_status'] !== 'waiting'));
        $label = match ($d['stage']) {
            'read' => 'Reading your notes',
            'write' => 'Writing questions (' . count($items) . ' of ' . (int)$d['want_count'] . ')',
            'review' => 'Checking each question (' . $reviewed . ' of ' . count($items) . ')',
            default => count($items) . ' questions ready',
        };
        $steps = 1 + (int)ceil((int)$d['want_count'] / self::PER_CALL) + (int)$d['want_count'];
        $doneSteps = match ($d['stage']) {
            'read' => 0,
            'write' => 1 + (int)floor(count($items) / self::PER_CALL),
            'review' => 1 + (int)ceil((int)$d['want_count'] / self::PER_CALL) + $reviewed,
            default => $steps,
        };
        return [
            'status' => (string)$d['status'],
            'stage' => (string)$d['stage'],
            'label' => $label,
            'written' => count($items),
            'want' => (int)$d['want_count'],
            'reviewed' => $reviewed,
            'percent' => $d['status'] === 'ready' ? 100 : min(99, (int)round(100 * $doneSteps / max(1, $steps))),
            'done' => $d['status'] === 'ready',
            'error' => $d['error_message'] !== null ? (string)$d['error_message'] : null,
        ];
    }

    // ---- the steps --------------------------------------------------------------------

    /**
     * One model call: read the notes, write the next few questions, or
     * check the next question. The browser calls it again until the draft
     * is ready.
     */
    public static function step(int $tid, int $id): array
    {
        $d = self::own($tid, $id);
        if ($d['status'] === 'ready') {
            return self::progress($d);
        }
        $lock = 'pn_dpp_' . $id;
        if (!(int)Db::value('SELECT GET_LOCK(?, 0)', [$lock])) {
            // Another tab is on this draft's step: nothing to do here.
            return self::progress($d);
        }
        try {
            $d = self::own($tid, $id);
            match ($d['stage']) {
                'read' => self::read($d),
                'write' => self::write($d),
                default => self::review($d),
            };
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        return self::progress(self::find($tid, $id) ?? $d);
    }

    /** What the prompts call the subject and the exam. @return array{0:string,1:string} */
    private static function context(array $d): array
    {
        return Ai::context(['chapter_id' => (int)$d['chapter_id'], 'subject' => (string)($d['subject_name'] ?? ''), 'category' => (string)($d['category'] ?? '')]);
    }

    private static function spent(array $d, array $res, array $more = []): void
    {
        Db::run('UPDATE dpp_drafts SET calls = calls + 1, input_tokens = input_tokens + ?, output_tokens = output_tokens + ? WHERE id = ?',
            [(int)$res['input_tokens'], (int)$res['output_tokens'], (int)$d['id']]);
        if ($more) {
            Db::update('dpp_drafts', $more, 'id = ?', [(int)$d['id']]);
        }
    }

    /** The pictures of the notes, read once into text and then deleted. */
    private static function read(array $d): void
    {
        $paths = json_decode((string)$d['pictures'], true) ?: [];
        $images = [];
        foreach ($paths as $p) {
            $file = self::picturePath((string)$p);
            if ($file !== null) {
                $info = @getimagesize($file);
                $images[] = ['mime' => (string)($info['mime'] ?? 'image/jpeg'), 'data' => (string)file_get_contents($file)];
            }
        }
        if (!$images) {
            Db::update('dpp_drafts', ['stage' => 'write', 'pictures' => null], 'id = ?', [(int)$d['id']]);
            return;
        }
        [$provider, $model] = AiGenerator::generatorModel();
        $res = AiClient::call($provider, $model, Ai::fill(self::READ_SYSTEM, ...self::context($d)),
            'Chapter: ' . $d['chapter_name'] . "\nThe " . count($images) . ' picture' . (count($images) === 1 ? ' is' : 's are') . ' attached, in page order.', [
            'json' => true, 'images' => $images, 'max_tokens' => 6000, 'timeout' => 90, 'who' => 'dpp:' . $provider,
        ]);
        if (!$res['ok'] && $res['json'] === null && $res['text'] === '') {
            // Nothing came back: the step is tried again by the next press.
            self::spent($d, $res, ['error_message' => mb_substr('The AI did not answer: ' . (string)$res['error'], 0, 255)]);
            return;
        }
        $read = is_array($res['json']) ? trim((string)($res['json']['notes'] ?? '')) : '';
        $read = mb_substr(normalize_latex(str_replace(['[[', ']]'], ['[ [', '] ]'], $read)), 0, 20000);
        $notes = trim((string)$d['notes'] . ($read !== '' ? "\n\nFrom the pages of notes:\n" . $read : ''));
        self::spent($d, $res, ['notes' => $notes !== '' ? $notes : null, 'stage' => 'write', 'pictures' => null, 'error_message' => null]);
        self::dropPictures($paths);
    }

    /** The kind and level of each question still to write, in order, for the whole DPP. */
    private static function slots(array $d, array $items): array
    {
        $want = (int)$d['want_count'];
        $types = array_values(array_intersect(array_keys(self::TYPES), explode(',', (string)$d['types'])));
        $types = $types ?: ['single'];
        // Kinds shared out evenly, the first kinds taking any extra.
        $kindTarget = [];
        foreach ($types as $i => $t) {
            $kindTarget[$t] = intdiv($want, count($types)) + ($i < $want % count($types) ? 1 : 0);
        }
        if ($d['level'] === 'mix') {
            $levelTarget = ['easy' => (int)round($want * self::MIX['easy']), 'hard' => (int)round($want * self::MIX['hard'])];
            $levelTarget['medium'] = max(0, $want - $levelTarget['easy'] - $levelTarget['hard']);
        } else {
            $levelTarget = [(string)$d['level'] => $want];
        }
        foreach ($items as $it) {
            if (isset($kindTarget[$it['question_type']])) {
                $kindTarget[$it['question_type']]--;
            }
            if (isset($levelTarget[$it['difficulty']])) {
                $levelTarget[$it['difficulty']]--;
            }
        }
        $kinds = [];
        foreach ($kindTarget as $t => $n) {
            for ($i = 0; $i < $n; $i++) {
                $kinds[] = $t;
            }
        }
        $levels = [];
        foreach (['easy', 'medium', 'hard'] as $l) {
            for ($i = 0; $i < ($levelTarget[$l] ?? 0); $i++) {
                $levels[] = $l;
            }
        }
        $left = max(0, $want - count($items));
        $out = [];
        for ($i = 0; $i < $left; $i++) {
            $out[] = [$kinds[$i] ?? $types[$i % count($types)], $levels[$i] ?? ($d['level'] === 'mix' ? 'medium' : (string)$d['level'])];
        }
        return $out;
    }

    /** A question's text, short, for the "already written" list. */
    private static function stem(string $text): string
    {
        $t = trim((string)preg_replace('/\s+/u', ' ', str_replace('$', '', RichText::plain($text))));
        return mb_strlen($t) > 160 ? mb_substr($t, 0, 157) . '...' : $t;
    }

    /** The writer's request: what to write, the notes, and what is already written. */
    private static function writePrompt(array $d, array $slots, array $avoid): string
    {
        $user = 'Chapter: ' . $d['chapter_name'] . "\n"
            . 'Topic: ' . ($d['topic_name'] ?? 'any topic of this chapter') . "\n"
            . 'Write exactly ' . count($slots) . ' new question' . (count($slots) === 1 ? '' : 's') . ", in this order of kind and level:\n";
        foreach ($slots as $i => [$kind, $level]) {
            $user .= ($i + 1) . '. ' . $kind . ', ' . $level . "\n";
        }
        if ($d['topic_name'] !== null) {
            $user .= 'Every question must be on the topic "' . $d['topic_name'] . '".' . "\n";
        }
        $notes = trim((string)$d['notes']);
        $user .= $notes !== ''
            ? "\nThe teacher's notes on what was taught:\n<<<\n" . $notes . "\n>>>\n"
            : "\nNo notes were given: write on the chapter and topic.\n";
        if ($avoid) {
            $user .= "\nAlready written (do not repeat these):\n";
            foreach ($avoid as $a) {
                $user .= '- ' . self::stem((string)$a) . "\n";
            }
        }
        return $user;
    }

    private static function writeSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'questions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'kind'     => ['type' => 'string'],
                            'level'    => ['type' => 'string'],
                            'question' => ['type' => 'string'],
                            'options'  => ['type' => 'array', 'items' => ['type' => 'string']],
                            'correct'  => ['type' => 'array', 'items' => ['type' => 'integer']],
                            'answer'   => ['anyOf' => [['type' => 'number'], ['type' => 'null']]],
                            'solution' => ['type' => 'string'],
                        ],
                        'required' => ['kind', 'level', 'question', 'options', 'correct', 'answer', 'solution'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['questions'],
            'additionalProperties' => false,
        ];
    }

    /**
     * Ask the writer for $slots questions. Returns the clean ones, each
     * [type, level, clean item]; null when the call itself failed.
     *
     * @return array{0:?array,1:array} the items and the call's result
     */
    private static function ask(array $d, array $slots, array $avoid): array
    {
        [$provider, $model] = AiGenerator::generatorModel();
        $res = AiClient::call($provider, $model, Ai::fill(self::WRITE_SYSTEM, ...self::context($d)), self::writePrompt($d, $slots, $avoid), [
            'json' => true, 'schema' => self::writeSchema(), 'max_tokens' => 1200 + 900 * count($slots),
            'timeout' => AiGenerator::genTimeout(), 'who' => 'dpp:' . $provider,
        ]);
        if (!$res['ok'] && $res['json'] === null && $res['text'] === '') {
            return [null, $res];
        }
        $out = [];
        $seen = array_flip(array_map(static fn($a) => question_fingerprint((string)$a), $avoid));
        $got = is_array($res['json']['questions'] ?? null) ? $res['json']['questions'] : [];
        foreach (array_slice($got, 0, count($slots)) as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            [$kind, $level] = $slots[$i];
            // The kind written, when it is one asked for in this DPP; else the slot's.
            $k = (string)($item['kind'] ?? '');
            $type = in_array($k, explode(',', (string)$d['types']), true) && isset(self::TYPES[$k]) ? $k : $kind;
            [$clean] = AiGenerator::validateItem($item, $type, AiGenerator::FIGURES_NONE);
            if ($clean === null) {
                continue;
            }
            $fp = question_fingerprint($clean['question']);
            if (isset($seen[$fp])) {
                continue;
            }
            $seen[$fp] = true;
            $l = (string)($item['level'] ?? '');
            $out[] = [$type, in_array($l, ['easy', 'medium', 'hard'], true) ? $l : $level, $clean];
        }
        return [$out, $res];
    }

    /** The row a clean item is kept as. */
    private static function itemRow(string $type, string $level, array $c): array
    {
        $numerical = $type === 'numerical';
        return [
            'question_type' => $type,
            'question' => $c['question'],
            'option1' => $numerical ? null : $c['options'][0],
            'option2' => $numerical ? null : $c['options'][1],
            'option3' => $numerical ? null : $c['options'][2],
            'option4' => $numerical ? null : $c['options'][3],
            'correct_options' => $numerical ? null : implode(',', $c['correct']),
            'numerical_answer' => $numerical ? $c['answer'] : null,
            'numerical_tolerance' => $numerical ? round(max(0.01, abs((float)$c['answer']) * 0.01), 4) : 0,
            'solution' => $c['solution'],
            'difficulty' => $level,
            'review_status' => 'waiting',
            'review_answer' => null,
            'review_note' => null,
        ];
    }

    private static function write(array $d): void
    {
        $id = (int)$d['id'];
        $items = self::items($id);
        $want = (int)$d['want_count'];
        // Enough calls for the questions asked, and a few more for the ones the checks threw away.
        $maxCalls = (int)ceil($want / self::PER_CALL) + 3 + ($d['notes'] !== null ? 1 : 0);
        if (count($items) >= $want || (int)$d['calls'] >= $maxCalls) {
            Db::update('dpp_drafts', ['stage' => 'review'] + (count($items) ? [] : ['error_message' => 'The AI could not write usable questions. Try again with other words or notes.']), 'id = ?', [$id]);
            return;
        }
        $slots = array_slice(self::slots($d, $items), 0, self::PER_CALL);
        [$out, $res] = self::ask($d, $slots, array_column($items, 'question'));
        if ($out === null) {
            self::spent($d, $res, ['error_message' => mb_substr('The AI did not answer: ' . (string)$res['error'], 0, 255)]);
            return;
        }
        $pos = (int)Db::value('SELECT COALESCE(MAX(pos), 0) FROM dpp_draft_items WHERE draft_id = ?', [$id]);
        foreach ($out as [$type, $level, $clean]) {
            Db::insert('dpp_draft_items', self::itemRow($type, $level, $clean) + ['draft_id' => $id, 'pos' => ++$pos]);
        }
        AiClient::countItems('dpp:' . (int)$d['teacher_id'], count($out));
        self::spent($d, $res, ['error_message' => null]);
        if (count($items) + count($out) >= $want) {
            Db::update('dpp_drafts', ['stage' => 'review'], 'id = ?', [$id]);
        }
    }

    /** The reviewer solves the next question without its key. */
    private static function review(array $d): void
    {
        $id = (int)$d['id'];
        $item = Db::one("SELECT * FROM dpp_draft_items WHERE draft_id = ? AND review_status = 'waiting' ORDER BY pos, id LIMIT 1", [$id]);
        if (!$item) {
            Db::update('dpp_drafts', ['status' => 'ready', 'stage' => 'done'], 'id = ?', [$id]);
            return;
        }
        $c = self::check($d, $item);
        Db::run('UPDATE dpp_drafts SET calls = calls + 1, input_tokens = input_tokens + ?, output_tokens = output_tokens + ? WHERE id = ?', [$c['in'], $c['out'], $id]);
        Db::update('dpp_draft_items', [
            'review_status' => $c['review_status'], 'review_answer' => $c['review_answer'], 'review_note' => $c['review_note'],
        ], 'id = ?', [(int)$item['id']]);
    }

    /**
     * The second model solves one question without its key (one call):
     * 'agree', 'check' (another answer or a problem, with its words) or
     * 'error' (it could not). Shared with a student's own DPP (lib/OwnDpp.php).
     *
     * @param array $d a draft's keys: chapter_id, chapter_name, subject_name, category, topic_name
     * @param array $row a question as itemRow() keeps it
     * @return array{review_status:string, review_answer:?string, review_note:?string, in:int, out:int}
     */
    public static function check(array $d, array $row): array
    {
        $q = $row + ['chapter_id' => (int)$d['chapter_id'], 'subject' => (string)($d['subject_name'] ?? ''), 'category' => (string)($d['category'] ?? ''),
            'image' => null, 'options_in_figure' => 0];
        $j = AiGenerator::judge($q, (string)$d['chapter_name'], null, null, 'dpp-review', ($d['topic_name'] ?? null) !== null ? (string)$d['topic_name'] : null);
        if ($j['status'] === 'error') {
            // A reviewer that failed leaves the question to a person, said plainly.
            return ['review_status' => 'error', 'review_answer' => null, 'review_note' => 'The second AI could not check this one. Read it yourself.',
                'in' => (int)$j['in'], 'out' => (int)$j['out']];
        }
        $blocking = array_values(array_filter($j['issues'], static fn($i) => !in_array($i['type'], ['latex', 'language'], true)));
        $note = $blocking ? implode(' ', array_map(static fn($i) => rtrim((string)$i['detail'], '.') . '.', array_slice($blocking, 0, 3))) : null;
        return [
            'review_status' => $j['agrees'] === true && !$blocking ? 'agree' : 'check',
            'review_answer' => $j['answer'] !== null ? mb_substr((string)$j['answer'], 0, 40) : null,
            'review_note' => $note !== null ? mb_substr($note, 0, 600) : null,
            'in' => (int)$j['in'], 'out' => (int)$j['out'],
        ];
    }

    /**
     * The next few questions of a DPP described by $d (a draft's keys:
     * chapter_id, chapter_name, subject_name, category, topic_name, level,
     * want_count, types, notes), given the ones kept so far (itemRow shape)
     * and the texts not to repeat. One model call. For a student's own DPP
     * (lib/OwnDpp.php), which keeps its draft in the session.
     *
     * @return array{0: ?list<array>, 1: array} the new rows, or null when the AI did not answer; and the call's result
     */
    public static function writeNext(array $d, array $kept, array $avoid): array
    {
        $slots = array_slice(self::slots($d, $kept), 0, self::PER_CALL);
        if (!$slots) {
            return [[], ['input_tokens' => 0, 'output_tokens' => 0, 'error' => '']];
        }
        [$out, $res] = self::ask($d, $slots, $avoid);
        if ($out === null) {
            return [null, $res];
        }
        return [array_map(static fn($o) => self::itemRow($o[0], $o[1], $o[2]), $out), $res];
    }

    // ---- the teacher's changes --------------------------------------------------------

    private static function item(array $d, int $itemId): array
    {
        $it = Db::one('SELECT * FROM dpp_draft_items WHERE id = ? AND draft_id = ?', [$itemId, (int)$d['id']]);
        if (!$it) {
            throw new InvalidArgumentException('That question is not in this draft.');
        }
        return $it;
    }

    /** The teacher's own change to a question: their words, their key. */
    public static function editItem(int $tid, int $id, int $itemId, array $in): void
    {
        $d = self::own($tid, $id);
        $it = self::item($d, $itemId);
        $type = (string)$it['question_type'];
        $question = normalize_latex(trim((string)($in['question'] ?? '')));
        if ($question === '' || mb_strlen($question) > 6000) {
            throw new InvalidArgumentException('Write the question (up to 6,000 characters).');
        }
        $row = ['question' => $question, 'solution' => mb_substr(normalize_latex(trim((string)($in['solution'] ?? ''))), 0, 6000) ?: null,
            'difficulty' => in_array($in['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? (string)$in['difficulty'] : (string)$it['difficulty'], 'edited' => 1];
        if ($type === 'numerical') {
            $ans = trim((string)($in['numerical_answer'] ?? ''));
            if ($ans === '' || !is_numeric($ans) || !is_finite((float)$ans)) {
                throw new InvalidArgumentException('Give the numerical answer as a number.');
            }
            $row['numerical_answer'] = (float)$ans;
        } else {
            for ($i = 1; $i <= 4; $i++) {
                $o = normalize_latex(trim((string)($in['option' . $i] ?? '')));
                if ($o === '') {
                    throw new InvalidArgumentException('Write all four options.');
                }
                $row['option' . $i] = mb_substr($o, 0, 2000);
            }
            $ticks = array_values(array_unique(array_filter(array_map('intval', (array)($in['correct_options'] ?? [])), static fn(int $n): bool => $n >= 1 && $n <= 4)));
            sort($ticks);
            if ($type === 'single' && count($ticks) !== 1) {
                throw new InvalidArgumentException('Tick the one correct option.');
            }
            if ($type === 'multiple' && !$ticks) {
                throw new InvalidArgumentException('Tick every correct option.');
            }
            $row['correct_options'] = implode(',', $ticks);
        }
        Db::update('dpp_draft_items', $row, 'id = ?', [$itemId]);
    }

    public static function removeItem(int $tid, int $id, int $itemId): void
    {
        $d = self::own($tid, $id);
        self::item($d, $itemId);
        Db::run('DELETE FROM dpp_draft_items WHERE id = ? AND draft_id = ?', [$itemId, $id]);
    }

    /**
     * A new question in place of one: the same kind and level, written now
     * (one call), then checked again by the next step.
     */
    public static function replaceItem(int $tid, int $id, int $itemId): void
    {
        $d = self::own($tid, $id);
        $it = self::item($d, $itemId);
        if (self::leftToday($tid) < 1) {
            throw new InvalidArgumentException('The AI has written its ' . self::PER_DAY . ' questions for you today. Try again tomorrow.');
        }
        $avoid = array_column(self::items($id), 'question');
        [$out, $res] = self::ask($d, [[(string)$it['question_type'], (string)$it['difficulty']]], $avoid);
        self::spent($d, $res);
        if (!$out) {
            throw new InvalidArgumentException($out === null ? 'The AI did not answer. Try again in a moment.' : 'The AI\'s new question did not pass the checks. Try again.');
        }
        [$type, $level, $clean] = $out[0];
        Db::update('dpp_draft_items', self::itemRow($type, $level, $clean) + ['edited' => 0], 'id = ?', [$itemId]);
        AiClient::countItems('dpp:' . $tid, 1);
        // The new question is checked by the next step.
        Db::update('dpp_drafts', ['status' => 'writing', 'stage' => 'review'], 'id = ?', [$id]);
    }

    /**
     * Keep the questions: each goes to the teacher's own pool (source 'ai'),
     * and a DPP is made from them as a draft for the batches chosen. The
     * teacher sets its times and sends it on teacher/dpp_paper.php.
     *
     * @return int the DPP's id
     */
    public static function confirm(int $tid, int $id, string $title): int
    {
        $d = self::own($tid, $id);
        if ($d['status'] !== 'ready') {
            throw new InvalidArgumentException('Wait until every question is written and checked.');
        }
        $items = self::items($id);
        if (!$items) {
            throw new InvalidArgumentException('Every question was removed. Write some again, or delete this draft.');
        }
        $title = trim((string)preg_replace('/\s+/u', ' ', $title));
        if ($title === '') {
            $title = 'DPP: ' . ($d['topic_name'] ?? $d['chapter_name']) . ' (' . date('j M') . ')';
        }
        $batchIds = array_values(array_filter(self::batchIds($d), static fn($b) => Teacher::hasBatch($tid, $b)));
        if (!$batchIds) {
            throw new InvalidArgumentException('You no longer teach the batches chosen. Delete this draft and start again.');
        }
        // Claimed once, so a second press makes no second DPP.
        if (!Db::run("UPDATE dpp_drafts SET status = 'used' WHERE id = ? AND status = 'ready'", [$id])->rowCount()) {
            throw new InvalidArgumentException('This draft is already a DPP.');
        }
        $testId = null;
        try {
            // The DPP first (TeacherTest::save() keeps its own transaction), then its questions.
            $form = TeacherTest::blank('dpp');
            $form['title'] = mb_substr($title, 0, 160);
            $form['batch_ids'] = $batchIds;
            $testId = TeacherTest::save($tid, $form);
        } catch (Throwable $e) {
            Db::run("UPDATE dpp_drafts SET status = 'ready' WHERE id = ?", [$id]);
            throw $e;
        }
        Db::begin();
        try {
            $poolIds = [];
            foreach ($items as $it) {
                $in = [
                    'question_type' => $it['question_type'], 'chapter_id' => (int)$d['chapter_id'], 'question' => $it['question'],
                    'solution' => $it['solution'], 'difficulty' => $it['difficulty'],
                    'option1' => $it['option1'], 'option2' => $it['option2'], 'option3' => $it['option3'], 'option4' => $it['option4'],
                    'correct_options' => parse_options((string)$it['correct_options']),
                    'numerical_answer' => $it['numerical_answer'] !== null ? rtrim(rtrim((string)$it['numerical_answer'], '0'), '.') : '',
                    'numerical_tolerance' => $it['question_type'] === 'numerical' ? rtrim(rtrim((string)$it['numerical_tolerance'], '0'), '.') : '',
                ];
                $poolIds[] = TeacherTest::poolFromAi($tid, $in);
            }
            TeacherTest::addPool($tid, $testId, $poolIds);
            Db::update('dpp_drafts', ['test_id' => $testId], 'id = ?', [$id]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            // Nothing half made: the empty DPP goes, the draft waits again.
            try {
                TeacherTest::cancel($tid, $testId);
            } catch (Throwable) {
            }
            Db::run("UPDATE dpp_drafts SET status = 'ready' WHERE id = ?", [$id]);
            throw $e;
        }
        return $testId;
    }

    public static function delete(int $tid, int $id): void
    {
        $d = self::find($tid, $id);
        if (!$d) {
            throw new InvalidArgumentException('That draft is not yours.');
        }
        self::dropPictures(json_decode((string)$d['pictures'], true) ?: []);
        Db::run('DELETE FROM dpp_drafts WHERE id = ?', [$id]);
    }

    /** Drafts older than KEEP_DAYS, made into a DPP or not, with any picture still kept. */
    public static function purgeOld(): int
    {
        if (!self::ready()) {
            return 0;
        }
        $old = Db::all('SELECT id, pictures FROM dpp_drafts WHERE updated_at < NOW() - INTERVAL ' . self::KEEP_DAYS . ' DAY');
        foreach ($old as $d) {
            self::dropPictures(json_decode((string)$d['pictures'], true) ?: []);
            Db::run('DELETE FROM dpp_drafts WHERE id = ?', [(int)$d['id']]);
        }
        return count($old);
    }

    /** The file of a staged picture, only inside uploads/temp. */
    private static function picturePath(string $rel): ?string
    {
        if (!str_starts_with($rel, 'uploads/temp/dpp-') || str_contains($rel, '..')) {
            return null;
        }
        $file = APP_ROOT . '/' . $rel;
        return is_file($file) ? $file : null;
    }

    private static function dropPictures(array $paths): void
    {
        $dirs = [];
        foreach ($paths as $p) {
            $file = self::picturePath((string)$p);
            if ($file !== null) {
                @unlink($file);
                $dirs[dirname($file)] = true;
            }
        }
        foreach (array_keys($dirs) as $dir) {
            @rmdir($dir);
        }
    }
}
