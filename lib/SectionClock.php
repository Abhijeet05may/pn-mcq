<?php

/**
 * Time for each section (migration 035): the only reader and writer of
 * `attempt_sections`.
 *
 * A pattern whose every section has its own minutes is sat section by
 * section, in the pattern's order. The server keeps each section's clock
 * as it keeps the paper's: a section ends at its deadline whether or not
 * the phone is awake, and the next one starts at that moment, not when
 * the student next looks. So the state is worked out from the clock on
 * every read (state()), and a closed section never opens again.
 *
 * quiz_attempts.deadline_at stays the end of the whole paper (the sum of
 * the sections, earlier if a section is ended early), so every page that
 * reads it keeps working.
 *
 * Saves: an answer counts only in the open section, or in a section
 * closed less than Attempt::GRACE_SECONDS ago, for the answer picked in
 * its last second (accepts()).
 */

declare(strict_types=1);

final class SectionClock
{
    /** @var array<int,array|null> state per attempt, this request */
    private static array $cache = [];

    /** Whether a pattern is sat section by section: every section has minutes. */
    public static function timed(int $patternId): bool
    {
        $sections = Pattern::sections($patternId);
        if (!$sections) {
            return false;
        }
        foreach ($sections as $s) {
            if ((int)($s['time_limit_min'] ?? 0) <= 0) {
                return false;
            }
        }
        return true;
    }

    /** The minutes of a timed pattern: its sections' added up. */
    public static function totalMinutes(int $patternId): int
    {
        return array_sum(array_map(static fn(array $s): int => max(0, (int)($s['time_limit_min'] ?? 0)), Pattern::sections($patternId)));
    }

    /**
     * Writes a new paper's clock: one row per section that has questions,
     * in the pattern's order, the first open from $startTs. Returns when
     * the paper ends (never after $capTs, a scheduled test's close).
     * Runs inside Attempt::create()'s transaction.
     */
    public static function create(int $attemptId, int $startTs, ?int $capTs = null): int
    {
        $rows = Db::all(
            'SELECT s.id, s.time_limit_min FROM exam_sections s
              WHERE s.id IN (SELECT DISTINCT section_id FROM attempt_questions WHERE attempt_id = ?)
              ORDER BY s.sort_order, s.section_no',
            [$attemptId]
        );
        $t = $startTs;
        foreach ($rows as $pos => $r) {
            $seconds = max(60, (int)$r['time_limit_min'] * 60);
            $first = $pos === 0;
            $deadline = $startTs + $seconds;
            if ($capTs !== null) {
                $deadline = min($deadline, $capTs);
            }
            Db::insert('attempt_sections', [
                'attempt_id'  => $attemptId,
                'section_id'  => (int)$r['id'],
                'position'    => $pos,
                'seconds'     => $seconds,
                'started_at'  => $first ? date('Y-m-d H:i:s', $startTs) : null,
                'deadline_at' => $first ? date('Y-m-d H:i:s', $deadline) : null,
            ]);
            $t += $seconds;
        }
        unset(self::$cache[$attemptId]);
        return $capTs !== null ? min($t, $capTs) : $t;
    }

    /**
     * Where a paper stands now, with sections whose time has run out
     * closed and the next one opened at that moment. Null for a paper on
     * one clock.
     *
     * @return array{rows:array<int,array>,current:?array,left:int}|null rows keyed by section id, in order
     */
    public static function state(int $attemptId): ?array
    {
        if (array_key_exists($attemptId, self::$cache)) {
            return self::$cache[$attemptId];
        }
        try {
            $rows = Db::all('SELECT * FROM attempt_sections WHERE attempt_id = ? ORDER BY position', [$attemptId]);
        } catch (PDOException $e) {
            // Before migration 035: every paper has one clock.
            return self::$cache[$attemptId] = null;
        }
        if (!$rows) {
            return self::$cache[$attemptId] = null;
        }
        if (self::stale($rows)) {
            $own = !Db::pdo()->inTransaction();
            if ($own) {
                Db::begin();
            }
            try {
                $rows = Db::all('SELECT * FROM attempt_sections WHERE attempt_id = ? ORDER BY position FOR UPDATE', [$attemptId]);
                self::advance($attemptId, $rows);
                if ($own) {
                    Db::commit();
                }
            } catch (Throwable $e) {
                if ($own) {
                    Db::rollback();
                }
                throw $e;
            }
        }
        return self::$cache[$attemptId] = self::shape($rows);
    }

    /** Whether an answer to a question of this section may be saved now. */
    public static function accepts(int $attemptId, int $sectionId): bool
    {
        $st = self::state($attemptId);
        if ($st === null) {
            return true;
        }
        $row = $st['rows'][$sectionId] ?? null;
        if ($row === null) {
            return false;
        }
        if ($st['current'] !== null && (int)$st['current']['section_id'] === $sectionId) {
            return true;
        }
        return $row['closed_at'] !== null && strtotime((string)$row['closed_at']) + Attempt::GRACE_SECONDS > time();
    }

    /**
     * The student ends the open section early and the next opens now.
     * Only where the pattern allows it, and never from the last section
     * (that is handing in). The paper's end moves earlier by the time
     * given up; it never moves later. Returns the new state, or null when
     * refused.
     */
    public static function next(int $attemptId): ?array
    {
        $allowed = (int)Db::value(
            'SELECT p.section_early_next FROM quiz_attempts a JOIN exam_patterns p ON p.id = a.pattern_id WHERE a.id = ?',
            [$attemptId]
        ) === 1;
        $st = self::state($attemptId);
        if (!$allowed || $st === null || $st['current'] === null) {
            return null;
        }
        Db::begin();
        try {
            $rows = Db::all('SELECT * FROM attempt_sections WHERE attempt_id = ? ORDER BY position FOR UPDATE', [$attemptId]);
            $cur = null;
            $nextRow = null;
            foreach ($rows as $r) {
                if ($cur === null && $r['closed_at'] === null && $r['started_at'] !== null) {
                    $cur = $r;
                } elseif ($cur !== null && $nextRow === null) {
                    $nextRow = $r;
                }
            }
            if ($cur === null || $nextRow === null) {
                Db::rollback();
                return null;
            }
            $now = time();
            $paperEnd = (int)strtotime((string)Db::value('SELECT deadline_at FROM quiz_attempts WHERE id = ?', [$attemptId]));
            Db::run('UPDATE attempt_sections SET closed_at = ? WHERE attempt_id = ? AND section_id = ?',
                [date('Y-m-d H:i:s', $now), $attemptId, (int)$cur['section_id']]);
            Db::run('UPDATE attempt_sections SET started_at = ?, deadline_at = ? WHERE attempt_id = ? AND section_id = ?',
                [date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', min($now + (int)$nextRow['seconds'], $paperEnd)), $attemptId, (int)$nextRow['section_id']]);
            $rest = 0;
            foreach ($rows as $r) {
                if ((int)$r['position'] >= (int)$nextRow['position']) {
                    $rest += (int)$r['seconds'];
                }
            }
            Db::run('UPDATE quiz_attempts SET deadline_at = ? WHERE id = ?', [date('Y-m-d H:i:s', min($now + $rest, $paperEnd)), $attemptId]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        unset(self::$cache[$attemptId]);
        return self::state($attemptId);
    }

    /** For the save reply: the open section and its seconds left, or null. */
    public static function reply(int $attemptId): ?array
    {
        $st = self::state($attemptId);
        if ($st === null) {
            return null;
        }
        return ['id' => $st['current'] ? (int)$st['current']['section_id'] : null, 'left' => $st['left']];
    }

    /**
     * For the test screen: each section's state and seconds, the open one
     * and its time left, and whether a section may be ended early.
     */
    public static function payload(int $attemptId): ?array
    {
        $st = self::state($attemptId);
        if ($st === null) {
            return null;
        }
        $early = (int)Db::value(
            'SELECT p.section_early_next FROM quiz_attempts a JOIN exam_patterns p ON p.id = a.pattern_id WHERE a.id = ?',
            [$attemptId]
        ) === 1;
        $sections = [];
        foreach ($st['rows'] as $id => $r) {
            $state = $r['closed_at'] !== null ? 'done' : ($r['started_at'] !== null ? 'open' : 'later');
            $sections[] = ['id' => (int)$id, 'seconds' => (int)$r['seconds'], 'state' => $state];
        }
        return [
            'current'  => $st['current'] ? (int)$st['current']['section_id'] : null,
            'left'     => $st['left'],
            'early'    => $early,
            'sections' => $sections,
        ];
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    /** Whether the stored rows lag behind the clock. */
    private static function stale(array $rows): bool
    {
        foreach ($rows as $r) {
            if ($r['closed_at'] !== null) {
                continue;
            }
            // The first section not closed must be open and still running.
            return $r['started_at'] === null || strtotime((string)$r['deadline_at']) <= time();
        }
        return false;
    }

    /**
     * Closes every section whose time is up, at its deadline, and opens the
     * next at that same moment. Rows are updated in place.
     */
    private static function advance(int $attemptId, array &$rows): void
    {
        $now = time();
        $paperEnd = (int)strtotime((string)Db::value('SELECT deadline_at FROM quiz_attempts WHERE id = ?', [$attemptId]));
        $prevEnd = null;
        foreach ($rows as &$r) {
            if ($r['closed_at'] !== null) {
                $prevEnd = strtotime((string)$r['closed_at']);
                continue;
            }
            if ($r['started_at'] === null) {
                $start = $prevEnd ?? $now;
                $r['started_at'] = date('Y-m-d H:i:s', $start);
                $r['deadline_at'] = date('Y-m-d H:i:s', min($start + (int)$r['seconds'], $paperEnd));
            }
            $deadline = strtotime((string)$r['deadline_at']);
            if ($deadline <= $now) {
                $r['closed_at'] = $r['deadline_at'];
                $prevEnd = $deadline;
            }
            Db::run('UPDATE attempt_sections SET started_at = ?, deadline_at = ?, closed_at = ? WHERE attempt_id = ? AND section_id = ?',
                [$r['started_at'], $r['deadline_at'], $r['closed_at'], $attemptId, (int)$r['section_id']]);
            if ($r['closed_at'] === null) {
                break;
            }
        }
        unset($r);
    }

    private static function shape(array $rows): array
    {
        $byId = [];
        $current = null;
        foreach ($rows as $r) {
            $byId[(int)$r['section_id']] = $r;
            if ($current === null && $r['closed_at'] === null && $r['started_at'] !== null) {
                $current = $r;
            }
        }
        $left = $current ? max(0, (int)strtotime((string)$current['deadline_at']) - time()) : 0;
        return ['rows' => $byId, 'current' => $current, 'left' => $left];
    }
}
