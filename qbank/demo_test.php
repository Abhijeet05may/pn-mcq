<?php
/**
 * A demo test for staff: up to 25 random questions from the list as it
 * is filtered (Questions or AI questions), on the students' own test
 * screen, marked on hand-in and shown with the answers and solutions.
 *
 * Nothing is written to the database. The paper and its result live in
 * this staff session only; the test engine runs in demo mode, so it sends no
 * saves and keeps nothing on the device. Marking is still done here,
 * from the stored key, never in the browser.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

const DEMO_SIZE = 25;
const DEMO_SECONDS_EACH = 120;

/** How a demo marks each type: as JEE Main does, multiple correct as JEE Advanced. */
const DEMO_MARKING = [
    'single'    => ['marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0, 'partial_scheme' => 'none'],
    'passage'   => ['marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0, 'partial_scheme' => 'none'],
    'multiple'  => ['marks_correct' => 4, 'marks_wrong' => -2, 'marks_unattempted' => 0, 'partial_scheme' => 'jee_adv_partial'],
    'numerical' => ['marks_correct' => 4, 'marks_wrong' => 0, 'marks_unattempted' => 0, 'partial_scheme' => 'none'],
];

/** The list the demo came from, with its filters; only the list's own names are carried. */
function demo_back(string $list, string $filters): string
{
    parse_str($filters, $f);
    $f = array_intersect_key($f, array_flip(['q', 'chapter_id', 'category', 'type', 'difficulty', 'visible', 'problem', 'source', 'import']));
    $f = array_filter($f, static fn($v): bool => is_scalar($v) && (string)$v !== '');
    return ($list === 'ai' ? 'qbank/ai_questions.php' : 'qbank/questions.php') . ($f ? '?' . http_build_query($f) : '');
}

/** The paper's questions in paper order, each with its demo marking. */
function demo_questions(array $ids): array
{
    if (!$ids) {
        return [];
    }
    $rows = [];
    foreach (Db::all('SELECT * FROM questions WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $r) {
        $rows[(int)$r['id']] = $r + ['section_id' => 0, 'section_name' => 'Demo test'] + (DEMO_MARKING[$r['question_type']] ?? DEMO_MARKING['single']);
    }
    // A question deleted since the demo began simply drops out.
    return array_values(array_filter(array_map(static fn($id) => $rows[$id] ?? null, $ids)));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // ---- hand-in: mark from the stored key, keep the result in the session only
    if (isset($_POST['items'])) {
        $demo = $_SESSION['demo_test'] ?? null;
        if (!$demo) {
            flash('That demo test has already ended.', 'info');
            redirect('qbank/questions.php');
        }
        $given = [];
        foreach ((array)json_decode((string)$_POST['items'], true) as $it) {
            if (is_array($it) && isset($it['q'])) {
                $given[(int)$it['q']] = mb_substr((string)($it['a'] ?? ''), 0, 40);
            }
        }
        $rows = [];
        $total = 0.0;
        $counts = [Scorer::CORRECT => 0, Scorer::PARTIAL => 0, Scorer::WRONG => 0, Scorer::UNATTEMPTED => 0];
        foreach (demo_questions($demo['ids']) as $q) {
            $answer = $given[(int)$q['id']] ?? '';
            $m = Scorer::mark($q, $q, $answer);
            $total += $m['marks'];
            $counts[$m['result']]++;
            $rows[] = ['id' => (int)$q['id'], 'answer' => $answer, 'marks' => $m['marks'], 'result' => $m['result']];
        }
        $_SESSION['demo_result'] = ['rows' => $rows, 'total' => $total, 'max' => 4 * count($rows), 'counts' => $counts,
            'list' => $demo['list'], 'filters' => $demo['filters'], 'seconds' => time() - $demo['started']];
        unset($_SESSION['demo_test']);
        redirect('qbank/demo_test.php?result=1');
    }

    // ---- start: random questions from the list as filtered
    $list = ($_POST['list'] ?? '') === 'ai' ? 'ai' : '';
    $filters = (string)($_POST['filters'] ?? '');
    parse_str($filters, $g);
    $sources = ['manual', 'docx', 'ai'];
    [$where, $params] = Question::listWhere([
        'q'          => trim((string)($g['q'] ?? '')),
        'chapter_id' => (int)($g['chapter_id'] ?? 0),
        'subject_id' => (int)($g['subject_id'] ?? 0),
        'category'   => trim((string)($g['category'] ?? '')),
        'type'       => trim((string)($g['type'] ?? '')),
        'difficulty' => trim((string)($g['difficulty'] ?? '')),
        'topic'      => (int)($g['chapter_id'] ?? 0) > 0 && preg_match('/^(none|\d+)$/', (string)($g['topic'] ?? '')) ? (string)$g['topic'] : '',
        'verified'   => in_array($g['verified'] ?? '', ['yes', 'no', 'back'], true) ? (string)$g['verified'] : '',
        'visible'    => trim((string)($g['visible'] ?? '')),
        'problem'    => in_array($g['problem'] ?? '', ['1', 'aifix', 'aiflag', 'latex'], true) ? (string)$g['problem'] : '',
        'source'     => $list === 'ai' ? 'ai' : (in_array($g['source'] ?? '', $sources, true) ? (string)$g['source'] : ''),
        'import'     => (int)($g['import'] ?? 0),
        'results'    => in_array($g['results'] ?? '', ['doubt', 'level', 'weak', 'sat', 'unsat'], true) ? (string)$g['results'] : '',
    ]);
    $ids = array_map('intval', array_column(Db::all(
        "SELECT q.id FROM questions q LEFT JOIN chapters c ON q.chapter_id = c.id WHERE $where ORDER BY RAND() LIMIT " . DEMO_SIZE, $params), 'id'));
    if (!$ids) {
        flash('No questions match the filters, so there is nothing to put in a demo test.', 'error');
        redirect(demo_back($list, $filters));
    }
    $_SESSION['demo_test'] = ['ids' => $ids, 'started' => time(), 'seconds' => DEMO_SECONDS_EACH * count($ids), 'list' => $list, 'filters' => $filters];
    unset($_SESSION['demo_result']);
    redirect('qbank/demo_test.php');
}

// ---- the result --------------------------------------------------------------
if (isset($_GET['result'])) {
    $res = $_SESSION['demo_result'] ?? null;
    if (!$res) {
        redirect('qbank/questions.php');
    }
    $byId = [];
    foreach (demo_questions(array_column($res['rows'], 'id')) as $q) {
        $byId[(int)$q['id']] = $q;
    }
    $passages = Attempt::passages(array_values($byId));
    $back = demo_back($res['list'], $res['filters']);
    $resultLabel = [Scorer::CORRECT => 'Correct', Scorer::PARTIAL => 'Partly right', Scorer::WRONG => 'Wrong', Scorer::UNATTEMPTED => 'Not answered'];
    $resultPill = [Scorer::CORRECT => 'pill-ok', Scorer::PARTIAL => 'pill-warn', Scorer::WRONG => 'pill-danger', Scorer::UNATTEMPTED => ''];
    $fmt = static fn(float $n): string => rtrim(rtrim(number_format($n, 2), '0'), '.');

    $pageTitle = 'Demo test result';
    $area = AREA_QBANK;
    $navKey = $res['list'] === 'ai' ? 'ai-questions' : 'questions';
    require __DIR__ . '/../includes/header.php';
    ?>
    <div class="notice notice-info">A demo for staff: nothing was saved, and no student sees this result.</div>

    <div class="panel">
        <div class="panel-head panel-head-split">
            <span>Score <?= e($fmt($res['total'])) ?> out of <?= (int)$res['max'] ?></span>
            <span class="pill"><?= (int)floor($res['seconds'] / 60) ?> min <?= (int)($res['seconds'] % 60) ?> s</span>
        </div>
        <div class="panel-body">
            <p style="margin-top: 0;">
                <?= (int)$res['counts'][Scorer::CORRECT] ?> correct · <?= (int)$res['counts'][Scorer::PARTIAL] ?> partly right ·
                <?= (int)$res['counts'][Scorer::WRONG] ?> wrong · <?= (int)$res['counts'][Scorer::UNATTEMPTED] ?> not answered
            </p>
            <p class="hint">Marking used: one correct option and passage +4 / −1; more than one correct +4 / −2 with JEE Advanced partial marks; numerical +4 / 0.</p>
            <div style="display: flex; gap: var(--space-2); flex-wrap: wrap;">
                <a class="btn" href="<?= e(url($back)) ?>">Back to the list</a>
                <form method="post" action="demo_test.php" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="list" value="<?= e($res['list']) ?>">
                    <input type="hidden" name="filters" value="<?= e($res['filters']) ?>">
                    <button type="submit" class="btn btn-primary">Another demo test</button>
                </form>
            </div>
        </div>
    </div>

    <?php foreach ($res['rows'] as $i => $r):
        $q = $byId[$r['id']] ?? null;
        if (!$q) continue;
        $key = parse_options((string)$q['correct_options']);
        $mine = parse_options($r['answer']); ?>
        <article class="panel review-q">
            <div class="panel-head review-head">
                <span>Q<?= $i + 1 ?> · <a href="question_edit.php?id=<?= (int)$q['id'] ?>">#<?= (int)$q['id'] ?></a> · <?= e(ucfirst($q['difficulty'])) ?> · <?= e($q['question_type']) ?></span>
                <span class="pill <?= e($resultPill[$r['result']]) ?>"><?= e($resultLabel[$r['result']]) ?> · <?= e(($r['marks'] > 0 ? '+' : '') . $fmt((float)$r['marks'])) ?></span>
            </div>
            <div class="panel-body tex">
                <?php if (!empty($q['passage_id']) && isset($passages[(int)$q['passage_id']])): ?>
                    <div class="q-preview-passage"><?= rich((string)$passages[(int)$q['passage_id']]['content'], true) ?></div>
                <?php endif; ?>
                <div class="review-text"><?= rich((string)$q['question'], true) ?></div>
                <?php if ($q['image']): ?><img src="<?= e(image_url($q['image'])) ?>" alt="Figure" class="q-preview-img"><?php endif; ?>
                <?php if ($q['question_type'] === 'numerical'): ?>
                    <p>Your answer: <strong><?= $r['answer'] === '' ? '—' : e($r['answer']) ?></strong> · Correct: <strong><?= e(Question::answerLabel($q)) ?></strong></p>
                <?php else: ?>
                    <ul class="review-options">
                        <?php for ($o = 1; $o <= MAX_OPTIONS; $o++):
                            $t = trim((string)($q["option$o"] ?? ''));
                            $img = $q["option{$o}_image"] ?? null;
                            if ($t === '' && !$img) continue; ?>
                            <li class="review-option <?= in_array($o, $key, true) ? 'is-correct' : '' ?>">
                                <span class="opt-letter"><?= e(option_letter($o)) ?></span>
                                <span class="opt-body"><?= rich($t, true) ?><?php if ($img): ?><img src="<?= e(image_url($img)) ?>" alt="" class="q-preview-img"><?php endif; ?></span>
                                <span class="opt-tags">
                                    <?php if (in_array($o, $key, true)): ?><span class="tag tag-ok">Key</span><?php endif; ?>
                                    <?php if (in_array($o, $mine, true)): ?><span class="tag">Your answer</span><?php endif; ?>
                                </span>
                            </li>
                        <?php endfor; ?>
                    </ul>
                <?php endif; ?>
                <?php if (trim((string)$q['solution']) !== '' || $q['solution_image']): ?>
                    <details class="solution-box">
                        <summary>Solution</summary>
                        <div style="margin-top: var(--space-2);"><?= rich((string)$q['solution'], true) ?></div>
                        <?php if ($q['solution_image']): ?><img src="<?= e(image_url($q['solution_image'])) ?>" alt="Solution figure" class="q-preview-img"><?php endif; ?>
                    </details>
                <?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>

    <link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
    <script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
    <script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
    <script src="<?= e(asset_url('assets/js/rich-text.js')) ?>"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.tex').forEach(function (el) { window.RichText.math(el); });
    });
    </script>
    <?php
    require __DIR__ . '/../includes/footer.php';
    exit;
}

// ---- the test --------------------------------------------------------------------
$demo = $_SESSION['demo_test'] ?? null;
$questions = $demo ? demo_questions($demo['ids']) : [];
if (!$questions) {
    flash('Start a demo test from the Questions or AI questions page.', 'info');
    redirect('qbank/questions.php');
}

$sections = QuizScreen::sections($questions, Attempt::passages($questions));
$quizData = [
    'attemptId'   => 0,
    'secondsLeft' => max(0, $demo['started'] + $demo['seconds'] - time()),
    'tabSwitches' => 0,
    'answers'     => [],
    'demo'        => true,
];
$candidateName = (string)(Auth::user()['name'] ?? 'Staff') . ' (demo)';
$submitAction = 'demo_test.php';
$screenTitle = 'Demo test';
$demoNotice = 'Demo test: a preview of the students\' screen with ' . count($questions) . ' random questions. Nothing is saved. '
    . '<a href="' . e(url(demo_back($demo['list'], $demo['filters']))) . '">Leave the demo</a>';
require __DIR__ . '/../includes/quiz_screen.php';
