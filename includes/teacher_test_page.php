<?php
/**
 * One class test or DPP of a teacher (lib/TeacherTest.php): build its paper
 * from the teacher's pool and the bank while it is a draft, send it, then
 * read its results (a class test's are published by the teacher; a DPP's
 * show to each student when handed in). Only its own teacher opens it.
 *
 * Drawn by teacher/test.php ($pageKind 'test') and teacher/dpp_paper.php
 * ($pageKind 'dpp'), each of which has already checked the sign-in, its
 * Control access part and its Control Panel feature. A paper of the other
 * kind is sent to its own page.
 */
declare(strict_types=1);

require_once __DIR__ . '/chapter_options.php';
require_once __DIR__ . '/popup.php';

$pageKind = ($pageKind ?? 'test') === 'dpp' ? 'dpp' : 'test';
$isDpp = $pageKind === 'dpp';
$self = $isDpp ? 'dpp_paper.php' : 'test.php';
$listPath = $isDpp ? 'teacher/dpp.php' : 'teacher/tests.php';
$word = $isDpp ? 'DPP' : 'test';

$me = Auth::user();
$tid = (int)$me['id'];
$id = (int)($_GET['id'] ?? 0);
try {
    $test = TeacherTest::own($tid, $id);
} catch (InvalidArgumentException $e) {
    flash($e->getMessage(), 'error');
    redirect($listPath);
}
if (TeacherTest::kindOf($test) !== $pageKind) {
    redirect(TeacherTest::teacherPage($test));
}
$errors = [];
$batches = array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['is_active'] === 1);
$form = TeacherTest::form($test);
$back = 'teacher/' . $self . '?id=' . $id;
// Each batch's students, for "Only some students" (migration 067).
$rosters = [];
foreach ($batches as $b) {
    $rosters[(int)$b['id']] = ['name' => (string)$b['name'], 'students' => Batch::members((int)$b['id'])];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        switch ($action) {
            case 'details':
                $form = array_merge($form, array_intersect_key($_POST, $form), [
                    'kind' => $pageKind,
                    'multi_partial' => empty($_POST['multi_partial']) ? 0 : 1,
                    'shuffle' => empty($_POST['shuffle']) ? 0 : 1,
                    'batch_ids' => array_map('intval', (array)($_POST['batch_ids'] ?? [])),
                    'student_ids' => array_map('intval', (array)($_POST['student_ids'] ?? [])),
                ]);
                TeacherTest::save($tid, $form, $id);
                flash('Saved.');
                redirect($back);
            case 'add_pool':
                $n = TeacherTest::addPool($tid, $id, (array)($_POST['pool'] ?? []));
                flash($n ? $n . ' question' . ($n === 1 ? '' : 's') . ' added.' : 'Nothing new was added.');
                redirect($back . '#paper');
            case 'add_bank':
                $n = TeacherTest::addBank($tid, $id, (int)($_POST['chapter_id'] ?? 0), (string)($_POST['type'] ?? ''), (string)($_POST['level'] ?? ''), (int)($_POST['count'] ?? 0), (int)($_POST['topic_id'] ?? 0));
                flash($n ? $n . ' question' . ($n === 1 ? '' : 's') . ' added from the bank.' : 'The bank has no more questions of that kind in that chapter.', $n ? 'success' : 'error');
                redirect($back . '#paper');
            case 'remove':
                TeacherTest::removeItem($tid, $id, (int)($_POST['item'] ?? 0));
                redirect($back . '#paper');
            case 'send':
                TeacherTest::send($tid, $id);
                flash('Sent. The students of ' . TeacherTest::batchNames($id) . ' see it under ' . ($isDpp ? 'DPP' : 'Class tests') . '.');
                redirect($back);
            case 'cancel':
                $done = TeacherTest::cancel($tid, $id);
                flash($done === 'deleted' ? 'Draft deleted.' : ($isDpp ? 'DPP cancelled.' : 'Test cancelled.'));
                redirect($done === 'deleted' ? $listPath : $back);
            case 'publish':
                $n = TeacherTest::publish($me, $id);
                flash('Results published. ' . $n . ' student' . ($n === 1 ? '' : 's') . ' can now see their marks and answers.');
                redirect($back . '#results');
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
    $test = TeacherTest::own($tid, $id);
}

$state = TeacherTest::state($test);
$isDraft = $test['status'] === 'draft';
$items = TeacherTest::items($id);
$counts = TeacherTest::counts($items);
$chapters = TeacherTest::chapters($tid);
// The bank picker: only chapters with questions to give, and how many (2.11.2).
$bankChapters = $isDraft ? array_map(static fn(array $c): array => ['name' => $c['name'] . ' (' . number_format((int)$c['bank_count']) . ')'] + $c, TeacherTest::bankChapters($tid)) : [];
// Topics of those chapters, for a topic-wise pick (migration 061).
$topics = [];
if ($bankChapters && Question::topicReady()) {
    $topics = Db::all('SELECT t.id, t.name, c.name AS chapter_name FROM topics t JOIN chapters c ON c.id = t.chapter_id WHERE t.chapter_id IN (' . implode(',', array_map('intval', array_column($bankChapters, 'id'))) . ') ORDER BY c.name, t.sort_order, t.name');
}
$stateLabel = ['draft' => 'Draft: no student sees it', 'cancelled' => 'Cancelled', 'upcoming' => 'Sent: opens later', 'open' => 'Open now', 'closed' => 'Closed'];
// Pages of class tests, offered on a DPP only while the teacher may open them.
$canWrite = Features::on('class_tests') && StaffAccess::allowsPage('teacher/question_edit.php');
$canKey = Features::on('class_tests') && StaffAccess::allowsPage('teacher/test_key.php');

if ($isDraft) {
    $poolChapter = (int)($_GET['pchapter'] ?? 0);
    $inPaper = array_map('intval', array_filter(array_column($items, 'pool_question_id')));
    $pool = array_values(array_filter(TeacherTest::pool($tid, $poolChapter),
        static fn($q) => !in_array((int)$q['id'], $inPaper, true) && !($isDpp && $q['question_type'] === 'subjective')));
}
if ($test['status'] === 'sent') {
    $roster = TeacherTest::roster($test);
    // A test for several batches: its results one batch at a time (ranks stay the whole test's).
    $resultBatches = [];
    foreach (TeacherTest::batchIds($id) as $rbId) {
        if (isset($rosters[$rbId])) {
            $resultBatches[$rbId] = $rosters[$rbId]['name'];
        }
    }
    $resultBatch = (int)($_GET['rb'] ?? 0);
    if (count($resultBatches) > 1 && isset($resultBatches[$resultBatch])) {
        $inBatch = array_map('intval', array_column($rosters[$resultBatch]['students'], 'id'));
        $roster = array_values(array_filter($roster, static fn($r) => in_array((int)$r['id'], $inBatch, true)));
    } else {
        $resultBatch = 0;
    }
    $sum = TeacherTest::summary($roster);
    $publishBlock = $isDpp ? null : TeacherTest::publishBlock($test);
}

$pageTitle = (string)$test['title'];
$area      = AREA_TEACHER;
$navKey    = $isDpp ? 'teacher-dpp' : 'teacher-tests';
// The details form is a window (1.94.0), open again with the reason when its save came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'details';
$formErrors = $formOpen ? $errors : [];
$formSelf = $self;
require __DIR__ . '/header.php';
?>
<?= pp_assets() ?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="document.querySelectorAll('.tt-math').forEach(function (el) { renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false }); });"></script>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<div class="panel">
    <div class="panel-body">
        <div class="tt-top">
            <div>
                <?php if ($isDpp): ?><span class="pill">DPP</span><?php endif; ?>
                <span class="pill <?= $state === 'open' ? 'pill-ok' : ($state === 'cancelled' ? 'pill-danger' : '') ?>"><?= e($stateLabel[$state] ?? $state) ?></span>
                <?php if ($test['results_at'] && !$isDpp): ?><span class="pill pill-ok">Results published</span><?php endif; ?>
                <p style="margin: 8px 0 0;"><?= e(TeacherTest::batchNames($id)) ?> · <?= e(fmt_datetime((string)$test['opens_at'])) ?> to <?= e(fmt_datetime((string)$test['closes_at'])) ?> · <?= TeacherTest::untimed($test) ? 'no time limit' : (int)$test['duration_min'] . ' minutes' ?></p>
                <p class="cell-sub" style="margin: 4px 0 0;">
                    <?= count($items) ?> question<?= count($items) === 1 ? '' : 's' ?><?php foreach ($counts as $type => $n): ?> · <?= $n ?> <?= e(mb_strtolower(TeacherTest::TYPES[$type])) ?> (<?= e(TeacherTest::marking($test, $type)) ?>)<?php endforeach; ?>
                </p>
            </div>
            <div class="tt-top-actions">
                <?php if ($isDraft || $state === 'upcoming'): ?><a class="btn" href="<?= e($self) ?>?id=<?= $id ?>&amp;open=details#pp-details" data-pp="pp-details">Change details</a><?php endif; ?>
                <?php if ($isDpp && $items): ?><a class="btn" href="<?= e(url('teacher/dpp_print.php?id=' . $id)) ?>" target="_blank" rel="noopener">Print</a><?php endif; ?>
                <?php if ($isDraft): ?>
                    <form method="post" action="<?= e($self) ?>?id=<?= $id ?>" class="inline-form" onsubmit="return confirm('Send this <?= e($word) ?> to <?= e(TeacherTest::batchNames($id)) ?>? Its questions cannot be changed after this.');">
                        <?= csrf_field() ?><input type="hidden" name="action" value="send">
                        <button type="submit" class="btn btn-primary" <?= $items ? '' : 'disabled' ?>>Send to the batches</button>
                    </form>
                    <form method="post" action="<?= e($self) ?>?id=<?= $id ?>" class="inline-form" onsubmit="return confirm('Delete this draft?');">
                        <?= csrf_field() ?><input type="hidden" name="action" value="cancel">
                        <button type="submit" class="btn btn-danger">Delete draft</button>
                    </form>
                <?php elseif ($test['status'] === 'sent' && !$sum['sat'] && !Db::value('SELECT 1 FROM quiz_attempts WHERE teacher_test_id = ? LIMIT 1', [$id])): ?>
                    <form method="post" action="<?= e($self) ?>?id=<?= $id ?>" class="inline-form" onsubmit="return confirm('Cancel this <?= e($word) ?>? Students will no longer see it.');">
                        <?= csrf_field() ?><input type="hidden" name="action" value="cancel">
                        <button type="submit" class="btn btn-danger">Cancel the <?= e($word) ?></button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($isDraft || $state === 'upcoming'): ?>
    <?= pp_open('details', 'Change details', $isDraft ? 'Title, times, batches and marking, until it is sent.' : 'Title, instructions and times may change until it opens.', $formOpen, $isDraft ? 'xwide' : 'wide') ?>
    <?php $editing = $test; require __DIR__ . '/teacher_test_form.php'; ?>
    <?= pp_close() ?>
<?php endif; ?>

<?php if ($test['status'] === 'sent'): ?>
    <div class="panel" id="results">
        <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
            <span><?= $isDpp ? 'Who has done it' : 'Results' ?></span>
            <?php if ($isDpp): ?>
                <span class="cell-sub">Each student sees their marks and solutions when they hand it in.</span>
            <?php elseif (!$test['results_at']): ?>
                <?php if ($publishBlock === null): ?>
                    <form method="post" action="<?= e($self) ?>?id=<?= $id ?>" class="inline-form" onsubmit="return confirm('Publish the results? Every student sees their marks and answers, and is emailed.');">
                        <?= csrf_field() ?><input type="hidden" name="action" value="publish">
                        <button type="submit" class="btn btn-primary btn-sm">Publish results</button>
                    </form>
                <?php else: ?>
                    <span class="cell-sub"><?= e($publishBlock) ?></span>
                <?php endif; ?>
            <?php else: ?>
                <span class="cell-sub">Published <?= e(fmt_datetime((string)$test['results_at'])) ?></span>
            <?php endif; ?>
        </div>
        <div class="panel-body">
            <?php if (count($resultBatches) > 1): ?>
                <p style="margin: 0 0 12px; display: flex; gap: 6px; flex-wrap: wrap;" aria-label="Batch">
                    <a class="btn btn-sm<?= $resultBatch === 0 ? ' btn-primary' : '' ?>" href="<?= e($self) ?>?id=<?= $id ?>#results"<?= $resultBatch === 0 ? ' aria-current="page"' : '' ?>>Every batch</a>
                    <?php foreach ($resultBatches as $rbId => $rbName): ?>
                        <a class="btn btn-sm<?= $resultBatch === $rbId ? ' btn-primary' : '' ?>" href="<?= e($self) ?>?id=<?= $id ?>&amp;rb=<?= $rbId ?>#results"<?= $resultBatch === $rbId ? ' aria-current="page"' : '' ?>><?= e($rbName) ?></a>
                    <?php endforeach; ?>
                </p>
            <?php endif; ?>
            <div style="display: flex; gap: 24px; flex-wrap: wrap;">
                <div><div class="cell-sub"><?= $isDpp ? 'Done' : 'Sat it' ?></div><b style="font-size: 22px;"><?= $sum['sat'] ?> / <?= $sum['students'] ?></b></div>
                <div><div class="cell-sub">Average</div><b style="font-size: 22px;"><?= $sum['avg'] !== null ? e(TeacherTest::num(round($sum['avg'], 1))) . ' / ' . e(TeacherTest::num($sum['max'])) : '—' ?></b></div>
                <div><div class="cell-sub">Top score</div><b style="font-size: 22px;"><?= $sum['top'] !== null ? e(TeacherTest::num($sum['top'])) : '—' ?></b></div>
            </div>
            <?php if (!$test['results_at']): ?><p class="cell-sub" style="margin-bottom: 0;">Students see none of their marks until you publish.</p><?php endif; ?>
            <?php if (!$isDpp && ($written = TeacherTest::writtenQuestions($test))): $waiting = TeacherTest::pendingCount($id); ?>
                <p style="margin: 12px 0 0;"><a class="btn btn-sm <?= $waiting ? 'btn-primary' : '' ?>" href="<?= e(url('teacher/test_check.php?id=' . $id)) ?>">Check written answers</a>
                    <span class="cell-sub"><?= $waiting ? $waiting . ' waiting for marks; results can be published once all are checked.' : 'Every written answer handed in so far is checked.' ?></span></p>
            <?php endif; ?>
        </div>
        <?php if ($roster): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th><?= !empty($resultBatch) ? 'Rank in the test' : 'Rank' ?></th><th>Student</th><th>Paper</th><th>Score</th><th>Right / wrong / blank</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($roster as $r): ?>
                        <tr>
                            <td><?= $r['rank'] !== null ? (int)$r['rank'] : '<span class="cell-sub">—</span>' ?></td>
                            <td class="cell-main"><?= e((string)$r['name']) ?><?php if ($r['roll_no']): ?> <span class="cell-sub"><?= e((string)$r['roll_no']) ?></span><?php endif; ?></td>
                            <td><?php if ($r['status'] === null): ?><span class="cell-sub">Not started</span><?php elseif ($r['status'] === 'in_progress'): ?><span class="pill pill-warn"><?= $isDpp ? 'Doing it' : 'Sitting it' ?></span><?php else: ?><?= e(fmt_datetime((string)$r['submitted_at'])) ?><?php endif; ?></td>
                            <td><?= $r['rank'] !== null ? '<b>' . e(TeacherTest::num((float)$r['score'])) . '</b> / ' . e(TeacherTest::num((float)$r['max_score'])) : '' ?><?php if ((int)($r['to_check'] ?? 0) > 0): ?> <span class="pill pill-warn"><?= (int)$r['to_check'] ?> to check</span><?php endif; ?></td>
                            <td><?= $r['rank'] !== null ? (int)$r['correct_count'] . ' / ' . (int)$r['wrong_count'] . ' / ' . max(0, (int)$r['total_questions'] - (int)$r['attempted_count']) : '' ?></td>
                            <td class="actions"><?php if ($r['rank'] !== null && Teacher::attempt($tid, (int)$r['attempt_id'])): ?><a class="btn btn-sm" href="<?= e(url('teacher/attempt.php?id=' . (int)$r['attempt_id'])) ?>">Paper</a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php // Students' challenges of a key, waiting for this teacher (lib/KeyChallenge.php).
    if (!$isDpp && ($waitingChallenges = KeyChallenge::grouped('test', $id))): ?>
        <div class="panel">
            <div class="panel-head">Keys challenged by students</div>
            <div class="panel-body">
                <?php foreach ($waitingChallenges as $c): ?>
                    <p style="margin: 0 0 var(--space-2);">Question #<?= (int)$c['question_id'] ?>: <?= (int)$c['count'] ?> challenge<?= $c['count'] === 1 ? '' : 's' ?>
                        <a class="btn btn-sm btn-primary" href="<?= e(url('teacher/test_key.php?id=' . $id . '&q=' . (int)$c['question_id'])) ?>">Answer</a></p>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php // Question by question, from the papers handed in (lib/ItemStats.php): counts only.
    $closedIds = array_map(static fn($r) => (int)$r['attempt_id'], array_filter($roster, static fn($r) => $r['rank'] !== null));
    $testStats = $closedIds ? ItemStats::forAttempts($closedIds) : [];
    if ($testStats):
        require_once __DIR__ . '/item_stats_view.php'; ?>
        <details class="panel" id="by-question">
            <summary class="panel-head" style="cursor: pointer;">Question by question: what the <?= count($closedIds) ?> paper<?= count($closedIds) === 1 ? '' : 's' ?> handed in say</summary>
            <div class="panel-body tt-math">
                <?php $n = 0; foreach ($items as $it):
                    $qid = (int)($it['question_id'] ?? 0);
                    if (!$qid || !isset($testStats[$qid]) || !$it['q']) continue;
                    $n++; ?>
                    <div style="margin-bottom: var(--space-4);">
                        <strong>Q<?= $n ?>.</strong> <?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', RichText::plain((string)$it['q']['question'])) ?? '', 0, 160, '…')) ?>
                        <?php if ($canKey && Rescore::ready() && $it['q']['question_type'] !== 'subjective'): ?>
                            <a class="btn btn-sm" href="<?= e(url('teacher/test_key.php?id=' . $id . '&q=' . $qid)) ?>">Key…</a>
                        <?php endif; ?>
                        <?= item_stats_box($it['q'], $testStats[$qid], 'test') ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>
<?php endif; ?>

<div class="panel" id="paper">
    <div class="panel-head">The paper</div>
    <?php if (!$items): ?>
        <div class="panel-body"><span class="cell-sub">No questions yet. Add some below.</span></div>
    <?php else: ?>
        <?php $paperItems = $items; $paperRemove = $isDraft ? $id : null; $paperAction = $self . '?id=' . $id; require __DIR__ . '/teacher_test_paper.php'; ?>
    <?php endif; ?>
</div>

<?php if ($isDraft): ?>
    <div class="panel" id="pool">
        <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
            <span>Add from your questions</span>
            <?php if ($canWrite): ?><a class="btn btn-sm" href="<?= e(url('teacher/question_edit.php')) ?>">Write a question</a><?php endif; ?>
        </div>
        <div class="panel-body">
            <form method="get" action="<?= e($self) ?>" class="field-row" style="align-items: flex-end;">
                <input type="hidden" name="id" value="<?= $id ?>">
                <div class="form-group grow-2">
                    <label class="form-label" for="p-ch">Chapter</label>
                    <select id="p-ch" name="pchapter" class="form-control" onchange="this.form.submit()">
                        <option value="0">Every chapter</option>
                        <?= chapter_options($chapters, $poolChapter, 'grouped') ?>
                    </select>
                </div>
                <noscript><div class="form-group"><button type="submit" class="btn">Show</button></div></noscript>
            </form>
            <?php if (!$pool): ?>
                <span class="cell-sub">No questions of yours to add<?= $poolChapter ? ' in this chapter' : '' ?>.</span>
            <?php else: ?>
                <form method="post" action="<?= e($self) ?>?id=<?= $id ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="add_pool">
                    <div class="tt-pool tt-math">
                        <?php foreach ($pool as $q): ?>
                            <label class="tt-pool-row">
                                <input type="checkbox" name="pool[]" value="<?= (int)$q['id'] ?>">
                                <span><?= e(mb_strimwidth(RichText::plain((string)$q['question']), 0, 160, '…')) ?>
                                    <span class="cell-sub" style="display: block;"><?= e(TeacherTest::TYPES[$q['question_type']]) ?> · <?= e((string)$q['chapter_name']) ?> · <?= e(TeacherTest::LEVELS[$q['difficulty']] ?? '') ?><?= ($q['source'] ?? '') === 'ai' ? ' · written by the AI' : '' ?></span></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <button type="submit" class="btn btn-primary" style="margin-top: 10px;">Add the ticked questions</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Add from the question bank</div>
        <div class="panel-body">
            <form method="post" action="<?= e($self) ?>?id=<?= $id ?>" class="field-row" style="align-items: flex-end;">
                <?= csrf_field() ?><input type="hidden" name="action" value="add_bank">
                <div class="form-group grow-2">
                    <label class="form-label" for="b-ch">Chapter</label>
                    <select id="b-ch" name="chapter_id" class="form-control" required>
                        <option value="">Choose</option>
                        <?= chapter_options($bankChapters, 0, 'grouped') ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="b-type">Kind</label>
                    <select id="b-type" name="type" class="form-control">
                        <option value="">Any</option>
                        <?php foreach (array_intersect_key(TeacherTest::TYPES, array_flip(TeacherTest::BANK_TYPES)) as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="b-level">Level</label>
                    <select id="b-level" name="level" class="form-control">
                        <option value="">Any</option>
                        <?php foreach (TeacherTest::LEVELS as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <?php if ($topics): ?>
                    <div class="form-group">
                        <label class="form-label" for="b-topic">Topic</label>
                        <select id="b-topic" name="topic_id" class="form-control">
                            <option value="0">Any</option>
                            <?php foreach ($topics as $tp): ?><option value="<?= (int)$tp['id'] ?>"><?= e((string)$tp['chapter_name'] . ': ' . $tp['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <div class="form-group">
                    <label class="form-label" for="b-n">How many</label>
                    <input type="number" id="b-n" name="count" class="form-control" min="1" max="<?= TeacherTest::MAX_BANK_PICK ?>" value="5" required>
                </div>
                <div class="form-group"><button type="submit" class="btn">Add at random</button></div>
            </form>
            <p class="cell-sub" style="margin-bottom: 0;">Picked at random from the bank, never one already in the paper. A topic must be of the chosen chapter. Remove any you do not want and add again.</p>
        </div>
    </div>
<?php endif; ?>

<style>
    .tt-top { display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; align-items: flex-start; }
    .tt-top-actions { display: flex; gap: 8px; flex-wrap: wrap; }
    .tt-pool { display: grid; gap: 4px; max-height: 420px; overflow: auto; border: 1px solid var(--border); border-radius: var(--radius); padding: 6px; }
    .tt-pool-row { display: flex; gap: 10px; align-items: flex-start; padding: 6px 8px; border-radius: var(--radius); cursor: pointer; }
    .tt-pool-row:hover { background: var(--surface-sunken); }
    .tt-pool-row input { margin-top: 4px; }
</style>

<?php require __DIR__ . '/footer.php'; ?>
