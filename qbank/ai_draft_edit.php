<?php
/**
 * Correct an AI draft before approving it. Saving sends it to the
 * reviewer again, since the teacher's version is now the one to check.
 * The draft stays in ai_gen_questions; approving is still a separate step.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('ai_generator');

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$g = Db::one('SELECT g.*, c.name AS chapter_name FROM ai_gen_questions g JOIN chapters c ON c.id = g.chapter_id WHERE g.id = ?', [$id]);
if (!$g) {
    flash('That draft no longer exists.', 'error');
    redirect('qbank/ai_review.php');
}
parse_str((string)($_GET['return'] ?? $_POST['return'] ?? ''), $back);
$back = array_intersect_key($back, array_flip(['tab', 'chapter_id', 'difficulty', 'question_type', 'run', 'review_status', 'page']));
$returnQs = http_build_query($back);

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    @set_time_limit(120);
    try {
        AiGenerator::saveEdit($id, $_POST);
        flash('Saved and checked again by the reviewer.');
        redirect('qbank/ai_review.php?id=' . $id);
    } catch (RuntimeException $e) {
        $error = error_text($e);
        // Show what was typed, not what is stored.
        foreach (['question', 'option1', 'option2', 'option3', 'option4', 'solution', 'question_svg', 'solution_svg', 'difficulty', 'passage', 'numerical_answer', 'numerical_tolerance'] as $k) {
            if (isset($_POST[$k])) $g[$k] = (string)$_POST[$k];
        }
        $g['correct_options'] = implode(',', array_map('intval', (array)($_POST['correct'] ?? [])));
    }
}
$open = in_array($g['status'], ['draft', 'needs_attention'], true);
// Not $key: header.php's sidebar loop uses that name and would overwrite it.
$answerKey = parse_options((string)$g['correct_options']);
$numerical = $g['question_type'] === 'numerical';
// Only single and multiple can turn into each other; the others keep their shape.
$canSwap = in_array($g['question_type'], ['single', 'multiple'], true);

$pageTitle = 'Edit AI draft #' . $id;
$area      = AREA_QBANK;
$navKey    = 'ai-review';
require __DIR__ . '/../includes/header.php';
?>

<p><a href="ai_review.php<?= $returnQs !== '' ? '?' . e($returnQs) : '' ?>">&lsaquo; Back to the review</a></p>

<?php if ($error): ?><div class="notice notice-error"><?= e($error) ?></div><?php endif; ?>
<?php if (!$open): ?>
    <div class="notice notice-info">This draft has been <?= e($g['status']) ?> and can no longer be edited.<?= $g['approved_question_id'] ? ' Edit question #' . (int)$g['approved_question_id'] . ' in the bank instead.' : '' ?></div>
<?php endif; ?>

<form method="post" action="ai_draft_edit.php" class="panel">
    <div class="panel-head"><?= e($g['chapter_name']) ?></div>
    <div class="panel-body">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="return" value="<?= e($returnQs) ?>">
        <div class="field-row">
            <div class="form-group">
                <label class="form-label" for="e-type">Type</label>
                <?php if ($canSwap): ?>
                    <select id="e-type" name="question_type" class="form-control">
                        <?php foreach (['single', 'multiple'] as $t): ?>
                            <option value="<?= e($t) ?>" <?= $g['question_type'] === $t ? 'selected' : '' ?>><?= e(AiGenerator::TYPES[$t]) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <input type="text" id="e-type" class="form-control" value="<?= e(AiGenerator::TYPES[$g['question_type']] ?? $g['question_type']) ?>" readonly>
                <?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="e-level">Level</label>
                <select id="e-level" name="difficulty" class="form-control">
                    <?php foreach (AiGenerator::LEVELS as $l): ?>
                        <option value="<?= e($l) ?>" <?= $g['difficulty'] === $l ? 'selected' : '' ?>><?= e(ucfirst($l)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <?php if ($g['question_type'] === 'passage'): ?>
            <div class="form-group">
                <label class="form-label" for="e-passage">Passage</label>
                <textarea id="e-passage" name="passage" class="form-control katex-editor" rows="7" required><?= e((string)$g['passage']) ?></textarea>
                <div class="katex-preview"></div>
                <p class="hint">Shared by every question of this passage: a change here is saved to the others still waiting for review.</p>
            </div>
        <?php endif; ?>

        <div class="form-group">
            <label class="form-label" for="e-q">Question</label>
            <textarea id="e-q" name="question" class="form-control katex-editor" rows="5" required><?= e($g['question']) ?></textarea>
            <div class="katex-preview"></div>
        </div>

        <?php if ($numerical): ?>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="e-ans">Answer</label>
                    <input type="text" id="e-ans" name="numerical_answer" class="form-control" inputmode="decimal" required
                           value="<?= e($g['numerical_answer'] === null ? '' : rtrim(rtrim((string)$g['numerical_answer'], '0'), '.')) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="e-tol">Tolerance (±)</label>
                    <input type="text" id="e-tol" name="numerical_tolerance" class="form-control" inputmode="decimal"
                           value="<?= e(rtrim(rtrim((string)$g['numerical_tolerance'], '0'), '.') ?: '0') ?>">
                </div>
            </div>
        <?php else: ?>
        <?php for ($o = 1; $o <= 4; $o++): ?>
            <div class="form-group">
                <label class="check-inline">
                    <input type="checkbox" name="correct[]" value="<?= $o ?>" <?= in_array($o, $answerKey, true) ? 'checked' : '' ?>>
                    <span>Option <?= e(option_letter($o)) ?> is correct</span>
                </label>
                <textarea name="option<?= $o ?>" class="form-control katex-editor" rows="2" required><?= e((string)$g["option$o"]) ?></textarea>
                <div class="katex-preview"></div>
            </div>
        <?php endfor; ?>
        <?php endif; ?>

        <div class="form-group">
            <label class="form-label" for="e-sol">Solution</label>
            <textarea id="e-sol" name="solution" class="form-control katex-editor" rows="5" required><?= e((string)$g['solution']) ?></textarea>
            <div class="katex-preview"></div>
        </div>

        <?php foreach (['question_svg' => 'Question figure (SVG)', 'solution_svg' => 'Solution figure (SVG)'] as $field => $label): ?>
            <div class="form-group">
                <label class="form-label" for="e-<?= e($field) ?>"><?= e($label) ?></label>
                <div class="ai-figure" id="fig-<?= e($field) ?>"<?= $g[$field] ? '' : ' hidden' ?>><?= AiGenerator::inlineSvg($g[$field]) ?></div>
                <?php if ($open): ?>
                    <p style="margin: 0 0 var(--space-2);">
                        <button type="button" class="btn btn-sm js-draw" data-which="<?= $field === 'solution_svg' ? 'solution' : 'question' ?>">
                            <?= $g[$field] ? 'Draw this figure again with AI' : 'Draw a figure with AI' ?></button>
                        <span class="hint js-draw-msg" aria-live="polite"></span>
                    </p>
                <?php endif; ?>
                <textarea id="e-<?= e($field) ?>" name="<?= e($field) ?>" class="form-control" rows="4" spellcheck="false"
                          style="font-family: monospace; font-size: 12px;" placeholder="Empty means no figure"><?= e((string)$g[$field]) ?></textarea>
                <?php if ($g[$field]): ?>
                    <label class="check-inline"><input type="checkbox" name="remove_<?= e($field) ?>" value="1"> <span>Remove this figure</span></label>
                <?php endif; ?>
                <p class="hint">Change a label or a number here if it does not match the question. Anything unsafe is removed when it is saved.</p>
            </div>
        <?php endforeach; ?>

        <button type="submit" class="btn btn-primary" <?= $open ? '' : 'disabled' ?>>Save and check again</button>
    </div>
</form>

<style>
.katex-preview { min-height: 20px; padding: var(--space-2) 0; color: var(--text-secondary); }
</style>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
// The same live preview as the question editor.
document.querySelectorAll('.katex-editor').forEach(function (box) {
    var out = box.nextElementSibling;
    function draw() {
        out.textContent = box.value;
        if (window.renderMathInElement) {
            renderMathInElement(out, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}], throwOnError: false });
        }
    }
    box.addEventListener('input', draw);
    draw();
});

// The AI draws the figure again from the text as typed here. It fills the
// SVG box only; "Save and check again" is what stores it.
document.querySelectorAll('.js-draw').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var which = btn.getAttribute('data-which');
        var form = btn.closest('form');
        var note = btn.parentNode.querySelector('.js-draw-msg');
        var fd = new FormData(form);
        fd.set('which', which);
        btn.disabled = true;
        note.textContent = 'Drawing…';
        fetch('ai_figure.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server.' }; })
            .then(function (r) {
                btn.disabled = false;
                if (!r.ok) { note.textContent = r.error; return; }
                var field = which + '_svg';
                document.getElementById('e-' + field).value = r.svg;
                var fig = document.getElementById('fig-' + field);
                fig.innerHTML = r.svg; // cleaned by the server's allowlist
                fig.hidden = false;
                var remove = form.querySelector('input[name="remove_' + field + '"]');
                if (remove) remove.checked = false;
                note.textContent = 'New figure in the box below: check it, then press Save and check again.';
            });
    });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
