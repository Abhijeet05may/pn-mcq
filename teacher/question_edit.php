<?php
/**
 * Write or change one question of the teacher's own pool (lib/TeacherTest.php,
 * decision F25). The bank's editor's look (the .qe styles, 1.91.0) and preview
 * (assets/js/qbank.js), without its bank-only parts: passages, option pictures,
 * pictures inside the text, AI helpers.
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
<?php
// A picture box, as in the bank's editor: thumbnail, file box, a tick to remove.
$qeFigure = static function (string $name, string $previewId, ?string $current, string $label, string $removeLabel): void { ?>
  <div class="qe-figure">
    <div class="qe-thumb" id="<?= e($previewId) ?>">
      <?php if (!empty($current)): ?>
        <img src="<?= e(image_url($current)) ?>" alt="">
      <?php else: ?>
        <span class="qe-thumb-none">No picture</span>
      <?php endif; ?>
    </div>
    <div class="qe-figure-body">
      <label class="qe-label" for="f-file-<?= e($name) ?>"><?= e($label) ?> <span class="cell-sub">optional: JPG, PNG, GIF or WEBP</span></label>
      <input type="file" name="<?= e($name) ?>" id="f-file-<?= e($name) ?>" class="form-control image-upload" accept=".jpg,.jpeg,.png,.gif,.webp" data-preview="<?= e($previewId) ?>">
      <?php if (!empty($current)): ?>
        <label class="qe-remove"><input type="checkbox" name="remove_<?= e($name) ?>" value="1"> <?= e($removeLabel) ?></label>
      <?php endif; ?>
    </div>
  </div>
<?php };
$cancelHref = url('teacher/questions.php');
?>
<div class="qe">
  <?php if ($errors): ?>
    <div class="qe-notices">
      <?php foreach ($errors as $err): ?>
        <div class="notice notice-error"><?= e($err) ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

<?php if (!$chapters): ?>
    <div class="notice">There are no chapters for the subjects you teach yet. Ask the admin to add them.</div>
<?php else: ?>
  <form method="post" action="question_edit.php" enctype="multipart/form-data" id="question-form" class="qe-grid">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int)$id ?>">

    <div class="qe-main">
      <!-- The question -->
      <section class="panel qe-card">
        <div class="qe-card-head">
          <h2>Question</h2>
          <span class="cell-sub">Your own pool: never in the bank</span>
        </div>

        <div class="qe-row">
          <div>
            <span class="qe-label" id="qe-type-label">Kind of question</span>
            <div class="qe-seg" role="radiogroup" aria-labelledby="qe-type-label">
              <?php foreach (TeacherTest::TYPES as $k => $label): ?>
                <label><input type="radio" class="visually-hidden" name="question_type" value="<?= e($k) ?>" <?= $q['question_type'] === $k ? 'checked' : '' ?> onchange="window.qbank.switchType()"><span><?= e($label) ?></span></label>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

        <div class="qe-field">
          <label for="f-question" class="qe-label">Question text</label>
          <textarea name="question" id="f-question" class="form-control katex-editor" rows="6" required maxlength="20000"><?= e((string)$q['question']) ?></textarea>
          <div class="qe-preview-label" aria-hidden="true">Preview</div>
          <div class="katex-preview" id="preview-question"></div>
        </div>

        <?php $qeFigure('image', 'img-preview-q', $q['image'] ?? null, 'Figure', 'Remove the figure'); ?>
      </section>

      <!-- Options (single, one or more) -->
      <section class="panel qe-card" id="options-area">
        <div class="qe-card-head">
          <h2>Options &amp; answer</h2>
          <span class="cell-sub" id="qe-key-hint">Press the letter of the right option.</span>
        </div>
        <label class="qe-check qe-check-top"><input type="checkbox" name="options_in_figure" id="f-options-in-figure" value="1" <?= (int)$q['options_in_figure'] ? 'checked' : '' ?> onchange="window.qbank.toggleFigureOptions()"> The choices are inside the figure, labelled (a) to (d)</label>
        <div id="options-container">
          <?php for ($i = 1; $i <= 4; $i++): ?>
            <div class="option-row qe-opt" id="option-row-<?= $i ?>">
              <label class="qe-key correct-tick-label" title="Mark <?= e(option_letter($i)) ?> as a right answer">
                <input type="checkbox" class="correct-tick visually-hidden" name="correct_options[]" value="<?= $i ?>" <?= in_array($i, $correct, true) ? 'checked' : '' ?> onchange="window.qbank.enforceSingleTick(this)">
                <span><?= e(option_letter($i)) ?></span>
              </label>
              <div class="qe-opt-body option-text-wrap">
                <textarea name="option<?= $i ?>" id="f-opt<?= $i ?>" class="form-control katex-editor" rows="2" maxlength="5000" aria-label="Option <?= e(option_letter($i)) ?>" placeholder="Option <?= e(option_letter($i)) ?>"><?= e((string)$q['option' . $i]) ?></textarea>
                <div class="katex-preview qe-opt-preview" id="preview-opt<?= $i ?>"></div>
              </div>
            </div>
          <?php endfor; ?>
        </div>
      </section>

      <!-- Numerical answer -->
      <section class="panel qe-card" id="numerical-area" style="display: none;">
        <div class="qe-card-head"><h2>Answer</h2></div>
        <div class="qe-num">
          <div>
            <label for="f-num-ans" class="qe-label">Answer</label>
            <input type="number" step="any" name="numerical_answer" id="f-num-ans" class="form-control" value="<?= e((string)$q['numerical_answer'] !== '' && $q['numerical_answer'] !== null ? TeacherTest::num((float)$q['numerical_answer']) : '') ?>">
          </div>
          <div>
            <label for="f-num-tol" class="qe-label">Tolerance (±) <span class="cell-sub">optional</span></label>
            <input type="number" step="any" min="0" name="numerical_tolerance" id="f-num-tol" class="form-control" value="<?= e((float)($q['numerical_tolerance'] ?: 0) ? TeacherTest::num((float)$q['numerical_tolerance']) : '') ?>">
          </div>
        </div>
        <p class="hint">A student's answer within the tolerance of the answer is marked right.</p>
      </section>

      <!-- Written answer -->
      <section class="panel qe-card" id="written-area" style="display: none;">
        <div class="qe-card-head"><h2>Written answer</h2></div>
        <div class="qe-num">
          <div>
            <label for="f-marks" class="qe-label">Marks it is worth</label>
            <input type="number" step="0.5" min="0.5" max="100" name="marks" id="f-marks" class="form-control" value="<?= e($q['marks'] ?? '' ? TeacherTest::num((float)$q['marks']) : '') ?>">
          </div>
        </div>
        <p class="hint">Students type the answer or add photos of their working; you give the marks by hand after the test. Write a model answer below: students see it with your marks once you publish the results.</p>
      </section>

      <!-- Solution -->
      <section class="panel qe-card">
        <div class="qe-card-head"><h2>Solution</h2><span class="cell-sub">optional; students see it after you publish the results</span></div>
        <div class="qe-field">
          <label for="f-solution" class="visually-hidden">Solution</label>
          <textarea name="solution" id="f-solution" class="form-control katex-editor" rows="5" maxlength="20000"><?= e((string)$q['solution']) ?></textarea>
          <div class="qe-preview-label" aria-hidden="true">Preview</div>
          <div class="katex-preview" id="preview-solution"></div>
        </div>
        <?php $qeFigure('solution_image', 'img-preview-sol', $q['solution_image'] ?? null, 'Solution figure', 'Remove the figure'); ?>
      </section>
    </div>

    <aside class="qe-side">
      <section class="panel qe-card qe-save">
        <button type="submit" class="btn btn-primary qe-save-btn">Save question</button>
        <div class="qe-save-links">
          <?php if (!$old): ?><button type="submit" name="another" value="1" class="btn">Save and write another</button><?php endif; ?>
          <a href="<?= e($cancelHref) ?>" class="btn">Cancel</a>
        </div>
        <p class="qe-keys cell-sub"><kbd>Ctrl</kbd> + <kbd>S</kbd> saves.</p>
      </section>

      <section class="panel qe-card">
        <div class="qe-card-head"><h2>Where it goes</h2></div>
        <div class="qe-field">
          <label for="f-chap" class="qe-label">Chapter</label>
          <select name="chapter_id" id="f-chap" class="form-control" required>
            <option value="">Choose a chapter</option>
            <?php foreach ($chapters as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$q['chapter_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?> — <?= e((string)$c['category']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div>
          <span class="qe-label" id="qe-level-label">Level</span>
          <div class="qe-seg qe-seg-fill" role="radiogroup" aria-labelledby="qe-level-label">
            <?php foreach (TeacherTest::LEVELS as $k => $label): ?>
              <label><input type="radio" class="visually-hidden" name="difficulty" value="<?= e($k) ?>" <?= $q['difficulty'] === $k ? 'checked' : '' ?>><span><?= e($label) ?></span></label>
            <?php endforeach; ?>
          </div>
        </div>
      </section>
    </aside>

    <?php // On a phone the side comes after the form: Save stays in reach at the foot of the screen. ?>
    <div class="qe-bar">
      <a href="<?= e($cancelHref) ?>" class="btn">Cancel</a>
      <button type="submit" class="btn btn-primary">Save question</button>
    </div>
  </form>
<?php endif; ?>
</div>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-text.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/qbank.js')) ?>"></script>
<script>
  // A written answer has no options and no key, only the marks it is worth
  // (qbank.js knows nothing of it, so this runs after it). The line above the
  // options says how many may be right; an option's preview shows only for
  // maths; Ctrl+S saves; leaving with changes not saved asks first.
  (function () {
    var form = document.getElementById('question-form');
    if (!form) return;
    var hint = document.getElementById('qe-key-hint');
    function note() {
      var t = form.querySelector('input[name="question_type"]:checked');
      var type = t ? t.value : '';
      if (hint) hint.textContent = type === 'multiple' ? 'Press the letter of every right option.' : 'Press the letter of the right option.';
      var written = type === 'subjective';
      document.getElementById('written-area').style.display = written ? 'block' : 'none';
      if (written) {
        document.getElementById('options-area').style.display = 'none';
        document.getElementById('numerical-area').style.display = 'none';
      }
    }
    form.querySelectorAll('input[name="question_type"]').forEach(function (r) { r.addEventListener('change', note); });
    window.addEventListener('load', note);

    form.querySelectorAll('.qe-opt textarea').forEach(function (ta) {
      var pv = document.getElementById(ta.id.replace('f-', 'preview-'));
      function plain() { if (pv) pv.classList.toggle('is-plain', !/[$\\]|\[\[/.test(ta.value)); }
      ta.addEventListener('input', plain);
      plain();
    });

    var dirty = false;
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('change', function () { dirty = true; });
    form.addEventListener('submit', function () { dirty = false; });
    document.querySelectorAll('.qe a.btn').forEach(function (a) { a.addEventListener('click', function () { dirty = false; }); });
    window.addEventListener('beforeunload', function (ev) {
      if (!dirty) return;
      ev.preventDefault();
      ev.returnValue = '';
    });
    document.addEventListener('keydown', function (ev) {
      if ((ev.ctrlKey || ev.metaKey) && !ev.altKey && (ev.key === 's' || ev.key === 'S')) {
        ev.preventDefault();
        if (form.requestSubmit) form.requestSubmit(); else form.submit();
      }
    });
  })();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
