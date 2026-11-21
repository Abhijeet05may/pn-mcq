<?php

/**
 * Publishing a chapter so that live follows the publishing machine:
 * new questions are added, changed ones updated in place, and ones no
 * longer in the chapter here are hidden there.
 *
 * Both ends run this code. The publishing machine works out each
 * question's hash and its earlier fingerprints; the live receiver
 * (sync/) finds the row each one matches. One copy of both rules, so
 * the two ends cannot drift.
 *
 * Live keeps the question's id when it is updated, so every paper a
 * student sat keeps pointing at it. What is on the publishing machine
 * wins: a change made on live itself is kept in that question's History
 * and replaced.
 */

declare(strict_types=1);

final class PublishSync
{
    /**
     * The exchange this code speaks. A live site that answers with an
     * older one (or none) stores copies instead of updating, so the
     * publishing machine refuses to send until live is updated.
     */
    public const PROTOCOL = 2;

    /** Columns that change what a student or a teacher sees. */
    private const CONTENT = ['question_type', 'question', 'option1', 'option2', 'option3', 'option4', 'option5', 'option6',
        'options_in_figure', 'correct_options', 'numerical_answer', 'numerical_tolerance', 'difficulty', 'is_active', 'solution'];

    public const IMAGES = ['image', 'solution_image', 'option1_image', 'option2_image', 'option3_image',
        'option4_image', 'option5_image', 'option6_image'];

    // ---- the publishing machine ------------------------------------------

    /**
     * What the question looks like, as one hash: its text, options, key,
     * level, visibility and the contents of every picture (by file, so a
     * picture replaced under the same name still counts as a change).
     */
    public static function hash(array $q): string
    {
        $parts = [];
        foreach (self::CONTENT as $f) {
            $v = $q[$f] ?? null;
            $parts[$f] = in_array($f, ['numerical_answer', 'numerical_tolerance'], true) && $v !== null && $v !== ''
                ? (string)(float)$v : (string)$v;
        }
        foreach (self::IMAGES as $f) {
            $parts[$f] = self::fileHash((string)($q[$f] ?? ''));
        }
        foreach (array_merge(RichText::images((string)$q['question']), RichText::images((string)($q['solution'] ?? ''))) as $m) {
            $parts['markers'][] = self::fileHash($m['path']) . '|' . (string)($m['w'] ?? '');
        }
        // The topic (migration 061) counts only when there is one, so a
        // question with none hashes as it always did and is not sent again.
        $topic = self::topicName($q);
        if ($topic !== '') {
            $parts['topic'] = $topic;
        }
        return sha1(json_encode($parts, JSON_UNESCAPED_UNICODE));
    }

    /** The question's topic by name ('' for none): ids differ between this machine and live. */
    public static function topicName(array $q): string
    {
        if (array_key_exists('topic_name', $q)) {
            return (string)$q['topic_name'];
        }
        if (empty($q['topic_id']) || !Question::topicReady()) {
            return '';
        }
        return (string)(Db::value('SELECT name FROM topics WHERE id = ?', [(int)$q['topic_id']]) ?? '');
    }

    /**
     * On live: the topic of this chapter with the name the publishing machine
     * sent, made if it is not there yet; null for no topic.
     */
    public static function topicFor(int $chapterId, string $name): ?int
    {
        $name = Topic::cleanName($name);
        if ($name === '' || !Question::topicReady()) {
            return null;
        }
        $id = Db::value('SELECT id FROM topics WHERE chapter_id = ? AND name = ?', [$chapterId, $name]);
        if (!$id) {
            Topic::addMany($chapterId, [$name]);
            $id = Db::value('SELECT id FROM topics WHERE chapter_id = ? AND name = ?', [$chapterId, $name]);
        }
        return $id ? (int)$id : null;
    }

    private static function fileHash(string $rel): string
    {
        if ($rel === '') {
            return '';
        }
        $path = APP_ROOT . '/' . ltrim(preg_replace('#^(\.\./)+#', '', $rel), '/');
        return is_file($path) ? (string)sha1_file($path) : 'missing:' . $rel;
    }

    /**
     * Fingerprints the question had before its text was last edited,
     * from its History. A chapter published before this exchange existed
     * has no origin on live; these let an edited question still find the
     * row it was published as, instead of arriving as a second copy.
     *
     * @return string[]
     */
    public static function pastFingerprints(int $id, string $now): array
    {
        $out = [];
        foreach (Db::all('SELECT snapshot FROM question_revisions WHERE question_id = ?', [$id]) as $r) {
            $snap = json_decode((string)$r['snapshot'], true);
            if (is_array($snap) && !empty($snap['question'])) {
                $out[question_fingerprint((string)$snap['question'])] = true;
            }
        }
        unset($out[$now]);
        return array_keys($out);
    }

    /**
     * What the publishing machine sends about each question, before any
     * content. Earlier fingerprints for the lot come from one query.
     *
     * @return array<int,array{id:int,hash:string,fp:string,past:string[]}>
     */
    public static function describeAll(array $questions): array
    {
        $past = [];
        $ids = array_map(static fn(array $q): int => (int)$q['id'], $questions);
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Db::all("SELECT question_id, snapshot FROM question_revisions WHERE question_id IN ($in)", $chunk) as $r) {
                $snap = json_decode((string)$r['snapshot'], true);
                if (is_array($snap) && !empty($snap['question'])) {
                    $past[(int)$r['question_id']][question_fingerprint((string)$snap['question'])] = true;
                }
            }
        }
        $out = [];
        foreach ($questions as $q) {
            $mine = $past[(int)$q['id']] ?? [];
            unset($mine[(string)$q['fingerprint']]);
            $out[] = ['id' => (int)$q['id'], 'hash' => self::hash($q), 'fp' => (string)$q['fingerprint'], 'past' => array_keys($mine)];
        }
        return $out;
    }

    // ---- the live receiver -------------------------------------------------

    /**
     * The live row a sent question belongs to, and what to do with it:
     *   ['new', null]          not here yet
     *   ['same', $row]         here and unchanged
     *   ['changed', $row]      here, to be updated
     *   ['duplicate', null]    another question with the same text already
     *                          stands for it in this chapter (live keeps one)
     *
     * By origin first. Failing that, a row published before origins
     * existed, by its present or an earlier fingerprint.
     *
     * @param array{id:int,hash:string,fp:string,past:string[]} $item
     */
    public static function match(int $chapterId, array $item): array
    {
        $row = Db::one('SELECT id, origin_hash FROM questions WHERE origin_id = ?', [(int)$item['id']]);
        if ($row) {
            return [$row['origin_hash'] === $item['hash'] ? 'same' : 'changed', $row];
        }
        $fps = array_values(array_unique(array_filter(array_merge([(string)$item['fp']], (array)($item['past'] ?? [])), 'is_string')));
        if ($fps !== [] && $chapterId > 0) {
            $in = implode(',', array_fill(0, count($fps), '?'));
            $old = Db::one("SELECT id, origin_hash FROM questions WHERE chapter_id = ? AND origin_id IS NULL AND fingerprint IN ($in)
                             ORDER BY fingerprint = ? DESC, id LIMIT 1", array_merge([$chapterId], $fps, [(string)$item['fp']]));
            if ($old) {
                return ['changed', $old];
            }
            if (Db::value('SELECT 1 FROM questions WHERE chapter_id = ? AND fingerprint = ?', [$chapterId, (string)$item['fp']])) {
                return ['duplicate', null];
            }
        }
        return ['new', null];
    }

    /**
     * Hide published questions that are no longer in this chapter on the
     * publishing machine (deleted there, or moved). Never deleted: a paper
     * may have used them. Their hash is cleared, so if one comes back it is
     * sent again and shown again. Questions made on live are not touched.
     *
     * @param int[] $present every question id the chapter has there now
     * @return int how many were hidden
     */
    public static function hideMissing(int $chapterId, array $present, bool $dryRun = false): int
    {
        $rows = Db::all('SELECT id, origin_id FROM questions WHERE chapter_id = ? AND origin_id IS NOT NULL AND is_active = 1', [$chapterId]);
        $keep = array_flip(array_map('intval', $present));
        $n = 0;
        foreach ($rows as $r) {
            if (isset($keep[(int)$r['origin_id']])) {
                continue;
            }
            $n++;
            if (!$dryRun) {
                Question::snapshot((int)$r['id'], 'hidden: removed on the publishing machine');
                Db::update('questions', ['is_active' => 0, 'origin_hash' => null], 'id = ?', [(int)$r['id']]);
            }
        }
        return $n;
    }
}
