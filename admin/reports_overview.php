<?php

/**
 * Reports: how the tests are going, across every student.
 *
 * Three questions a teacher asks after a week of papers: which
 * chapters are weak, which questions nearly everyone gets wrong (and
 * so may be wrong themselves), and who is doing how well. Everything
 * here counts finished papers only — one still being sat has no marks.
 *
 * Opened from admin/reports.php when no single attempt is asked for.
 * Admin only: the last table and the download carry names and phone
 * numbers.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

/** A question answered by fewer students than this says nothing about itself yet. */
const REPORT_MIN_SEEN = 3;

$valid = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;

$from = (string)($_GET['from'] ?? '');
$to   = (string)($_GET['to'] ?? '');
$from = $valid($from) ? $from : date('Y-m-d', strtotime('-30 days'));
$to   = $valid($to) ? $to : date('Y-m-d');
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$mode      = in_array($_GET['mode'] ?? '', ['practice', 'mock'], true) ? $_GET['mode'] : '';
$chapterId = (int)($_GET['chapter_id'] ?? 0);
// The course a paper was sat for (quiz_attempts.category), a known name only.
$course    = Course::exists((string)($_GET['course'] ?? '')) ? (string)$_GET['course'] : '';
$uiMode    = in_array($_GET['ui'] ?? '', ExamUi::MODES, true) ? $_GET['ui'] : '';

// One WHERE for every query below, so the numbers on the page always
// describe the same set of papers.
$where  = ["a.status <> 'in_progress'", 'a.started_at >= ?', 'a.started_at < DATE_ADD(?, INTERVAL 1 DAY)'];
$params = [$from, $to];
if ($mode !== '') {
    $where[]  = 'a.mode = ?';
    $params[] = $mode;
}
if ($course !== '') {
    $where[]  = 'a.category = ?';
    $params[] = $course;
}
if ($chapterId > 0) {
    // A paper from several chapters counts under each of them.
    $where[]  = '(a.chapter_id = ? OR FIND_IN_SET(?, a.chapter_ids))';
    $params[] = $chapterId;
    $params[] = $chapterId;
}
if ($uiMode !== '') {
    $where[]  = 'a.ui_mode = ?';
    $params[] = $uiMode;
}
$whereSql = implode(' AND ', $where);

// ---- download --------------------------------------------------------

if (($_GET['export'] ?? '') === 'attempts') {
    $rows = Db::all(
        "SELECT a.id, a.student_name, a.phone, a.email, a.mode, a.category,
                COALESCE(c.name, p.name) AS test, a.difficulty_level,
                a.started_at, a.submitted_at, a.status, a.ui_mode,
                a.score, a.max_score, a.correct_count, a.partial_count, a.wrong_count,
                a.attempted_count, a.total_questions
           FROM quiz_attempts a
           LEFT JOIN chapters c ON c.id = a.chapter_id
           LEFT JOIN exam_patterns p ON p.id = a.pattern_id
          WHERE $whereSql
          ORDER BY a.started_at DESC",
        $params
    );

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="attempts-' . $from . '-to-' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the names as UTF-8
    fputcsv($out, ['Attempt', 'Student', 'Phone', 'Email', 'Mode', 'Course', 'Test', 'Level', 'Started', 'Submitted', 'Status',
                   'Score', 'Out of', 'Percent', 'Correct', 'Partial', 'Wrong', 'Attempted', 'Questions', 'Test screen']);
    foreach ($rows as $r) {
        $pct = (float)$r['max_score'] > 0 ? round((float)$r['score'] / (float)$r['max_score'] * 100, 1) : '';
        $line = [$r['id'], $r['student_name'], $r['phone'], $r['email'], $r['mode'], $r['category'], $r['test'], $r['difficulty_level'],
                 $r['started_at'], $r['submitted_at'], $r['status'], $r['score'], $r['max_score'], $pct,
                 $r['correct_count'], $r['partial_count'], $r['wrong_count'], $r['attempted_count'], $r['total_questions'],
                 ExamUi::label((string)$r['ui_mode'])];
        // A name a student typed is opened in a spreadsheet by a teacher.
        // One beginning with = + - or @ would be run as a formula there.
        foreach ($line as $i => $cell) {
            if (is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '-', '@'], true) && !is_numeric($cell)) {
                $line[$i] = "'" . $cell;
            }
        }
        fputcsv($out, $line);
    }
    fclose($out);
    exit;
}

// ---- the numbers -------------------------------------------------------

$summary = Db::one(
    "SELECT COUNT(*) AS attempts,
            COUNT(DISTINCT LOWER(TRIM(a.student_name)), COALESCE(a.phone, '')) AS students,
            AVG(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS avg_pct,
            MAX(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS best_pct,
            COALESCE(SUM(a.total_questions), 0) AS questions_served
       FROM quiz_attempts a
      WHERE $whereSql",
    $params
) ?? [];

$byChapter = Db::all(
    "SELECT c.id, c.name,
            COUNT(*) AS served,
            SUM(aa.result <> 'unattempted') AS answered,
            SUM(aa.result = 'correct')      AS correct,
            SUM(aa.result = 'partial')      AS partial,
            SUM(aa.result = 'wrong')        AS wrong
       FROM quiz_attempts a
       JOIN attempt_answers aa ON aa.attempt_id = a.id
       JOIN questions q        ON q.id = aa.question_id
       JOIN chapters c         ON c.id = q.chapter_id
      WHERE $whereSql
      GROUP BY c.id, c.name
      ORDER BY (SUM(aa.result = 'correct') / NULLIF(SUM(aa.result <> 'unattempted'), 0)) ASC, c.name",
    $params
);

$hardest = Db::all(
    "SELECT q.id, q.question, q.question_type, q.correct_options, c.name AS chapter_name,
            COUNT(*) AS seen,
            SUM(aa.result = 'correct')     AS correct,
            SUM(aa.result = 'wrong')       AS wrong,
            SUM(aa.result = 'unattempted') AS skipped
       FROM quiz_attempts a
       JOIN attempt_answers aa ON aa.attempt_id = a.id
       JOIN questions q        ON q.id = aa.question_id
       LEFT JOIN chapters c    ON c.id = q.chapter_id
      WHERE $whereSql
      GROUP BY q.id
     HAVING seen >= " . REPORT_MIN_SEEN . "
      ORDER BY (SUM(aa.result = 'correct') / COUNT(*)) ASC, seen DESC
      LIMIT 20",
    $params
);

// Which options were chosen: for the hardest questions, and across every
// question for a key that most students disagree with.
$choices  = OptionStats::forQuestions(array_column($hardest, 'id'), $whereSql, $params);
$suspects = OptionStats::suspectKeys($whereSql, $params);

$students = Db::all(
    "SELECT a.student_name, a.phone,
            COUNT(*) AS attempts,
            AVG(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS avg_pct,
            MAX(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS best_pct,
            MAX(a.started_at) AS last_at
       FROM quiz_attempts a
      WHERE $whereSql
      GROUP BY LOWER(TRIM(a.student_name)), COALESCE(a.phone, '')
      ORDER BY last_at DESC
      LIMIT 100",
    $params
);

// By course: the papers in this set, each course's bank and plan holders.
$byCourse = [];
if (count(Course::all()) > 1) {
    $rows = [];
    foreach (Db::all(
        "SELECT COALESCE(a.category, '') AS course, COUNT(*) AS papers,
                COUNT(DISTINCT LOWER(TRIM(a.student_name)), COALESCE(a.phone, '')) AS students,
                AVG(CASE WHEN a.max_score > 0 THEN a.score / a.max_score * 100 END) AS avg_pct
           FROM quiz_attempts a
          WHERE $whereSql
          GROUP BY COALESCE(a.category, '')",
        $params
    ) as $r) {
        $rows[(string)$r['course']] = $r;
    }
    foreach (Course::all() as $co) {
        $name = (string)$co['name'];
        if ($course !== '' && $name !== $course) {
            continue;
        }
        $r = $rows[$name] ?? null;
        unset($rows[$name]);
        $stats = CoursePage::stats($name);
        $byCourse[] = ['name' => $name, 'label' => Course::pickerLabel($co), 'papers' => (int)($r['papers'] ?? 0), 'students' => (int)($r['students'] ?? 0),
            'avg_pct' => $r['avg_pct'] ?? null, 'chapters' => $stats['chapters'], 'questions' => $stats['questions'], 'holders' => Plans::holders($name)];
    }
    // Papers filed under no course, or under a name no longer in the list.
    foreach ($rows as $name => $r) {
        $byCourse[] = ['name' => '', 'label' => $name === '' ? 'No course' : $name, 'papers' => (int)$r['papers'], 'students' => (int)$r['students'],
            'avg_pct' => $r['avg_pct'], 'chapters' => 0, 'questions' => 0, 'holders' => 0];
    }
}

$chaptersList = Db::all('SELECT id, name FROM chapters ORDER BY sort_order, name');

$pct = static fn($n, $of): string => (float)$of > 0 ? number_format((float)$n / (float)$of * 100, 0) . '%' : '—';
$one = static fn($v): string => $v === null ? '—' : number_format((float)$v, 1) . '%';

$qs = array_filter(['from' => $from, 'to' => $to, 'mode' => $mode, 'course' => $course, 'chapter_id' => $chapterId ?: null, 'ui' => $uiMode]);

$pageTitle = 'Reports';
$area      = AREA_ADMIN;
$navKey    = 'reports';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel no-print">
    <div class="panel-body">
        <form method="get" action="reports.php" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: flex-end;">
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="r-from">From</label>
                <input type="date" id="r-from" name="from" class="form-control" value="<?= e($from) ?>">
            </div>
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="r-to">To</label>
                <input type="date" id="r-to" name="to" class="form-control" value="<?= e($to) ?>">
            </div>
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="r-mode">Kind of test</label>
                <select id="r-mode" name="mode" class="form-control">
                    <option value="">All</option>
                    <option value="practice" <?= $mode === 'practice' ? 'selected' : '' ?>>Chapter practice</option>
                    <option value="mock" <?= $mode === 'mock' ? 'selected' : '' ?>>Mock papers</option>
                </select>
            </div>
            <?php if (count(Course::all()) > 1): ?>
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="r-course">Course</label>
                <select id="r-course" name="course" class="form-control">
                    <option value="">All</option>
                    <?php foreach (Course::all() as $co): ?>
                        <option value="<?= e($co['name']) ?>" <?= $course === $co['name'] ? 'selected' : '' ?>><?= e(Course::pickerLabel($co)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="r-ch">Practice chapter</label>
                <select id="r-ch" name="chapter_id" class="form-control">
                    <option value="0">Any</option>
                    <?php foreach ($chaptersList as $ch): ?>
                        <option value="<?= (int)$ch['id'] ?>" <?= $chapterId === (int)$ch['id'] ? 'selected' : '' ?>><?= e($ch['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="r-ui">Test screen</label>
                <select id="r-ui" name="ui" class="form-control">
                    <option value="">Both</option>
                    <option value="modern" <?= $uiMode === 'modern' ? 'selected' : '' ?>>Modern</option>
                    <option value="exam_center" <?= $uiMode === 'exam_center' ? 'selected' : '' ?>>Exam Center</option>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-primary">Show</button>
                <a href="reports.php" class="btn">Last 30 days</a>
                <a href="reports.php?<?= e(http_build_query($qs + ['export' => 'attempts'])) ?>" class="btn" style="margin-left: var(--space-3);">Download as CSV</a>
            </div>
        </form>
    </div>
</div>

<?php if ((int)($summary['attempts'] ?? 0) === 0): ?>
    <div class="panel">
        <div class="panel-body">
            <p class="hint">No finished tests between <?= e(date('d M Y', strtotime($from))) ?> and <?= e(date('d M Y', strtotime($to))) ?> match this.</p>
        </div>
    </div>
<?php else: ?>

    <div class="stat-grid">
        <div class="stat-card">
            <div class="stat-val"><?= number_format((int)$summary['attempts']) ?></div>
            <div class="stat-label">Tests finished</div>
        </div>
        <div class="stat-card">
            <div class="stat-val"><?= number_format((int)$summary['students']) ?></div>
            <div class="stat-label">Students</div>
        </div>
        <div class="stat-card">
            <div class="stat-val"><?= e($one($summary['avg_pct'])) ?></div>
            <div class="stat-label">Average score</div>
        </div>
        <div class="stat-card">
            <div class="stat-val"><?= e($one($summary['best_pct'])) ?></div>
            <div class="stat-label">Best score</div>
        </div>
    </div>

    <?php if ($byCourse): ?>
        <div class="panel">
            <div class="panel-head">By course</div>
            <div class="panel-body">
                <p class="hint">Finished papers in these dates, by the course they were sat for. Chapters and questions are what each course's students can practise now (its own chapters and any bank it offers); plan holders are users whose plan running today is for that course.</p>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Course</th><th class="num">Papers</th><th class="num">Students</th><th class="num">Average score</th><th class="num">Chapters</th><th class="num">Questions</th><th class="num">Plan holders</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ($byCourse as $bc): ?>
                            <tr>
                                <td><?= e($bc['label']) ?></td>
                                <td class="num"><?= number_format($bc['papers']) ?></td>
                                <td class="num"><?= number_format($bc['students']) ?></td>
                                <td class="num"><?= e($one($bc['avg_pct'])) ?></td>
                                <td class="num"><?= number_format($bc['chapters']) ?></td>
                                <td class="num"><?= number_format($bc['questions']) ?></td>
                                <td class="num"><?= number_format($bc['holders']) ?></td>
                                <td class="actions"><?php if ($bc['name'] !== ''): ?><a class="btn btn-sm" href="reports.php?<?= e(http_build_query(['course' => $bc['name']] + $qs)) ?>">Only this</a><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <div class="panel">
        <div class="panel-head">Chapters, weakest first</div>
        <div class="panel-body">
            <p class="hint">Of the questions students chose to answer in each chapter, how many they got right.</p>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Chapter</th>
                        <th class="num">Questions given</th>
                        <th class="num">Answered</th>
                        <th class="num">Right, of answered</th>
                        <th class="num">Wrong</th>
                        <th class="num">Left blank</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($byChapter as $row): ?>
                        <tr>
                            <td><?= e($row['name']) ?></td>
                            <td class="num"><?= number_format((int)$row['served']) ?></td>
                            <td class="num"><?= number_format((int)$row['answered']) ?></td>
                            <td class="num"><strong><?= e($pct($row['correct'], $row['answered'])) ?></strong></td>
                            <td class="num"><?= e($pct($row['wrong'], $row['answered'])) ?></td>
                            <td class="num"><?= e($pct((int)$row['served'] - (int)$row['answered'], $row['served'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($suspects): ?>
        <div class="panel">
            <div class="panel-head">Answer key worth checking</div>
            <div class="panel-body">
                <p class="hint">
                    Questions answered by at least <?= OptionStats::MIN_ANSWERED ?> students where more of them chose one other
                    option than chose the key. Often the key is wrong; sometimes the question has a trap. Open it and decide.
                </p>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width: 70px;">ID</th>
                            <th>Question</th>
                            <th style="width: 180px;">Chapter</th>
                            <th class="num">Answered</th>
                            <th class="num">Chose the key</th>
                            <th class="num">Most chose</th>
                            <th class="actions no-print"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($suspects as $row): ?>
                            <tr>
                                <td class="num">#<?= (int)$row['id'] ?></td>
                                <td>
                                    <div style="max-height: 2.8em; overflow: hidden; line-height: 1.4;">
                                        <?= e(mb_substr(RichText::plain((string)$row['question']), 0, 200)) ?>
                                    </div>
                                </td>
                                <td><?= e($row['chapter_name'] ?: '—') ?></td>
                                <td class="num"><?= (int)$row['answered'] ?></td>
                                <td class="num">(<?= e(OptionStats::letters((string)$row['correct_options'])) ?>) <?= e($pct($row['key_count'], $row['answered'])) ?></td>
                                <td class="num"><strong>(<?= e(OptionStats::letters($row['top'])) ?>) <?= e($pct($row['top_count'], $row['answered'])) ?></strong></td>
                                <td class="actions no-print">
                                    <a class="btn btn-sm" href="<?= e(url('qbank/question_edit.php?id=' . (int)$row['id'])) ?>" target="_blank" rel="noopener">Open</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <div class="panel">
        <div class="panel-head">Questions most students get wrong</div>
        <div class="panel-body">
            <p class="hint">
                Only questions given to at least <?= REPORT_MIN_SEEN ?> students. A question nearly everybody gets
                wrong is either hard or has the wrong answer on record — worth opening to check which.
            </p>
        </div>
        <?php if (!$hardest): ?>
            <div class="panel-body">
                <p class="hint">No question has been given to <?= REPORT_MIN_SEEN ?> or more students in this period yet.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width: 70px;">ID</th>
                            <th>Question</th>
                            <th style="width: 180px;">Chapter</th>
                            <th class="num">Given to</th>
                            <th class="num">Right</th>
                            <th class="num">Wrong</th>
                            <th class="num">Blank</th>
                            <th>Answers chosen</th>
                            <th class="actions no-print"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($hardest as $row):
                            $ch = $choices[(int)$row['id']] ?? null;
                            $key = OptionStats::normalise((string)$row['correct_options']);
                        ?>
                            <tr>
                                <td class="num">#<?= (int)$row['id'] ?></td>
                                <td>
                                    <div style="max-height: 2.8em; overflow: hidden; line-height: 1.4;">
                                        <?= e(mb_substr(RichText::plain((string)$row['question']), 0, 200)) ?>
                                    </div>
                                </td>
                                <td><?= e($row['chapter_name'] ?: '—') ?></td>
                                <td class="num"><?= (int)$row['seen'] ?></td>
                                <td class="num"><strong><?= e($pct($row['correct'], $row['seen'])) ?></strong></td>
                                <td class="num"><?= e($pct($row['wrong'], $row['seen'])) ?></td>
                                <td class="num"><?= e($pct($row['skipped'], $row['seen'])) ?></td>
                                <td class="option-spread">
                                    <?php if ($row['question_type'] === 'numerical' || $ch === null): ?>
                                        <span class="hint">—</span>
                                    <?php else: ?>
                                        <?php foreach (array_slice($ch['counts'], 0, 4, true) as $ans => $n): ?>
                                            <span class="<?= (string)$ans === $key ? 'pill pill-ok' : 'pill' ?>"
                                                  title="<?= (string)$ans === $key ? 'The key' : '' ?>">(<?= e(OptionStats::letters((string)$ans)) ?>) <?= e($pct($n, $ch['answered'])) ?><?= (string)$ans === $key ? ' ✓' : '' ?></span>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </td>
                                <td class="actions no-print">
                                    <a class="btn btn-sm" href="<?= e(url('qbank/question_edit.php?id=' . (int)$row['id'])) ?>" target="_blank" rel="noopener">Open</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="panel">
        <div class="panel-head">Students</div>
        <div class="panel-body">
            <p class="hint">
                Grouped by name and phone number as typed, because there is no student login. The same student
                spelling their name two ways appears twice.<?= count($students) === 100 ? ' Showing the 100 most recent; the download has every test.' : '' ?>
            </p>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Phone</th>
                        <th class="num">Tests</th>
                        <th class="num">Average</th>
                        <th class="num">Best</th>
                        <th>Last test</th>
                        <th class="actions no-print"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($students as $row): ?>
                        <tr>
                            <td><?= e($row['student_name']) ?></td>
                            <td><?= e($row['phone'] ?: '—') ?></td>
                            <td class="num"><?= (int)$row['attempts'] ?></td>
                            <td class="num"><?= e($one($row['avg_pct'])) ?></td>
                            <td class="num"><?= e($one($row['best_pct'])) ?></td>
                            <td><?= e(fmt_datetime($row['last_at'])) ?></td>
                            <td class="actions no-print">
                                <a class="btn btn-sm" href="<?= e(url('admin/attempts.php?q=' . urlencode((string)$row['student_name']))) ?>">Their tests</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
