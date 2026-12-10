<?php
/**
 * A DPP the AI is writing for a teacher (lib/Dpp.php): the questions as they
 * come, each with what the second AI found, for the teacher to change, swap
 * or take out; then "Make the DPP" puts them in the teacher's pool and makes
 * the DPP as a draft on teacher/dpp_paper.php. Nothing reaches a student here.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('dpp');

$tid = (int)Auth::user()['id'];
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$d = Dpp::find($tid, $id);
if (!$d) {
    flash('That draft is not yours, or it was deleted.', 'error');
    redirect('teacher/dpp.php');
}
if ($d['status'] === 'used') {
    redirect($d['test_id'] ? 'teacher/dpp_paper.php?id=' . (int)$d['test_id'] : 'teacher/dpp.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $item = (int)($_POST['item'] ?? 0);
    @set_time_limit(120);
    try {
        switch ($action) {
            case 'edit':
                Dpp::editItem($tid, $id, $item, $_POST);
                flash('Question changed.');
                redirect('teacher/dpp_draft.php?id=' . $id . '#q' . $item);
            case 'replace':
                Dpp::replaceItem($tid, $id, $item);
                flash('A new question is in its place. The second AI checks it now.');
                redirect('teacher/dpp_draft.php?id=' . $id . '#q' . $item);
            case 'remove':
                Dpp::removeItem($tid, $id, $item);
                flash('Question taken out.');
                redirect('teacher/dpp_draft.php?id=' . $id);
            case 'confirm':
                $testId = Dpp::confirm($tid, $id, (string)($_POST['title'] ?? ''));
                flash('DPP made. Check its times, then send it to the batches.');
                redirect('teacher/dpp_paper.php?id=' . $testId);
            case 'delete':
                Dpp::delete($tid, $id);
                flash('Draft deleted.');
                redirect('teacher/dpp.php');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
        redirect('teacher/dpp_draft.php?id=' . $id . ($item ? '#q' . $item : ''));
    }
}

$items = Dpp::items($id);
$p = Dpp::progress($d);
$ready = $d['status'] === 'ready';
$batchIds = Dpp::batchIds($d);
$batchNames = $batchIds ? implode(', ', array_column(Db::all('SELECT name FROM batches WHERE id IN (' . implode(',', $batchIds) . ') ORDER BY name'), 'name')) : '';
$toCheck = count(array_filter($items, static fn($i) => $i['review_status'] === 'check' || $i['review_status'] === 'error'));
$agree = count(array_filter($items, static fn($i) => $i['review_status'] === 'agree'));
$title = 'DPP: ' . ($d['topic_name'] ?? $d['chapter_name']) . ' (' . date('j M') . ')';
$leftToday = Dpp::leftToday($tid);
$types = array_values(array_intersect(array_keys(Dpp::TYPES), explode(',', (string)$d['types'])));

/** The reviewer's answer, as letters for options. */
$reviewerSaid = static function (array $it): string {
    $a = trim((string)$it['review_answer']);
    if ($a === '') {
        return '';
    }
    if ($it['question_type'] === 'numerical') {
        return $a;
    }
    $letters = array_map(static fn(int $n): string => '(' . option_letter($n) . ')', parse_options($a));
    return $letters ? implode(', ', $letters) : $a;
};

$pageTitle = 'DPP draft';
$area      = AREA_TEACHER;
$navKey    = 'teacher-dpp';
$pageActions = '<a class="btn" href="' . e(url('teacher/dpp.php')) . '">Back to DPPs</a>';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url('assets/css/dpp.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="document.querySelectorAll('.tt-math').forEach(function (el) { renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false }); });"></script>

<div class="panel">
    <div class="panel-head"><?= e((string)$d['chapter_name']) ?><?= $d['topic_name'] ? ': ' . e((string)$d['topic_name']) : '' ?></div>
    <div class="panel-body">
        <p class="dpp-meta">
            <span>For <?= e($batchNames ?: 'no batch') ?></span>
            <span><?= (int)$d['want_count'] ?> questions asked</span>
            <span><?= e(Dpp::LEVELS[(string)$d['level']] ?? (string)$d['level']) ?></span>
            <span><?= e(implode(', ', array_map(static fn($t) => Dpp::TYPES[$t], $types))) ?></span>
        </p>
        <?php if (!$ready): ?>
            <div class="dpp-progress" id="dpp-progress" data-endpoint="<?= e(url('teacher/dpp_step.php')) ?>" data-draft="<?= $id ?>" data-csrf="<?= e(csrf_token()) ?>">
                <div class="dpp-progress-text"><b id="dpp-label"><?= e($p['label']) ?></b><span class="cell-sub" id="dpp-percent"><?= (int)$p['percent'] ?>%</span></div>
                <div class="ai-progress" role="progressbar" aria-labelledby="dpp-label" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)$p['percent'] ?>"><div class="ai-progress-bar" id="dpp-bar" style="width: <?= (int)$p['percent'] ?>%"></div></div>
                <p class="cell-sub" id="dpp-wait">Keep this page open. Each question is written, then solved again by a second AI to check its answer.</p>
                <div class="notice notice-error" id="dpp-error" <?= $p['error'] ? '' : 'hidden' ?>><?= e((string)$p['error']) ?></div>
                <div><button type="button" class="btn" id="dpp-continue" hidden>Continue</button></div>
                <noscript><p class="cell-sub">This page needs JavaScript to write the questions.</p></noscript>
            </div>
        <?php else: ?>
            <div class="dpp-sum">
                <span class="pill"><?= count($items) ?> question<?= count($items) === 1 ? '' : 's' ?></span>
                <?php if ($agree): ?><span class="pill pill-ok"><?= $agree ?> checked by the second AI</span><?php endif; ?>
                <?php if ($toCheck): ?><span class="pill pill-warn"><?= $toCheck ?> to check yourself</span><?php endif; ?>
            </div>
            <?php if ($p['error'] && !$items): ?><div class="notice notice-error"><?= e((string)$p['error']) ?></div><?php endif; ?>
            <?php if ($items): ?>
                <form method="post" action="dpp_draft.php" class="dpp-make">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="confirm">
                    <div class="dpp-make-row">
                        <div class="form-group">
                            <label class="form-label" for="dpp-title">Name of the DPP</label>
                            <input type="text" id="dpp-title" name="title" class="form-control" maxlength="160" value="<?= e($title) ?>">
                        </div>
                        <button type="submit" class="btn btn-primary">Make the DPP</button>
                    </div>
                    <p class="cell-sub" style="margin: 0;">Read every question first<?= $toCheck ? ', above all the ones marked Check this' : '' ?>. The questions go to your own question pool, marked as written by the AI; the DPP is made as a draft, and you set its times and send it on the next page.</p>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php if ($items): ?>
    <ol class="dpp-items tt-math">
        <?php foreach ($items as $n => $it):
            $type = (string)$it['question_type'];
            $right = $type === 'numerical' ? [] : parse_options((string)$it['correct_options']);
            $rs = (string)$it['review_status']; ?>
            <li class="dpp-item <?= $rs === 'check' ? 'is-check' : '' ?>" id="q<?= (int)$it['id'] ?>">
                <div class="dpp-item-head">
                    <span class="dpp-item-no">Q<?= $n + 1 ?></span>
                    <span class="pill"><?= e(Dpp::TYPES[$type] ?? $type) ?></span>
                    <span class="pill"><?= e(TeacherTest::LEVELS[(string)$it['difficulty']] ?? (string)$it['difficulty']) ?></span>
                    <?php if ($rs === 'agree'): ?><span class="pill pill-ok">✓ Second AI agrees</span>
                    <?php elseif ($rs === 'check'): ?><span class="pill pill-warn">! Check this</span>
                    <?php elseif ($rs === 'error'): ?><span class="pill">Not checked</span>
                    <?php else: ?><span class="pill">Being checked</span><?php endif; ?>
                    <?php if ((int)$it['edited']): ?><span class="cell-sub">changed by you</span><?php endif; ?>
                </div>
                <div class="tt-q-text"><?= rich((string)$it['question'], true) ?></div>
                <?php if ($type === 'numerical'): ?>
                    <p class="tt-ans">Answer: <b><?= e(TeacherTest::num((float)$it['numerical_answer'])) ?></b></p>
                <?php else: ?>
                    <ul class="tt-opts">
                        <?php for ($i = 1; $i <= 4; $i++): ?>
                            <li class="<?= in_array($i, $right, true) ? 'is-right' : '' ?>">
                                <b>(<?= e(option_letter($i)) ?>)</b> <?= rich((string)$it['option' . $i], true) ?>
                                <?php if (in_array($i, $right, true)): ?><span class="pill pill-ok">correct</span><?php endif; ?>
                            </li>
                        <?php endfor; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($rs === 'check' || $rs === 'error'): ?>
                    <div class="dpp-review <?= $rs === 'error' ? 'is-error' : '' ?>">
                        <?php if ($rs === 'check' && $reviewerSaid($it) !== ''): ?>
                            <div>The second AI's answer: <b><?= e($reviewerSaid($it)) ?></b></div>
                        <?php endif; ?>
                        <?php if (trim((string)$it['review_note']) !== ''): ?><div><?= e((string)$it['review_note']) ?></div><?php endif; ?>
                        <?php if ($rs === 'check' && trim((string)$it['review_note']) === '' && $reviewerSaid($it) === ''): ?><div>The second AI did not agree with this question. Read it carefully.</div><?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if (trim((string)$it['solution']) !== ''): ?>
                    <details class="tt-sol"><summary>Solution</summary><?= rich((string)$it['solution'], true) ?></details>
                <?php endif; ?>

                <?php if ($ready): ?>
                    <div class="dpp-item-actions">
                        <form method="post" action="dpp_draft.php" class="inline-form">
                            <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="replace"><input type="hidden" name="item" value="<?= (int)$it['id'] ?>">
                            <button type="submit" class="btn btn-sm" <?= $leftToday < 1 ? 'disabled title="The AI has written all it may for you today."' : '' ?>>New one in its place</button>
                        </form>
                        <form method="post" action="dpp_draft.php" class="inline-form" onsubmit="return confirm('Take this question out?');">
                            <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="remove"><input type="hidden" name="item" value="<?= (int)$it['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger">Take out</button>
                        </form>
                    </div>
                    <details class="dpp-edit">
                        <summary>Change this question</summary>
                        <form method="post" action="dpp_draft.php" style="margin-top: var(--space-3);">
                            <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="edit"><input type="hidden" name="item" value="<?= (int)$it['id'] ?>">
                            <div class="form-group">
                                <label class="form-label" for="e-q-<?= (int)$it['id'] ?>">Question</label>
                                <textarea id="e-q-<?= (int)$it['id'] ?>" name="question" class="form-control" rows="4" required><?= e((string)$it['question']) ?></textarea>
                            </div>
                            <?php if ($type === 'numerical'): ?>
                                <div class="form-group">
                                    <label class="form-label" for="e-a-<?= (int)$it['id'] ?>">Answer (a number)</label>
                                    <input type="text" id="e-a-<?= (int)$it['id'] ?>" name="numerical_answer" class="form-control" inputmode="decimal" value="<?= e(TeacherTest::num((float)$it['numerical_answer'])) ?>" required>
                                </div>
                            <?php else: ?>
                                <span class="form-label"><?= $type === 'single' ? 'Options: tick the correct one' : 'Options: tick every correct one' ?></span>
                                <div class="dpp-edit-opts">
                                    <?php for ($i = 1; $i <= 4; $i++): ?>
                                        <label class="dpp-edit-opt">
                                            <input type="<?= $type === 'single' ? 'radio' : 'checkbox' ?>" name="correct_options[]" value="<?= $i ?>" <?= in_array($i, $right, true) ? 'checked' : '' ?> aria-label="Option <?= e(option_letter($i)) ?> is correct">
                                            <input type="text" name="option<?= $i ?>" class="form-control" value="<?= e((string)$it['option' . $i]) ?>" aria-label="Option <?= e(option_letter($i)) ?>" required>
                                        </label>
                                    <?php endfor; ?>
                                </div>
                            <?php endif; ?>
                            <div class="form-group" style="margin-top: var(--space-3);">
                                <label class="form-label" for="e-s-<?= (int)$it['id'] ?>">Solution</label>
                                <textarea id="e-s-<?= (int)$it['id'] ?>" name="solution" class="form-control" rows="4"><?= e((string)$it['solution']) ?></textarea>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="e-l-<?= (int)$it['id'] ?>">Level</label>
                                <select id="e-l-<?= (int)$it['id'] ?>" name="difficulty" class="form-control" style="max-width: 200px;">
                                    <?php foreach (['easy', 'medium', 'hard'] as $l): ?><option value="<?= $l ?>" <?= $it['difficulty'] === $l ? 'selected' : '' ?>><?= e(TeacherTest::LEVELS[$l] ?? ucfirst($l)) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-primary btn-sm">Save the change</button>
                        </form>
                    </details>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
<?php endif; ?>

<div class="panel" style="margin-top: var(--space-5);">
    <div class="panel-body" style="display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: center;">
        <form method="post" action="dpp_draft.php" class="inline-form" onsubmit="return confirm('Delete this draft and all its questions?');">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="delete">
            <button type="submit" class="btn btn-danger btn-sm">Delete this draft</button>
        </form>
        <span class="cell-sub">A draft not made into a DPP is deleted after <?= Dpp::KEEP_DAYS ?> days.</span>
    </div>
</div>

<?php if (!$ready): ?><script src="<?= e(url('assets/js/dpp-draft.js')) ?>"></script><?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
