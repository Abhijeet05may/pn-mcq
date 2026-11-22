<?php

/**
 * An import that came in hidden to be looked through, then shown in one go.
 *
 * `questions.batch_id` says which import a question came from. Which
 * imports still wait is in `import_batches.notes`, written and read only
 * here: "Waiting for a check." and, after it, the questions that must stay
 * hidden when the rest are shown, because a figure of theirs is missing.
 */

declare(strict_types=1);

final class ImportBatch
{
    private const WAITING = 'Waiting for a check.';
    private const HELD = ' Kept hidden, a figure is missing: ';

    /** @param int[] $lostIds questions saved without a figure they need */
    public static function closingNote(bool $waits, array $lostIds, int $failed): string
    {
        $failedText = $failed > 0 ? "$failed question(s) failed validation and were left out." : '';
        if (!$waits) {
            return $failedText !== '' ? $failedText : 'Completed.';
        }
        $note = self::WAITING;
        if ($lostIds) {
            $note .= self::HELD . implode(',', array_map('intval', $lostIds)) . '.';
        }
        return trim($note . ' ' . $failedText);
    }

    /**
     * The imports still waiting, newest first.
     *
     * @return array<int,array{id:int,filename:string,chapter_id:int,chapter_name:string,created_at:string,ready:int,held:int}>
     */
    public static function waiting(int $chapterId = 0, int $batchId = 0): array
    {
        $where = 'b.notes LIKE ?';
        $params = [self::WAITING . '%'];
        if ($batchId > 0) {
            $where .= ' AND b.id = ?';
            $params[] = $batchId;
        } elseif ($chapterId > 0) {
            $where .= ' AND b.chapter_id = ?';
            $params[] = $chapterId;
        }
        $out = [];
        foreach (Db::all("SELECT b.*, c.name AS chapter_name FROM import_batches b
                            LEFT JOIN chapters c ON c.id = b.chapter_id
                           WHERE $where ORDER BY b.id DESC LIMIT 20", $params) as $b) {
            [$ready, $held] = self::split($b);
            if (!$ready) {
                continue; // each was shown or binned by hand
            }
            $out[] = ['id' => (int)$b['id'], 'filename' => (string)$b['filename'], 'chapter_id' => (int)$b['chapter_id'],
                'chapter_name' => (string)($b['chapter_name'] ?? ''), 'created_at' => (string)$b['created_at'],
                'ready' => count($ready), 'held' => count($held)];
            if (count($out) >= 5) {
                break;
            }
        }
        return $out;
    }

    /**
     * The import's hidden questions: those that may be shown, and those held
     * back (a figure missing, or sent back by whoever checked it).
     *
     * @return array{0:int[],1:int[]}
     */
    private static function split(array $batch): array
    {
        $lost = preg_match('/' . preg_quote(self::HELD, '/') . '([\d,]+)\./', (string)$batch['notes'], $m)
            ? array_map('intval', explode(',', $m[1])) : [];
        $note = Question::verifyReady() ? 'verify_note' : 'NULL AS verify_note';
        $ready = $held = [];
        foreach (Db::all("SELECT id, $note FROM questions WHERE batch_id = ? AND is_active = 0", [(int)$batch['id']]) as $q) {
            if (in_array((int)$q['id'], $lost, true) || $q['verify_note'] !== null) {
                $held[] = (int)$q['id'];
            } else {
                $ready[] = (int)$q['id'];
            }
        }
        return [$ready, $held];
    }

    /**
     * Show what may be shown, once. Each question keeps the version before
     * in its History.
     *
     * @return array{shown:int,held:int}
     * @throws RuntimeException with a message safe to show
     */
    public static function show(int $batchId): array
    {
        Db::begin();
        try {
            $b = Db::one('SELECT * FROM import_batches WHERE id = ? AND notes LIKE ? FOR UPDATE', [$batchId, self::WAITING . '%']);
            if (!$b) {
                throw new RuntimeException('That import is not waiting to be shown.');
            }
            [$ready, $held] = self::split($b);
            if ($ready) {
                Question::snapshotMany($ready, 'import: shown');
                $in = implode(',', array_fill(0, count($ready), '?'));
                Db::run("UPDATE questions SET is_active = 1 WHERE id IN ($in)", $ready);
            }
            Db::update('import_batches', ['notes' => 'Shown to students on ' . date('j M Y, H:i') . '.'], 'id = ?', [$batchId]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        return ['shown' => count($ready), 'held' => count($held)];
    }
}
