<?php
/**
 * One uploaded mock paper (lib/MockPaper.php): its details and marking,
 * publishing, its files (add another subject, remove one), and its
 * questions in paper order. Questions and marking change only while nobody
 * has sat it.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/mock_question_card.php';

Auth::require(AREA_QBANK);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$m = MockPaper::find($id);
if (!$m) {
    flash('That mock test is not here.', 'error');
    redirect('qbank/mock_papers.php');
}
$self = 'qbank/mock_paper.php?id=' . $id;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $staff = Auth::user();
    try {
        switch ($action) {
            case 'details':
                MockPaper::update($staff, $id, $_POST);
                flash('Saved.', 'success');
                break;
            case 'publish':
                MockPaper::publish($staff, $id);
                flash('Published: students of ' . $m['category'] . ' see it under their mock tests.', 'success');
                break;
            case 'unpublish':
                MockPaper::unpublish($staff, $id);
                flash('Taken off the students\' list. Papers already started can still be finished.', 'success');
                break;
            case 'remove_file':
                MockPaper::removeFile($staff, $id, (int)($_POST['file_id'] ?? 0));
                flash('The file and its questions were removed.', 'success');
                break;
            case 'delete':
                if (($_POST['confirm'] ?? '') !== 'DELETE') {
                    throw new InvalidArgumentException('Type DELETE to delete the paper.');
                }
                MockPaper::delete($staff, $id);
                flash('The paper was deleted.', 'success');
                redirect('qbank/mock_papers.php');
            case 'add_file':
                $import = MockPaper::read(is_array($_FILES['sheet'] ?? null) ? $_FILES['sheet'] : [], (string)$m['category'], (int)($_POST['subject_id'] ?? 0));
                MockPaper::discard($_SESSION['mock_import']['import'] ?? null);
                $_SESSION['mock_import'] = ['import' => $import, 'details' => null, 'marks' => null, 'mock_id' => $id];
                redirect('qbank/mock_preview.php');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect($self);
}

$locked = MockPaper::lockedReason($m);
$files = MockPaper::files($id);
$sections = MockPaper::sections($id);
$questions = MockPaper::questions($id);
$subjects = Pattern::subjectNames(['id' => $m['pattern_id'], 'category' => $m['category']]);
$closed = !empty($m['closes_at']) && strtotime((string)$m['closes_at']) <= time();
$live = (int)$m['is_active'] === 1;
$maxScore = array_sum(array_map(static fn($s) => (float)$s['marks_correct'] * (int)$s['held'], $sections));
$asInput = static fn(?string $v): string => $v ? date('Y-m-d\TH:i', (int)strtotime($v)) : '';
$num = static fn(float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');

$pageTitle = (string)$m['name'];
$area      = AREA_QBANK;
$navKey    = 'mock-upload';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/mock-papers.css')) ?>">
<p><a href="<?= e(url('qbank/mock_papers.php')) ?>">‹ All mock tests from a file</a></p>

<div class="panel">
    <div class="panel-body">
        <dl class="mp-sum">
            <div><dt>State</dt><dd class="mp-state"><span class="pill <?= $live && !$closed ? 'pill-ok' : '' ?>"><?= !$live ? 'Draft' : ($closed ? 'Closed' : 'Live') ?></span></dd></div>
            <div><dt>Course</dt><dd><?= e((string)$m['category']) ?></dd></div>
            <div><dt>Subjects</dt><dd><ul class="mp-subj"><?php foreach ($subjects as $sn): ?><li><?= e($sn) ?></li><?php endforeach; ?></ul><?= $subjects ? '' : '—' ?></dd></div>
            <div><dt>Questions</dt><dd><?= count($questions) ?></dd></div>
            <div><dt>Full marks</dt><dd><?= e($num($maxScore)) ?></dd></div>
            <div><dt>Time</dt><dd><?= (int)$m['duration_min'] ?> min</dd></div>
            <div><dt>Started by students</dt><dd><?= MockPaper::attempts($m) ?></dd></div>
            <?php if ($m['published_at']): ?><div><dt>Published</dt><dd><?= e(fmt_datetime((string)$m['published_at'])) ?></dd></div><?php endif; ?>
        </dl>
        <div class="mp-actions" style="margin-top: var(--space-3);">
            <?php if (!$live): ?>
                <form method="post" action="mock_paper.php"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
                    <button type="submit" name="action" value="publish" class="btn btn-primary" <?= $questions ? '' : 'disabled' ?>>Publish to <?= e((string)$m['category']) ?> students</button></form>
            <?php else: ?>
                <form method="post" action="mock_paper.php" data-confirm="Take this paper off the students' list? Papers already started can still be finished."><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
                    <button type="submit" name="action" value="unpublish" class="btn">Take off the students' list</button></form>
            <?php endif; ?>
            <?php if ($locked): ?><span class="hint"><?= e($locked) ?></span><?php endif; ?>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Details and marking</div>
    <form method="post" action="mock_paper.php" class="panel-body">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="details">
        <div class="mp-grid">
            <div class="form-group"><label class="form-label" for="mp-name">Paper name</label>
                <input type="text" id="mp-name" name="name" class="form-control" maxlength="120" required value="<?= e((string)$m['name']) ?>"></div>
            <div class="form-group"><label class="form-label" for="mp-min">Time (minutes)</label>
                <input type="number" id="mp-min" name="duration_min" class="form-control" min="1" max="<?= MockPaper::MAX_MINUTES ?>" required value="<?= (int)$m['duration_min'] ?>"></div>
            <div class="form-group"><label class="form-label" for="mp-opens">Opens</label>
                <input type="datetime-local" id="mp-opens" name="opens_at" class="form-control" value="<?= e($asInput($m['opens_at'])) ?>"></div>
            <div class="form-group"><label class="form-label" for="mp-closes">Closes</label>
                <input type="datetime-local" id="mp-closes" name="closes_at" class="form-control" value="<?= e($asInput($m['closes_at'])) ?>"></div>
            <div class="form-group"><label class="form-label" for="mp-att">Attempts per student</label>
                <input type="number" id="mp-att" name="max_attempts" class="form-control" min="0" max="99" value="<?= (int)$m['max_attempts'] ?>"><span class="hint">0 means no limit.</span></div>
            <div class="form-group"><label class="form-label" for="mp-ch">Hours to challenge the key</label>
                <input type="number" id="mp-ch" name="challenge_hours" class="form-control" min="0" max="720" value="<?= (int)$m['challenge_hours'] ?>"><span class="hint">After it closes; needs a closing time. 0: no window.</span></div>
        </div>
        <div class="form-group"><label class="form-label" for="mp-desc">Short description <span class="cell-sub">(optional, on the student's card)</span></label>
            <input type="text" id="mp-desc" name="description" class="form-control" maxlength="255" value="<?= e((string)($m['description'] ?? '')) ?>"></div>
        <div class="form-group"><label class="form-label" for="mp-ins">Instructions <span class="cell-sub">(optional, shown before the paper starts)</span></label>
            <textarea id="mp-ins" name="instructions" class="form-control" rows="3" maxlength="5000"><?= e((string)($m['instructions'] ?? '')) ?></textarea></div>

        <?php if ($sections): ?>
            <table class="mp-marks">
                <thead><tr><th>Section</th><th class="num">Questions</th><th>Right answer</th><th>Wrong answer</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($sections as $s): ?>
                    <tr>
                        <td><?= e((string)$s['name']) ?><div class="cell-sub"><?= e(MockPaper::TYPES[$s['question_type']] ?? (string)$s['question_type']) ?></div></td>
                        <td class="num"><?= (int)$s['held'] ?></td>
                        <td><input type="number" step="0.25" class="form-control" name="section[<?= (int)$s['id'] ?>][correct]" value="<?= e($num((float)$s['marks_correct'])) ?>" <?= $locked ? 'disabled' : '' ?> aria-label="<?= e((string)$s['name']) ?>: right answer"></td>
                        <td><input type="number" step="0.25" class="form-control" name="section[<?= (int)$s['id'] ?>][wrong]" value="<?= e($num((float)$s['marks_wrong'])) ?>" <?= $locked ? 'disabled' : '' ?> aria-label="<?= e((string)$s['name']) ?>: wrong answer"></td>
                        <td><?php if ($s['question_type'] === 'multiple'): ?><label><input type="checkbox" name="section[<?= (int)$s['id'] ?>][partial]" value="1" <?= $s['partial_scheme'] === 'jee_adv_partial' ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?>> JEE Advanced part marks</label><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary" style="margin-top: var(--space-3);">Save</button>
    </form>
</div>

<div class="panel">
    <div class="panel-head">Files</div>
    <div class="panel-body">
        <?php if ($files): ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Subject</th><th>File</th><th class="num">Questions</th><th>Added</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($files as $f): ?>
                    <tr>
                        <td><?= e((string)($f['subject_name'] ?? '—')) ?></td>
                        <td><?= e((string)$f['filename']) ?></td>
                        <td class="num"><?= (int)$f['question_count'] ?></td>
                        <td><?= e(fmt_datetime((string)$f['uploaded_at'])) ?></td>
                        <td><?php if (!$locked): ?>
                            <form method="post" action="mock_paper.php" data-confirm="Remove this file and its <?= (int)$f['question_count'] ?> questions from the paper?"><?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
                                <button type="submit" name="action" value="remove_file" class="btn btn-sm btn-danger">Remove</button></form>
                        <?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
        <?php if (!$locked): ?>
            <form method="post" action="mock_paper.php" enctype="multipart/form-data" class="field-row" style="align-items: flex-end; margin-top: var(--space-3);">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="add_file">
                <div class="form-group"><label class="form-label" for="mp-subject">Subject of the file</label>
                    <select id="mp-subject" name="subject_id" class="form-control" required>
                        <?php foreach (MockPaper::subjects((string)$m['category']) as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e((string)$s['name']) ?></option><?php endforeach; ?>
                    </select></div>
                <div class="form-group grow-2"><label class="form-label" for="mp-file">Add another file (.xlsx or CSV)</label>
                    <input type="file" id="mp-file" name="sheet" class="form-control" accept=".xlsx,.csv" required></div>
                <div class="form-group"><button type="submit" class="btn">Read the file</button></div>
            </form>
            <p class="hint">Each file adds its own sections after the ones above: Chemistry and Maths files make a full paper of three subjects.</p>
        <?php endif; ?>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Questions</div>
    <div class="panel-body mq-list">
        <?php if (!$questions): ?>
            <div class="empty-state"><strong>No questions yet</strong>Add a file above.</div>
        <?php endif; ?>
        <?php $n = 0; $lastSection = null;
        foreach ($questions as $q):
            if ($q['section_id'] !== $lastSection): $lastSection = $q['section_id']; ?>
                <h3 class="mq-section-title"><?= e((string)$q['section_name']) ?></h3>
            <?php endif;
            mock_q_card($q, ++$n, ['chapter' => $q['chapter_name'] ?? '',
                'edit' => url('qbank/question_edit.php?id=' . (int)$q['id'] . '&return=' . rawurlencode('qbank/mock_paper.php?id=' . $id))]);
        endforeach; ?>
    </div>
</div>

<?php if (!MockPaper::attempts($m)): ?>
<div class="panel">
    <div class="panel-head">Delete the paper</div>
    <form method="post" action="mock_paper.php" class="panel-body field-row" style="align-items: flex-end;">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
        <div class="form-group"><label class="form-label" for="mp-del">Type DELETE to delete it with its questions</label>
            <input type="text" id="mp-del" name="confirm" class="form-control" autocomplete="off"></div>
        <div class="form-group"><button type="submit" name="action" value="delete" class="btn btn-danger">Delete the paper</button></div>
    </form>
</div>
<?php endif; ?>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
window.addEventListener('load', function () {
    if (window.renderMathInElement) {
        document.querySelectorAll('.mq-text, .mq-opt').forEach(function (el) {
            renderMathInElement(el, { delimiters: [{ left: '$$', right: '$$', display: true }, { left: '\\[', right: '\\]', display: true },
                { left: '$', right: '$', display: false }, { left: '\\(', right: '\\)', display: false }], throwOnError: false });
        });
    }
});
document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (ev) { if (!window.confirm(f.getAttribute('data-confirm'))) { ev.preventDefault(); } });
});
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
