<?php
/**
 * Write or change one question of the teacher's own pool (lib/TeacherTest.php,
 * decision F25). The bank's editor's look and preview (assets/js/qbank.js),
 * without its bank-only parts: passages, option pictures, pictures inside the
 * text, AI helpers.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('class_tests');

$tid = (int)Auth::user()['id'];
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$old = $id ? TeacherTest::poolOne($tid, $id) : null;
if ($id && !$old) {
    flash('That question is not yours.', 'error');
    redirect('teacher/questions.php');
}
$chapters = TeacherTest::chapters($tid);
$errors = [];
$q = $old ?? ['question_type' => 'single', 'chapter_id' => (int)($_GET['chapter'] ?? 0), 'question' => '', 'image' => null, 'options_in_figure' => 0,
    'option1' => '', 'option2' => '', 'option3' => '', 'option4' => '', 'correct_options' => '', 'numerical_answer' => '', 'numerical_tolerance' => '',
    'solution' => '', 'solution_image' => null, 'difficulty' => 'medium', 'marks' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors[] = 'The pictures are larger than this server takes. Nothing was saved.';
    } else {
        csrf_check();
        try {
            $saved = TeacherTest::poolSave($tid, $_POST, $_FILES, $id ?: null);
            flash($id ? 'Question saved.' : 'Question added to your pool.');
            redirect(!empty($_POST['another'])
                ? 'teacher/question_edit.php?chapter=' . (int)($_POST['chapter_id'] ?? 0)
                : 'teacher/questions.php?chapter=' . (int)($_POST['chapter_id'] ?? 0) . '#pool');
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
            $q = array_merge($q, array_intersect_key($_POST, $q));
            $q['correct_options'] = implode(',', array_map('intval', (array)($_POST['correct_options'] ?? [])));
            $q['options_in_figure'] = empty($_POST['options_in_figure']) ? 0 : 1;
        }
    }
}
$correct = parse_options((string)$q['correct_options']);

$pageTitle = $old ? 'Change a question' : 'Write a question';
$area      = AREA_TEACHER;
$navKey    = 'teacher-questions';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if (!$chapters): ?>
    <div class="notice">There are no chapters for the subjects you teach yet. Ask the admin to add them.</div>
<?php else: ?>
<form method="post" action="question_edit.php" enctype="multipart/form-data" class="panel" id="question-form">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int)$id ?>">
    <div class="panel-body">
        <div class="form-group">
            <span class="form-label">Kind of question</span>
            <div style="display: flex; gap: 16px; flex-wrap: wrap;">
                <?php foreach (TeacherTest::TYPES as $k => $label): ?>
                    <label class="check-inline"><input type="radio" name="question_type" value="<?= e($k) ?>" <?= $q['question_type'] === $k ? 'checked' : '' ?> onchange="window.qbank.switchType()"> <span><?= e($label) ?></span></label>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="field-row">
            <div class="form-group grow-2">
                <label class="form-label" for="f-chap">Chapter</label>
                <select name="chapter_id" id="f-chap" class="form-control" required>
                    <option value="">Choose</option>
                    <?php foreach ($chapters as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$q['chapter_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?> — <?= e((string)$c['category']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="f-diff">Level</label>
                <select name="difficulty" id="f-diff" class="form-control">
                    <?php foreach (TeacherTest::LEVELS as $k => $label): ?><option value="<?= e($k) ?>" <?= $q['difficulty'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label for="f-question" class="form-label">Question</label>
            <textarea name="question" id="f-question" class="form-control katex-editor" rows="5" required maxlength="20000"><?= e((string)$q['question']) ?></textarea>
            <div class="katex-preview" id="preview-question"></div>
        </div>

        <div class="tq-figure">
            <div style="flex: 1; min-width: 200px;">
                <label class="form-label" for="f-image">Figure <span class="cell-sub">optional: JPG, PNG, GIF or WEBP</span></label>
                <input type="file" id="f-image" name="image" class="form-control image-upload" accept=".jpg,.jpeg,.png,.gif,.webp" data-preview="img-preview-q">
                <?php if (!empty($q['image'])): ?><label class="check-inline" style="margin-top: 6px;"><input type="checkbox" name="remove_image" value="1"> <span>Remove the figure</span></label><?php endif; ?>
            </div>
            <div id="img-preview-q" class="tq-thumb"><?php if (!empty($q['image'])): ?><img src="<?= e(image_url((string)$q['image'])) ?>" alt=""><?php else: ?><span class="cell-sub">No figure</span><?php endif; ?></div>
        </div>

        <div id="options-area" class="tq-section">
            <label class="check-inline" style="margin-bottom: 10px;"><input type="checkbox" name="options_in_figure" id="f-options-in-figure" value="1" <?= (int)$q['options_in_figure'] ? 'checked' : '' ?> onchange="window.qbank.toggleFigureOptions()"> <span>The choices are inside the figure, labelled (a) to (d)</span></label>
            <p class="cell-sub" style="margin-top: 0;">Tick the correct option<span class="tq-multi-note">s</span>.</p>
            <?php for ($i = 1; $i <= 4; $i++): ?>
                <div class="tq-option" id="option-row-<?= $i ?>">
                    <label class="tq-tick" title="Correct">
                        <input type="checkbox" name="correct_options[]" value="<?= $i ?>" class="correct-tick" <?= in_array($i, $correct, true) ? 'checked' : '' ?> onchange="window.qbank.enforceSingleTick(this)">
                        <b><?= e(option_letter($i)) ?></b>
                    </label>
                    <div style="flex: 1;" class="option-text-wrap">
                        <textarea name="option<?= $i ?>" id="f-opt<?= $i ?>" class="form-control katex-editor" rows="2" maxlength="5000" placeholder="Option <?= e(option_letter($i)) ?>"><?= e((string)$q['option' . $i]) ?></textarea>
                        <div class="katex-preview" id="preview-opt<?= $i ?>"></div>
                    </div>
                </div>
            <?php endfor; ?>
        </div>

        <div id="numerical-area" class="tq-section" style="display: none;">
            <div class="field-row">
                <div class="form-group">
                    <label for="f-num-ans" class="form-label">Answer</label>
                    <input type="number" step="any" name="numerical_answer" id="f-num-ans" class="form-control" value="<?= e((string)$q['numerical_answer'] !== '' && $q['numerical_answer'] !== null ? TeacherTest::num((float)$q['numerical_answer']) : '') ?>">
                </div>
                <div class="form-group">
                    <label for="f-num-tol" class="form-label">Tolerance (±) <span class="cell-sub">optional</span></label>
                    <input type="number" step="any" min="0" name="numerical_tolerance" id="f-num-tol" class="form-control" value="<?= e((float)($q['numerical_tolerance'] ?: 0) ? TeacherTest::num((float)$q['numerical_tolerance']) : '') ?>">
                </div>
            </div>
        </div>

        <div id="written-area" class="tq-section" style="display: none;">
            <div class="field-row">
                <div class="form-group">
                    <label for="f-marks" class="form-label">Marks it is worth</label>
                    <input type="number" step="0.5" min="0.5" max="100" name="marks" id="f-marks" class="form-control" value="<?= e($q['marks'] ?? '' ? TeacherTest::num((float)$q['marks']) : '') ?>">
                </div>
            </div>
            <p class="cell-sub" style="margin: 0;">Students type the answer or add photos of their working; you give the marks by hand after the test. Write a model answer below: students see it with your marks once you publish the results.</p>
        </div>

        <div class="tq-section">
            <div class="form-group">
                <label for="f-solution" class="form-label">Solution <span class="cell-sub">optional; students see it after you publish the results</span></label>
                <textarea name="solution" id="f-solution" class="form-control katex-editor" rows="4" maxlength="20000"><?= e((string)$q['solution']) ?></textarea>
                <div class="katex-preview" id="preview-solution"></div>
            </div>
            <div class="tq-figure">
                <div style="flex: 1; min-width: 200px;">
                    <label class="form-label" for="f-simage">Solution figure <span class="cell-sub">optional</span></label>
                    <input type="file" id="f-simage" name="solution_image" class="form-control image-upload" accept=".jpg,.jpeg,.png,.gif,.webp" data-preview="img-preview-sol">
                    <?php if (!empty($q['solution_image'])): ?><label class="check-inline" style="margin-top: 6px;"><input type="checkbox" name="remove_solution_image" value="1"> <span>Remove the figure</span></label><?php endif; ?>
                </div>
                <div id="img-preview-sol" class="tq-thumb"><?php if (!empty($q['solution_image'])): ?><img src="<?= e(image_url((string)$q['solution_image'])) ?>" alt=""><?php else: ?><span class="cell-sub">No figure</span><?php endif; ?></div>
            </div>
        </div>

        <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 16px;">
            <button type="submit" class="btn btn-primary">Save</button>
            <?php if (!$old): ?><button type="submit" name="another" value="1" class="btn">Save and write another</button><?php endif; ?>
            <a class="btn" href="<?= e(url('teacher/questions.php')) ?>">Cancel</a>
        </div>
    </div>
</form>
<?php endif; ?>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-text.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/qbank.js')) ?>"></script>
<script>
  // Tick boxes say "s" only for one-or-more questions. A written answer has
  // no options and no key, only the marks it is worth (qbank.js knows
  // nothing of it, so this runs after it).
  (function () {
    function note() {
      var t = document.querySelector('input[name="question_type"]:checked');
      var type = t ? t.value : '';
      document.querySelectorAll('.tq-multi-note').forEach(function (n) { n.hidden = type !== 'multiple'; });
      var written = type === 'subjective';
      document.getElementById('written-area').style.display = written ? 'block' : 'none';
      if (written) {
        document.getElementById('options-area').style.display = 'none';
        document.getElementById('numerical-area').style.display = 'none';
      }
    }
    document.querySelectorAll('input[name="question_type"]').forEach(function (r) { r.addEventListener('change', note); });
    window.addEventListener('load', note);
  })();
</script>
<style>
  .tq-section { border-top: 1px solid var(--border); padding-top: var(--space-4); margin-top: var(--space-4); }
  .tq-figure { background: var(--surface-sunken); padding: var(--space-3); border-radius: var(--radius); display: flex; align-items: center; gap: var(--space-4); flex-wrap: wrap; margin-bottom: var(--space-3); }
  .tq-thumb { width: 100px; height: 100px; border: 1px solid var(--border); background: var(--surface-page); display: flex; align-items: center; justify-content: center; overflow: hidden; flex-shrink: 0; }
  .tq-thumb img { max-width: 100%; max-height: 100%; }
  .tq-option { display: flex; gap: var(--space-3); margin-bottom: var(--space-3); align-items: flex-start; padding: var(--space-3); background: var(--surface-sunken); border-radius: var(--radius); border: 1px solid var(--border); }
  .tq-tick { display: flex; align-items: center; gap: 4px; padding-top: 8px; cursor: pointer; }
  .katex-preview { margin-top: 8px; padding: 8px; background: var(--surface-page); border: 1px solid var(--border-strong); border-radius: var(--radius); min-height: 24px; }
  .katex-error { color: var(--state-danger); font-size: 13px; display: block; margin-top: 4px; }
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>
