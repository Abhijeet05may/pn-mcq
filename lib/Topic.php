<?php

/**
 * Topics inside a chapter: what the question generator writes about.
 *
 * Kept by staff on qbank/topics.php. The AI may suggest a list for a
 * chapter, but the suggestion only fills the form; nothing is stored
 * until a person presses Save.
 */

declare(strict_types=1);

final class Topic
{
    public const MAX_NAME = 160;

    /** @return array<int,array> a chapter's topics, in order */
    public static function forChapter(int $chapterId): array
    {
        return Db::all('SELECT * FROM topics WHERE chapter_id = ? ORDER BY sort_order, name', [$chapterId]);
    }

    /** @return array<int,array<int,array{id:int,name:string}>> chapter id => its topics, for every chapter */
    public static function byChapter(): array
    {
        $out = [];
        foreach (Db::all('SELECT id, chapter_id, name FROM topics ORDER BY chapter_id, sort_order, name') as $t) {
            $out[(int)$t['chapter_id']][] = ['id' => (int)$t['id'], 'name' => (string)$t['name']];
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT t.*, c.name AS chapter_name FROM topics t JOIN chapters c ON c.id = t.chapter_id WHERE t.id = ?', [$id]);
    }

    /** One topic name, tidied; empty when there is nothing usable. */
    public static function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags($name)));
        // Pasted or suggested lists come numbered or bulleted: "2. ", "3) ", "- ".
        $name = preg_replace('/^(?:\d{1,2}[.)]|[-–•*·])\s*/u', '', $name);
        $name = trim($name, " \t-–•*·.,;");
        return mb_substr($name, 0, self::MAX_NAME);
    }

    /**
     * Add the names not already in the chapter, in the order given, after
     * the existing ones. One name per line is what the form sends.
     *
     * @return int how many were added
     */
    public static function addMany(int $chapterId, array $names): int
    {
        if (!Db::value('SELECT 1 FROM chapters WHERE id = ?', [$chapterId])) {
            throw new RuntimeException('That chapter no longer exists.');
        }
        $have = array_map('mb_strtolower', array_column(self::forChapter($chapterId), 'name'));
        $order = (int)Db::value('SELECT COALESCE(MAX(sort_order), 0) FROM topics WHERE chapter_id = ?', [$chapterId]);
        $added = 0;
        foreach ($names as $n) {
            $n = self::cleanName((string)$n);
            if ($n === '' || in_array(mb_strtolower($n), $have, true)) {
                continue;
            }
            Db::insert('topics', ['chapter_id' => $chapterId, 'name' => $n, 'sort_order' => ++$order]);
            $have[] = mb_strtolower($n);
            $added++;
        }
        return $added;
    }

    public static function rename(int $id, string $name): void
    {
        $t = self::find($id);
        $name = self::cleanName($name);
        if (!$t || $name === '') {
            throw new RuntimeException('Give the topic a name.');
        }
        if (Db::value('SELECT 1 FROM topics WHERE chapter_id = ? AND name = ? AND id <> ?', [(int)$t['chapter_id'], $name, $id])) {
            throw new RuntimeException('That chapter already has a topic with this name.');
        }
        Db::update('topics', ['name' => $name], 'id = ?', [$id]);
    }

    public static function move(int $id, int $sortOrder): void
    {
        Db::update('topics', ['sort_order' => $sortOrder], 'id = ?', [$id]);
    }

    /** Drafts and questions written for it keep their text; they just lose the topic label. */
    public static function delete(int $id): void
    {
        if (Question::topicReady()) {
            Db::run('UPDATE questions SET topic_id = NULL WHERE topic_id = ?', [$id]);
            Db::run('UPDATE questions_trash SET topic_id = NULL WHERE topic_id = ?', [$id]);
        }
        Db::run('DELETE FROM topics WHERE id = ?', [$id]);
    }

    /** Questions of the bank on each of a chapter's topics, and with none: topic id (0 for none) => count. */
    public static function questionCounts(int $chapterId): array
    {
        if (!Question::topicReady()) {
            return [];
        }
        return array_map('intval', array_column(Db::all('SELECT COALESCE(q.topic_id, 0) AS t, COUNT(*) AS n FROM questions q
                                                          WHERE q.chapter_id = ? AND ' . Question::bankSql('q') . ' GROUP BY COALESCE(q.topic_id, 0)', [$chapterId]), 'n', 't'));
    }

    /** Questions sent to the AI at once to be sorted into topics. */
    public const SORT_BATCH = 20;

    private const SORT_SYSTEM = <<<'TXT'
You sort questions into the topics of a {subject} chapter, for teachers preparing students for {exam}.
You get the chapter's topics, each with its number, and some questions, each with its number. For each question choose the one topic it mainly tests. If none fits, give null.
Reply with JSON only: {"q":[{"id":<question number>,"topic":<topic number or null>}]}
TXT;

    /**
     * The topic the AI would put each question on, from the chapter's own
     * topics. Staff tool: the choice fills the tagging page for a person to
     * check, never straight into the bank. Unknown questions and topics in
     * the answer are dropped.
     *
     * @param int[] $questionIds questions of the chapter, at most SORT_BATCH
     * @return array<int, int|null> question id => topic id (null: none fits)
     * @throws RuntimeException with a message safe to show
     */
    public static function sortQuestions(int $chapterId, array $questionIds): array
    {
        $topics = self::forChapter($chapterId);
        if (!$topics) {
            throw new RuntimeException('This chapter has no topics yet. Add them under Topics first.');
        }
        $ids = array_slice(array_values(array_unique(array_map('intval', $questionIds))), 0, self::SORT_BATCH);
        if (!$ids) {
            return [];
        }
        $qs = Db::all('SELECT id, question, solution FROM questions WHERE chapter_id = ? AND id IN (' . implode(',', $ids) . ')', [$chapterId]);
        if (!$qs) {
            return [];
        }
        $ch = Db::one('SELECT c.name, c.category, s.name AS subject FROM chapters c LEFT JOIN subjects s ON s.id = c.subject_id WHERE c.id = ?', [$chapterId]);
        [$provider, $model] = AiGenerator::generatorModel();
        if (Ai::apiKey($provider) === null) {
            throw new RuntimeException('There is no API key for ' . Ai::PROVIDERS[$provider]['label'] . '. The super admin adds it under AI helpers.');
        }
        [$subject, $exams] = Ai::context(['chapter_id' => $chapterId] + $ch);
        $user = 'Chapter: ' . $ch['name'] . "\nTopics:\n";
        foreach ($topics as $t) {
            $user .= 'T' . (int)$t['id'] . ': ' . $t['name'] . "\n";
        }
        $user .= "\nQuestions:\n";
        foreach ($qs as $q) {
            $text = mb_substr(trim((string)preg_replace('/\s+/u', ' ', RichText::plain((string)$q['question']))), 0, 600);
            $user .= 'Q' . (int)$q['id'] . ': ' . $text . "\n";
        }
        $user .= "\nUse the numbers without the letters T and Q.";
        $res = AiClient::call($provider, $model, Ai::fill(self::SORT_SYSTEM, $subject, $exams), $user, [
            'json' => true, 'max_tokens' => 1500, 'timeout' => 60, 'who' => 'topics:' . $provider,
        ]);
        if (!$res['ok'] || !is_array($res['json']['q'] ?? null)) {
            throw new RuntimeException('The AI did not sort the questions (' . ($res['error'] ?? 'no list in its answer') . '). Try again, or choose the topics by hand.');
        }
        $known = array_map('intval', array_column($topics, 'id'));
        $asked = array_map('intval', array_column($qs, 'id'));
        $out = [];
        foreach ($res['json']['q'] as $row) {
            $qid = (int)preg_replace('/\D/', '', (string)($row['id'] ?? ''));
            if (!in_array($qid, $asked, true)) {
                continue;
            }
            $tid = ($row['topic'] ?? null) === null ? null : (int)preg_replace('/\D/', '', (string)$row['topic']);
            $out[$qid] = $tid !== null && in_array($tid, $known, true) ? $tid : null;
        }
        return $out;
    }

    private const SUGGEST_SYSTEM = <<<'TXT'
You list the topics a {subject} chapter is taught in, for teachers writing questions for {exam}.
Give 6 to 15 topics in the order a teacher would teach them. Each is a short name of 2 to 6 words, such as "Projectile motion" or "Kirchhoff's laws". No numbering, no explanations, no sub-points.
Leave out topics that are already listed.
Reply with JSON only: {"topics":["...","..."]}
TXT;

    /**
     * Topic names the AI suggests for a chapter. Staff tool: the names go
     * into the form for a person to edit, never straight into the table.
     *
     * @return string[]
     * @throws RuntimeException with a message safe to show
     */
    public static function suggest(int $chapterId): array
    {
        $ch = Db::one('SELECT c.name, c.category, s.name AS subject FROM chapters c LEFT JOIN subjects s ON s.id = c.subject_id WHERE c.id = ?', [$chapterId]);
        if (!$ch) {
            throw new RuntimeException('That chapter no longer exists.');
        }
        [$provider, $model] = AiGenerator::generatorModel();
        if (Ai::apiKey($provider) === null) {
            throw new RuntimeException('There is no API key for ' . Ai::PROVIDERS[$provider]['label'] . '. The super admin adds it under AI helpers.');
        }
        $have = array_column(self::forChapter($chapterId), 'name');
        [$subject, $exams] = Ai::context(['chapter_id' => $chapterId] + $ch);
        $user = 'Subject: ' . ($subject ?: 'not given') . "\nExam: " . $ch['category'] . "\nChapter: " . $ch['name'] . "\n"
              . ($have ? "Already listed:\n- " . implode("\n- ", $have) . "\n" : '');
        $res = AiClient::call($provider, $model, Ai::fill(self::SUGGEST_SYSTEM, $subject, $exams), $user, [
            'json' => true, 'max_tokens' => 800, 'timeout' => 45, 'who' => 'topics:' . $provider,
        ]);
        if (!$res['ok'] || !is_array($res['json']['topics'] ?? null)) {
            throw new RuntimeException('The AI did not suggest topics (' . ($res['error'] ?? 'no list in its answer') . '). Try again, or type them in.');
        }
        $lower = array_map('mb_strtolower', $have);
        $out = [];
        foreach ($res['json']['topics'] as $t) {
            $n = is_string($t) ? self::cleanName($t) : '';
            if ($n !== '' && !in_array(mb_strtolower($n), $lower, true)) {
                $out[] = $n;
                $lower[] = mb_strtolower($n);
            }
        }
        return array_slice($out, 0, 20);
    }
}
