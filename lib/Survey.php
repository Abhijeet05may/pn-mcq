<?php

/**
 * Feedback surveys (Phase 15, release 1.66.0; migration 086, decision F71:
 * anonymous, no name ever reaches staff). The only reader and writer of
 * surveys, survey_questions, survey_responses and survey_takers.
 *
 * An admin (part people.surveys, kept to their branches) makes a survey for
 * a batch's students, parents or both (no batch: every batch, an admin of
 * every branch only): teachers of the batch rated 1 to 5, the 0 to 10 "would
 * you recommend us", questions rated 1 to 5 and written ones. It is a draft
 * until opened, and open until closed or its closing time.
 *
 * **An answer is never joined to who gave it.** survey_takers keeps who has
 * answered (so nobody answers twice) with no time; survey_responses keeps
 * the answers with whether a student or a parent gave them, and no person and
 * no time. Nothing is shown to staff until MIN_SHOW answers are in, written
 * answers come in a shuffled order, and a teacher sees only their own
 * rating, and only from MIN_SHOW answers to it.
 */

declare(strict_types=1);

final class Survey
{
    public const KINDS = ['teacher' => 'A teacher, 1 to 5', 'nps' => 'Would you recommend us, 0 to 10', 'rating' => 'Rated 1 to 5', 'text' => 'Written answer'];
    public const AUDIENCES = ['students' => 'Students', 'parents' => 'Parents', 'both' => 'Students and parents'];
    public const STATUS = ['draft' => 'Draft', 'open' => 'Open', 'closed' => 'Closed'];
    /** No result is shown before this many answers, so no one answer can be told apart. */
    public const MIN_SHOW = 5;
    public const NPS_PROMPT = 'How likely are you to recommend us to a friend? (0: not at all, 10: certainly)';
    public const MAX_RATINGS = 6;
    public const MAX_TEXTS = 3;
    public const TEXT_MAX = 1000;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'survey_takers'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('surveys');
    }

    // ---- the admin's side -------------------------------------------------------------------

    /** SQL true when survey s is in the staff member's branches (one of no batch: an admin of every branch only). */
    private static function scopeSql(?array $staff = null): string
    {
        $scope = Branch::scope($staff);
        return $scope === null ? '1=1'
            : 's.batch_id IN (SELECT b_sc.id FROM batches b_sc WHERE b_sc.branch_id IN (' . implode(',', array_map('intval', $scope)) . '))';
    }

    /** The admin's surveys, newest first, with the answers so far. */
    public static function listForAdmin(): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT s.*, b.name AS batch_name, (SELECT COUNT(*) FROM survey_responses r WHERE r.survey_id = s.id) AS answers
                          FROM surveys s LEFT JOIN batches b ON b.id = s.batch_id
                         WHERE ' . self::scopeSql() . ' ORDER BY s.id DESC LIMIT 200');
    }

    /** One survey the staff member may see, with its questions. */
    public static function forAdmin(int $id, ?array $staff = null): ?array
    {
        if (!self::ready() || $id <= 0) {
            return null;
        }
        $s = Db::one('SELECT s.*, b.name AS batch_name, b.branch_id FROM surveys s LEFT JOIN batches b ON b.id = s.batch_id
                       WHERE s.id = ? AND ' . self::scopeSql($staff), [$id]);
        if ($s) {
            $s['questions'] = self::questions($id);
            $s['answers'] = (int)Db::value('SELECT COUNT(*) FROM survey_responses WHERE survey_id = ?', [$id]);
            $s['open_now'] = self::isOpen($s);
        }
        return $s ?: null;
    }

    public static function questions(int $surveyId): array
    {
        return Db::all('SELECT * FROM survey_questions WHERE survey_id = ? ORDER BY sort_order, id', [$surveyId]);
    }

    /** The teachers on duty in a batch now: id and name. */
    public static function batchTeachers(int $batchId): array
    {
        if (!Batch::teachersReady()) {
            return [];
        }
        return Db::all('SELECT DISTINCT u.id, COALESCE(NULLIF(u.display_name, \'\'), u.username) AS name FROM batch_teachers bt
                          JOIN admin_users u ON u.id = bt.admin_user_id AND u.is_active = 1
                         WHERE bt.batch_id = ? AND ' . Teacher::onDutySql('bt') . ' ORDER BY name', [$batchId]);
    }

    /**
     * A new draft. $in: title, intro, audience, batch_id (0: every batch),
     * closes_at (optional), teachers (tick), nps (tick), ratings and texts
     * (one question a line).
     */
    public static function create(array $staff, array $in): int
    {
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 150) {
            throw new InvalidArgumentException('Give the survey a title of up to 150 characters.');
        }
        $intro = trim((string)($in['intro'] ?? ''));
        if (mb_strlen($intro) > 2000) {
            throw new InvalidArgumentException('Keep the opening words under 2000 characters.');
        }
        $audience = (string)($in['audience'] ?? '');
        if (!isset(self::AUDIENCES[$audience])) {
            throw new InvalidArgumentException('Choose who answers.');
        }
        if ($audience !== 'students' && !Guardian::on()) {
            throw new InvalidArgumentException('Parents can answer only while parent accounts are on.');
        }
        $batchId = (int)($in['batch_id'] ?? 0);
        if ($batchId > 0) {
            $b = Batch::find($batchId);
            if (!$b || !Branch::allows(isset($b['branch_id']) ? (int)$b['branch_id'] : null)) {
                throw new InvalidArgumentException('Choose one of your batches.');
            }
        } elseif (Branch::limited($staff)) {
            throw new InvalidArgumentException('Choose a batch: a survey of every batch is for an admin of every branch.');
        }
        $closes = trim((string)($in['closes_at'] ?? ''));
        $closesAt = null;
        if ($closes !== '') {
            $t = strtotime($closes);
            if ($t === false || $t <= time()) {
                throw new InvalidArgumentException('The closing time must be later than now.');
            }
            $closesAt = date('Y-m-d H:i:s', $t);
        }
        $qs = [];
        if (!empty($in['teachers'])) {
            if ($batchId <= 0) {
                throw new InvalidArgumentException('Rating the teachers needs one batch: each batch has its own teachers.');
            }
            $teachers = self::batchTeachers($batchId);
            if (!$teachers) {
                throw new InvalidArgumentException('That batch has no teacher on duty to rate.');
            }
            foreach ($teachers as $t) {
                $qs[] = ['teacher', 'How well does ' . $t['name'] . ' teach you?', (int)$t['id']];
            }
        }
        if (!empty($in['nps'])) {
            $qs[] = ['nps', self::NPS_PROMPT, null];
        }
        foreach (['rating' => self::MAX_RATINGS, 'text' => self::MAX_TEXTS] as $kind => $max) {
            $lines = array_values(array_filter(array_map(static fn($l) => trim((string)preg_replace('/\s+/u', ' ', $l)),
                preg_split('/\R/u', (string)($in[$kind === 'rating' ? 'ratings' : 'texts'] ?? '')) ?: [])));
            if (count($lines) > $max) {
                throw new InvalidArgumentException('At most ' . $max . ($kind === 'rating' ? ' questions rated 1 to 5.' : ' written questions.'));
            }
            foreach ($lines as $l) {
                if (mb_strlen($l) > 255) {
                    throw new InvalidArgumentException('Keep each question under 255 characters.');
                }
                $qs[] = [$kind, $l, null];
            }
        }
        if (!$qs) {
            throw new InvalidArgumentException('Ask at least one question.');
        }
        Db::begin();
        try {
            $id = Db::insert('surveys', ['title' => $title, 'intro' => $intro !== '' ? $intro : null, 'audience' => $audience,
                'batch_id' => $batchId > 0 ? $batchId : null, 'closes_at' => $closesAt, 'created_by' => (int)$staff['id']]);
            foreach ($qs as $i => [$kind, $prompt, $tid]) {
                Db::insert('survey_questions', ['survey_id' => $id, 'kind' => $kind, 'prompt' => $prompt, 'teacher_id' => $tid, 'sort_order' => $i]);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        return $id;
    }

    /** Open a draft: it reaches the people it is for, and they are emailed. @return int emails queued */
    public static function open(array $staff, int $id): int
    {
        $s = self::forAdmin($id, $staff);
        if (!$s || $s['status'] !== 'draft') {
            throw new InvalidArgumentException('Only a draft can be opened.');
        }
        if ($s['closes_at'] && strtotime((string)$s['closes_at']) <= time()) {
            throw new InvalidArgumentException('Its closing time has passed. Make the survey again with a later one.');
        }
        if (Db::run("UPDATE surveys SET status = 'open', opened_at = NOW() WHERE id = ? AND status = 'draft'", [$id])->rowCount() !== 1) {
            throw new InvalidArgumentException('Only a draft can be opened.');
        }
        StaffAudit::log('survey.open', (string)$s['title'], ['batch' => $s['batch_name'] ?? 'every batch', 'audience' => $s['audience']], $staff);
        $n = 0;
        try {
            $link = static fn(string $p): array => ['Answer the survey', Notify::siteUrl($p)];
            $lines = ['The institute asks for your view: ' . $s['title'] . '.', 'Your answers are anonymous: the institute sees only what everyone said together, never who said it.'];
            $sids = self::studentIds($s);
            if ($s['audience'] !== 'parents') {
                foreach (Db::all("SELECT email FROM students WHERE email IS NOT NULL AND email <> '' AND id IN (" . (implode(',', $sids) ?: '0') . ')') as $r) {
                    $n += Notify::queue((string)$r['email'], 'survey_open', 'A survey: ' . $s['title'], $lines, $link('student/surveys.php?id=' . $id), 'survey:' . $id) ? 1 : 0;
                }
            }
            if ($s['audience'] !== 'students' && Guardian::on()) {
                foreach (Guardian::ofStudents($sids) as $p) {
                    $n += Notify::queue((string)$p['email'], 'survey_open', 'A survey: ' . $s['title'], $lines, $link('parent/surveys.php?id=' . $id), 'survey:' . $id) ? 1 : 0;
                }
            }
        } catch (Throwable $e) {
            error_log('survey emails: ' . $e->getMessage());
        }
        return $n;
    }

    public static function close(array $staff, int $id): void
    {
        $s = self::forAdmin($id, $staff);
        if (!$s || Db::run("UPDATE surveys SET status = 'closed' WHERE id = ? AND status = 'open'", [$id])->rowCount() !== 1) {
            throw new InvalidArgumentException('Only an open survey can be closed.');
        }
        StaffAudit::log('survey.close', (string)$s['title'], ['answers' => $s['answers']], $staff);
    }

    /** A draft or a closed survey, with its answers. */
    public static function delete(array $staff, int $id): void
    {
        $s = self::forAdmin($id, $staff);
        if (!$s || $s['status'] === 'open') {
            throw new InvalidArgumentException('Close the survey before deleting it.');
        }
        Db::run('DELETE FROM surveys WHERE id = ?', [$id]);
        StaffAudit::log('survey.delete', (string)$s['title'], ['answers' => $s['answers']], $staff);
    }

    /** The students a survey is for: in its batch now, or in any active batch. @return list<int> */
    public static function studentIds(array $s): array
    {
        $sql = 'SELECT DISTINCT s.id FROM students s JOIN student_batches sb ON sb.student_id = s.id AND sb.left_at IS NULL
                  JOIN batches b ON b.id = sb.batch_id AND b.is_active = 1
                 WHERE s.deleted_at IS NULL AND s.is_active = 1';
        return array_map('intval', array_column($s['batch_id'] ? Db::all($sql . ' AND sb.batch_id = ?', [(int)$s['batch_id']]) : Db::all($sql), 'id'));
    }

    // ---- results ------------------------------------------------------------------------------

    /**
     * What everyone said together: null until MIN_SHOW answers are in.
     * question id => ['n' => answers, 'avg', 'dist' (value => count)] for
     * ratings; NPS adds 'score', 'promoters', 'passives', 'detractors'; a
     * written question gives 'texts' in a shuffled order.
     */
    public static function results(array $s): ?array
    {
        $rows = Db::all('SELECT role, answers FROM survey_responses WHERE survey_id = ?', [(int)$s['id']]);
        if (count($rows) < self::MIN_SHOW) {
            return null;
        }
        $out = [];
        foreach ($s['questions'] as $q) {
            $out[(int)$q['id']] = ['n' => 0, 'values' => [], 'texts' => []];
        }
        foreach ($rows as $r) {
            foreach ((array)json_decode((string)$r['answers'], true) as $qid => $v) {
                if (!isset($out[(int)$qid]) || $v === null || $v === '') {
                    continue;
                }
                $out[(int)$qid]['n']++;
                if (is_string($v)) {
                    $out[(int)$qid]['texts'][] = $v;
                } else {
                    $out[(int)$qid]['values'][] = (int)$v;
                }
            }
        }
        foreach ($s['questions'] as $q) {
            $o = &$out[(int)$q['id']];
            if ($q['kind'] === 'text') {
                shuffle($o['texts']);
            } else {
                $o += self::summary($o['values'], $q['kind'] === 'nps');
            }
            unset($o['values'], $o);
        }
        return $out;
    }

    /** Average, counts by value, and for NPS the score. */
    private static function summary(array $values, bool $nps): array
    {
        $n = count($values);
        $dist = array_fill_keys($nps ? range(0, 10) : range(1, 5), 0);
        foreach ($values as $v) {
            if (isset($dist[$v])) {
                $dist[$v]++;
            }
        }
        $out = ['avg' => $n ? round(array_sum($values) / $n, 1) : null, 'dist' => $dist];
        if ($nps) {
            $pro = count(array_filter($values, static fn($v) => $v >= 9));
            $det = count(array_filter($values, static fn($v) => $v <= 6));
            $out += ['promoters' => $pro, 'passives' => $n - $pro - $det, 'detractors' => $det,
                'score' => $n ? (int)round(100 * ($pro - $det) / $n) : null];
        }
        return $out;
    }

    /**
     * A teacher's own ratings, survey by survey (teacher/my_feedback.php):
     * the count always, the average and spread only from MIN_SHOW answers.
     * Never a written answer.
     */
    public static function forTeacher(int $tid): array
    {
        if (!self::on()) {
            return [];
        }
        $out = [];
        foreach (Db::all("SELECT q.id, q.survey_id, s.title, s.status, s.opened_at, b.name AS batch_name FROM survey_questions q
                           JOIN surveys s ON s.id = q.survey_id AND s.status <> 'draft' LEFT JOIN batches b ON b.id = s.batch_id
                          WHERE q.kind = 'teacher' AND q.teacher_id = ? ORDER BY s.opened_at DESC, s.id DESC LIMIT 50", [$tid]) as $q) {
            $values = [];
            foreach (Db::all('SELECT answers FROM survey_responses WHERE survey_id = ?', [(int)$q['survey_id']]) as $r) {
                $v = ((array)json_decode((string)$r['answers'], true))[(string)$q['id']] ?? null;
                if (is_int($v)) {
                    $values[] = $v;
                }
            }
            $row = $q + ['n' => count($values), 'shown' => count($values) >= self::MIN_SHOW];
            if ($row['shown']) {
                $row += self::summary($values, false);
            }
            $out[] = $row;
        }
        return $out;
    }

    // ---- answering -----------------------------------------------------------------------------

    public static function isOpen(array $s): bool
    {
        return $s['status'] === 'open' && ($s['closes_at'] === null || strtotime((string)$s['closes_at']) > time());
    }

    /** SQL true when survey s is open now. */
    private static function openSql(): string
    {
        return "s.status = 'open' AND (s.closes_at IS NULL OR s.closes_at > NOW())";
    }

    /** SQL true when survey s is for student column $col (in its batch now, or in any active batch). */
    private static function forStudentSql(string $col): string
    {
        return "EXISTS (SELECT 1 FROM student_batches sb_s JOIN batches b_s ON b_s.id = sb_s.batch_id AND b_s.is_active = 1
                         WHERE sb_s.student_id = $col AND sb_s.left_at IS NULL AND (s.batch_id IS NULL OR sb_s.batch_id = s.batch_id))";
    }

    /** The open surveys for a student, each with 'answered'. */
    public static function forStudent(int $sid): array
    {
        if (!self::on() || !Batch::ready()) {
            return [];
        }
        return Db::all("SELECT s.id, s.title, s.intro, s.closes_at, s.opened_at, s.batch_id,
                               EXISTS (SELECT 1 FROM survey_takers t WHERE t.survey_id = s.id AND t.taker = ?) AS answered
                          FROM surveys s WHERE " . self::openSql() . " AND s.audience IN ('students','both') AND " . self::forStudentSql('?') . '
                         ORDER BY s.opened_at DESC', ['s:' . $sid, $sid]);
    }

    /** The open surveys for a parent (through any of their children), each with 'answered'. */
    public static function forParent(array $parent): array
    {
        if (!self::on() || !Batch::ready() || !Guardian::on()) {
            return [];
        }
        $out = [];
        foreach (Guardian::children((int)$parent['id']) as $c) {
            foreach (Db::all("SELECT s.id, s.title, s.intro, s.closes_at, s.opened_at, s.batch_id,
                                     EXISTS (SELECT 1 FROM survey_takers t WHERE t.survey_id = s.id AND t.taker = ?) AS answered
                                FROM surveys s WHERE " . self::openSql() . " AND s.audience IN ('parents','both') AND " . self::forStudentSql('?'),
                ['p:' . (int)$parent['id'], (int)$c['id']]) as $s) {
                $out[(int)$s['id']] ??= $s + ['child' => (string)$c['name']];
            }
        }
        return array_values($out);
    }

    /** Open surveys waiting for this person's answer: for the inbox and the menu. */
    public static function waitingFor(string $who, int $id, ?array $parent = null): array
    {
        $list = $who === 'p' && $parent ? self::forParent($parent) : self::forStudent($id);
        return array_values(array_filter($list, static fn($s) => !(int)$s['answered']));
    }

    /**
     * Keep one person's answers ($who 's' for a student, 'p' for a parent).
     * The survey must be one of theirs and open; a second answer is refused.
     */
    public static function answer(string $who, int $whoId, int $surveyId, array $in, ?array $parent = null): void
    {
        $list = $who === 'p' ? ($parent ? self::forParent($parent) : []) : self::forStudent($whoId);
        $s = null;
        foreach ($list as $row) {
            if ((int)$row['id'] === $surveyId) {
                $s = $row;
            }
        }
        if (!$s) {
            throw new InvalidArgumentException('That survey is not open to you.');
        }
        if ((int)$s['answered']) {
            throw new InvalidArgumentException('You have answered this survey already. Thank you.');
        }
        $answers = [];
        foreach (self::questions($surveyId) as $q) {
            $v = trim((string)($in['q' . (int)$q['id']] ?? ''));
            if ($q['kind'] === 'text') {
                if (mb_strlen($v) > self::TEXT_MAX) {
                    throw new InvalidArgumentException('Keep each written answer under ' . self::TEXT_MAX . ' characters.');
                }
                if ($v !== '') {
                    $answers[(string)$q['id']] = $v;
                }
                continue;
            }
            [$lo, $hi] = $q['kind'] === 'nps' ? [0, 10] : [1, 5];
            if (!preg_match('/^\d{1,2}$/', $v) || (int)$v < $lo || (int)$v > $hi) {
                throw new InvalidArgumentException('Answer every question with a number (' . $q['prompt'] . ').');
            }
            $answers[(string)$q['id']] = (int)$v;
        }
        Db::begin();
        try {
            // Who answered and what was said go in tables that share no key, no time and no order.
            if (Db::run('INSERT IGNORE INTO survey_takers (survey_id, taker) VALUES (?, ?)', [$surveyId, $who . ':' . $whoId])->rowCount() !== 1) {
                throw new InvalidArgumentException('You have answered this survey already. Thank you.');
            }
            Db::insert('survey_responses', ['survey_id' => $surveyId, 'role' => $who === 'p' ? 'parent' : 'student',
                'answers' => json_encode((object)$answers, JSON_UNESCAPED_UNICODE)]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    // ---- personal data ----------------------------------------------------------------------------

    /** The surveys a person answered (titles only: their answers cannot be found again). */
    public static function export(string $who, int $id): array
    {
        if (!self::ready()) {
            return [];
        }
        return array_column(Db::all('SELECT s.title FROM survey_takers t JOIN surveys s ON s.id = t.survey_id WHERE t.taker = ? ORDER BY s.id', [$who . ':' . $id]), 'title');
    }

    /** Forget that a person answered; their anonymous answers stay, as no one can tell them apart. */
    public static function erase(string $who, int $id): void
    {
        if (self::ready()) {
            Db::run('DELETE FROM survey_takers WHERE taker = ?', [$who . ':' . $id]);
        }
    }
}
