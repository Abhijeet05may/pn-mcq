<?php
/**
 * Checking a class test's written answers (lib/TeacherTest.php, migration
 * 053, decision F27), shared by teacher/test_check.php and
 * admin/teacher_test_check.php. The page has signed the person in and set:
 *   $checkPage  its own path ('teacher/test_check.php')
 *   $filePage   where a photo is opened ('teacher/answer_file.php')
 *   $testPage   the test's own page ('teacher/test.php')
 *   $area, $navKey for the header.
 * Names and roll numbers only, never a phone or email (F8).
 */
$me = Auth::user();
$testId = (int)($_GET['id'] ?? 0);
$test = TeacherTest::find($testId);
if (!$test || $test['status'] !== 'sent' || !TeacherTest::mayManage($me, $test)) {
    flash('That test is not one you can check.', 'error');
    redirect(dirname($checkPage) === 'admin' ? 'admin/teacher_tests.php' : 'teacher/tests.php');
}
$written = TeacherTest::writtenQuestions($test);
$qid = (int)($_GET['q'] ?? ($written[0]['question_id'] ?? 0));
$current = null;
foreach ($written as $w) {
    if ((int)$w['question_id'] === $qid) {
        $current = $w;
    }
}
$errors = [];
$self = $checkPage . '?id=' . $testId . '&q=' . $qid;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $current) {
    csrf_check();
    $saved = 0;
    foreach ((array)($_POST['marks'] ?? []) as $attemptId => $marks) {
        $marks = trim((string)$marks);
        if ($marks === '') {
            continue;
        }
        try {
            TeacherTest::check($me, $test, (int)$attemptId, $qid, $marks, (string)($_POST['feedback'][$attemptId] ?? ''));
            $saved++;
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    }
    if (!$errors) {
        flash($saved ? 'Marks saved for ' . $saved . ' answer' . ($saved === 1 ? '' : 's') . '.' : 'No marks were typed in.', $saved ? 'success' : 'error');
        redirect($self);
    }
}

$answers = $current ? TeacherTest::answersTo($test, $qid) : [];
$q = $current ? Db::one('SELECT * FROM questions WHERE id = ?', [$qid]) : null;
$pageTitle = 'Check: ' . $test['title'];
require __DIR__ . '/header.php';
?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="document.querySelectorAll('.tt-math').forEach(function (el) { renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}], throwOnError: false }); });"></script>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<p style="margin-top: 0;"><a href="<?= e(url($testPage . '?id=' . $testId)) ?>">&lsaquo; Back to the test</a></p>

<?php if (!$written): ?>
    <div class="panel"><div class="panel-body"><span class="cell-sub">This test has no written questions.</span></div></div>
<?php else: ?>
    <div class="panel">
        <div class="panel-head">Written questions</div>
        <div class="tc-tabs">
            <?php foreach ($written as $n => $w): ?>
                <a class="tc-tab <?= (int)$w['question_id'] === $qid ? 'is-on' : '' ?>" href="<?= e(url($checkPage . '?id=' . $testId . '&q=' . (int)$w['question_id'])) ?>">
                    Question <?= $n + 1 ?>
                    <?php if ((int)$w['waiting'] > 0): ?><span class="pill pill-warn"><?= (int)$w['waiting'] ?> to check</span><?php else: ?><span class="pill pill-ok"><?= (int)$w['checked'] ?> checked</span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($q): ?>
        <div class="panel tt-math">
            <div class="panel-head">Question, worth <?= e(TeacherTest::num((float)$current['marks'])) ?> marks</div>
            <div class="panel-body">
                <div><?= rich((string)$q['question'], true) ?></div>
                <?php if (!empty($q['image'])): ?><div class="tt-fig"><img src="<?= e(image_url((string)$q['image'])) ?>" alt="Figure"></div><?php endif; ?>
                <?php if (trim((string)$q['solution']) !== '' || !empty($q['solution_image'])): ?>
                    <details class="tc-model"><summary>Model answer</summary>
                        <?= rich((string)$q['solution'], true) ?>
                        <?php if (!empty($q['solution_image'])): ?><div class="tt-fig"><img src="<?= e(image_url((string)$q['solution_image'])) ?>" alt="Model answer figure"></div><?php endif; ?>
                    </details>
                <?php endif; ?>
            </div>
        </div>

        <form method="post" action="<?= e(url($self)) ?>" class="panel">
            <?= csrf_field() ?>
            <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
                <span>Answers (<?= count($answers) ?>)</span>
                <?php if ($answers): ?><button type="submit" class="btn btn-primary btn-sm">Save marks</button><?php endif; ?>
            </div>
            <?php if (!$answers): ?>
                <div class="panel-body"><span class="cell-sub">No finished paper yet.</span></div>
            <?php endif; ?>
            <?php foreach ($answers as $r):
                $aid = (int)$r['attempt_id'];
                $blank = $r['result'] === 'unattempted'; ?>
                <div class="tc-answer">
                    <div class="tc-who">
                        <b><?= e((string)$r['name']) ?></b><?php if ($r['roll_no']): ?> <span class="cell-sub"><?= e((string)$r['roll_no']) ?></span><?php endif; ?>
                        <?php if ($blank): ?><span class="pill">Left blank</span><?php elseif ($r['result'] === 'pending'): ?><span class="pill pill-warn">To check</span><?php else: ?><span class="pill pill-ok">Checked</span><?php endif; ?>
                    </div>
                    <?php if (trim((string)$r['answer_value']) !== ''): ?><div class="tc-text"><?= nl2br(e((string)$r['answer_value'])) ?></div><?php endif; ?>
                    <?php if ($r['files']): ?>
                        <div class="tc-photos">
                            <?php foreach ($r['files'] as $i => $f): ?>
                                <a href="<?= e(url($filePage . '?id=' . (int)$f['id'])) ?>" target="_blank" rel="noopener"><img src="<?= e(url($filePage . '?id=' . (int)$f['id'])) ?>" alt="Photo <?= $i + 1 ?> of <?= e((string)$r['name']) ?>'s working" loading="lazy"></a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (!$blank): ?>
                        <div class="tc-mark">
                            <label><span class="cell-sub">Marks out of <?= e(TeacherTest::num((float)$current['marks'])) ?></span>
                                <input type="number" name="marks[<?= $aid ?>]" class="form-control" min="0" max="<?= e(TeacherTest::num((float)$current['marks'])) ?>" step="0.25" value="<?= $r['marks'] !== null ? e(TeacherTest::num((float)$r['marks'])) : '' ?>"></label>
                            <label class="grow"><span class="cell-sub">A word for the student <span class="cell-sub">optional, shown as "From your teacher"</span></span>
                                <textarea name="feedback[<?= $aid ?>]" class="form-control" rows="2" maxlength="2000"><?= e((string)($r['feedback'] ?? '')) ?></textarea></label>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($answers): ?><div class="panel-body"><button type="submit" class="btn btn-primary">Save marks</button> <span class="cell-sub">Only answers with marks typed in are saved; change a mark any time.</span></div><?php endif; ?>
        </form>
    <?php endif; ?>
<?php endif; ?>

<style>
    .tc-tabs { display: flex; flex-wrap: wrap; gap: 8px; padding: 12px 16px; }
    .tc-tab { display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border: 1px solid var(--border); border-radius: var(--radius); text-decoration: none; color: inherit; }
    .tc-tab.is-on { border-color: var(--accent); background: var(--surface-sunken); }
    .tc-answer { padding: 14px 16px; border-top: 1px solid var(--border); display: grid; gap: 10px; }
    .tc-who { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
    .tc-text { white-space: normal; padding: 10px 12px; background: var(--surface-sunken); border-radius: var(--radius); }
    .tc-photos { display: flex; gap: 10px; flex-wrap: wrap; }
    .tc-photos img { width: 180px; height: 180px; object-fit: cover; border-radius: var(--radius); border: 1px solid var(--border); background: var(--figure-paper); }
    .tc-mark { display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-start; }
    .tc-mark label { display: grid; gap: 4px; }
    .tc-mark label:first-child { width: 160px; }
    .tc-mark .grow { flex: 1; min-width: 220px; }
    .tt-fig { background: var(--figure-paper); display: inline-block; padding: 6px; border-radius: var(--radius); margin: 4px 0; }
    .tt-fig img { max-width: 100%; max-height: 260px; }
    .tc-model summary { cursor: pointer; color: var(--text-muted); margin-top: 8px; }
</style>

<?php require __DIR__ . '/footer.php'; ?>
