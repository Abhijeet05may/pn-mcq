<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Chapter.php';
require_once __DIR__ . '/../lib/Question.php';

Auth::require(AREA_QBANK);

$id = (int)($_GET['id'] ?? 0);
$q = $id ? Question::find($id) : Question::blank();

if ($id && !$q) {
  flash('Question not found.', 'error');
  redirect('qbank/questions.php');
}

// An AI question goes back to the AI questions list it was opened from.
$listPage = ($q['source'] ?? '') === 'ai' ? 'ai_questions.php' : 'questions.php';
// An uploaded mock paper's question goes back to its paper (lib/MockPaper.php).
$mockOf = ($q['source'] ?? '') === 'mock' ? MockPaper::ofQuestion($id) : null;

$errors = [];
$duplicateWarning = [];
$showOptions = 4; // default to 4

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_check();

  // Re-populate from POST so the form doesn't lose data on error
  $q = array_merge($q, $_POST);
  if (!isset($_POST['correct_options'])) {
    $q['correct_options'] = ''; // It's a checkbox array or radio, might be missing
  } elseif (is_array($_POST['correct_options'])) {
    $q['correct_options'] = implode(',', $_POST['correct_options']);
  } else {
    $q['correct_options'] = (string)$_POST['correct_options'];
  }

  $q['options_in_figure'] = !empty($_POST['options_in_figure']) ? 1 : 0;
  $q['is_active'] = !empty($_POST['is_active']) ? 1 : 0;

  // Convert chapter_id, passage_id to int/null for validation
  $q['chapter_id'] = !empty($_POST['chapter_id']) ? (int)$_POST['chapter_id'] : null;
  $q['passage_id'] = !empty($_POST['passage_id']) ? (int)$_POST['passage_id'] : null;

  $errors = Question::validate($q, $_FILES, $id ? (Question::find($id) ?? []) : []);

  if (empty($errors)) {
    // The same question already in the chapter stops the save until the
    // box is ticked; one only alike is saved, with a note.
    $repeat = Question::repeats([(string)$q['question']], (int)$q['chapter_id'], $id ? [$id] : [])[0];
    $near = $q['passage_id'] ? [] : $repeat['near'];

    if ($repeat['same'] && empty($_POST['force_duplicate_save'])) {
      $duplicateWarning = $repeat['same'];
    } else {
      try {
        // $q, not $_POST. The two differ: correct_options
        // arrives as a checkbox array and is flattened into $q
        // above. Validating one copy and saving the other is
        // how an empty answer key gets past a passing form.
        $savedId = Question::save($q, $_FILES, $id ?: null);
        // Explanations written for the old wording or answer key would
        // now be wrong; the next student to ask gets a fresh one.
        Ai::forgetQuestion((int)$savedId);
        flash('Question saved successfully.', 'success');
        if ($near) {
          $parts = [];
          foreach (array_slice($near, 0, 3, true) as $nearId => $why) {
            $parts[] = '#' . $nearId . ' (' . Question::nearWhy($why) . ')';
          }
          flash('It is like ' . implode(', ', $parts) . (count($near) > 3 ? ' and ' . (count($near) - 3) . ' more' : '')
            . ' in this chapter. Check it is not a repeat.', 'warn');
        }
        if ($mockOf) {
          redirect('qbank/mock_paper.php?id=' . (int)$mockOf['id'] . '#q');
        }
        redirect('qbank/' . $listPage . ($q['chapter_id'] ? '?chapter_id=' . $q['chapter_id'] : ''));
      } catch (Exception $e) {
        $errors[] = error_text($e);
      }
    }
  }
}

// Determine how many option rows to show (4, 5, or 6) based on existing data
for ($i = 6; $i >= 5; $i--) {
  if (trim((string)($q["option$i"] ?? '')) !== '' || !empty($q["option{$i}_image"])) {
    $showOptions = $i;
    break;
  }
}

// A question opened to read: what else in its chapter repeats it or is like it.
$alike = ['same' => [], 'near' => []];
if ($id && $_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($q['chapter_id'])) {
  $alike = Question::repeats([(string)$q['question']], (int)$q['chapter_id'], [$id])[0];
  if (!empty($q['passage_id'])) {
    $alike['near'] = [];
  }
}

// Chapters are unique by (name, category), so two can share a name.
// Without the category beside it the list shows the same word twice
// and there is no way to tell which one is which.
$chapters = Subject::chapters();
require_once __DIR__ . '/../includes/chapter_options.php';

$passages = Db::all("SELECT id, title, content, image FROM passages ORDER BY created_at DESC");
// The live preview shows the chosen passage above the question (assets/js/question-preview.js).
$passageData = [];
foreach ($passages as $p) {
  $passageData[(int)$p['id']] = ['c' => (string)$p['content'], 'img' => !empty($p['image']) ? image_url((string)$p['image']) : ''];
}

$pageTitle = $id ? 'Edit Question' : 'New Question';
$area = AREA_QBANK;
$navKey = 'questions';
require __DIR__ . '/../includes/header.php';
?>

<?php
// A picture box: its thumbnail (qbank.js redraws it when a file is chosen),
// the file box and, when one is stored, a tick to remove it.
$qeFigure = static function (string $name, string $previewId, ?string $current, string $label): void { ?>
  <div class="qe-figure">
    <div class="qe-thumb" id="<?= e($previewId) ?>">
      <?php if (!empty($current)): ?>
        <img src="<?= e(image_url($current)) ?>" alt="">
      <?php else: ?>
        <span class="qe-thumb-none">No picture</span>
      <?php endif; ?>
    </div>
    <div class="qe-figure-body">
      <label class="qe-label" for="f-file-<?= e($name) ?>"><?= e($label) ?> <span class="cell-sub">optional</span></label>
      <input type="file" name="<?= e($name) ?>" id="f-file-<?= e($name) ?>" class="form-control image-upload" accept=".jpg,.jpeg,.png,.gif,.webp" data-preview="<?= e($previewId) ?>">
      <?php if (!empty($current)): ?>
        <label class="qe-remove"><input type="checkbox" name="remove_<?= e($name) ?>" value="1"> Remove this picture</label>
      <?php endif; ?>
    </div>
  </div>
<?php };
$correctList = parse_options((string)$q['correct_options']);
$verified = null;
if ($id && Question::verifyReady() && ($vrow = Question::find($id))) {
  $checker = $vrow['verified_by'] ? (string)(Db::value('SELECT display_name FROM admin_users WHERE id = ?', [(int)$vrow['verified_by']]) ?? 'a checker') : 'a checker';
  $verified = ['row' => $vrow, 'by' => $checker];
}
$cancelHref = $listPage . ($q['chapter_id'] ? '?chapter_id=' . $q['chapter_id'] : '');
?>

<div class="qe">
  <div class="qe-notices">
    <?php if ($mockOf): ?>
      <div class="notice notice-info">This question belongs to the uploaded mock test
        <a href="<?= e(url('qbank/mock_paper.php?id=' . (int)$mockOf['id'])) ?>"><?= e((string)$mockOf['name']) ?></a> only: it stays out of the bank and practice, whatever "Visible" says.</div>
    <?php endif; ?>

    <?php if ($errors): ?>
      <div class="notice notice-error">
        <strong>Could not save:</strong>
        <ul class="qe-list">
          <?php foreach ($errors as $e): ?>
            <li><?= e($e) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <?php // Checking (migration 062): what a checker said; a pass shows in the bar above the form.
    if ($verified && !empty($verified['row']['verify_note']) && empty($verified['row']['verified_at'])): ?>
      <div class="notice notice-warn"><strong>Sent back by <?= e($verified['by']) ?>:</strong> <?= e((string)$verified['row']['verify_note']) ?> <span class="cell-sub">Put it right and save: it goes back to be checked.</span></div>
    <?php endif; ?>

    <?php if ($alike['same'] || $alike['near']):
      $alikeLinks = [];
      foreach ($alike['same'] as $sameId) {
        $alikeLinks[] = [$sameId, 'the same question'];
      }
      foreach ($alike['near'] as $nearId => $why) {
        $alikeLinks[] = [$nearId, Question::nearWhy($why)];
      } ?>
      <div class="notice notice-<?= $alike['same'] ? 'warn' : 'info' ?>">
        <strong>Also in this chapter:</strong>
        <?php foreach (array_slice($alikeLinks, 0, 5) as $n => [$otherId, $why]): ?><?= $n ? '; ' : '' ?><a href="question_edit.php?id=<?= (int)$otherId ?>" target="_blank" class="qe-inherit">#<?= (int)$otherId ?></a> (<?= e($why) ?>)<?php endforeach; ?><?= count($alikeLinks) > 5 ? '; and ' . (count($alikeLinks) - 5) . ' more' : '' ?>.
        <a href="<?= e(url('qbank/duplicate_question.php') . '?' . http_build_query(['view' => $alike['same'] ? null : 'near', 'chapter' => (int)$q['chapter_id'], 'search' => (string)$id])) ?>">Compare on the Duplicates page</a>
      </div>
    <?php endif; ?>

    <?php // Closed papers marked with a key this question no longer has (lib/Rescore.php).
    if ($id && Rescore::ready() && ($keyed = Question::find($id)) && $keyed['question_type'] !== 'subjective'):
      $stale = (int)Db::value("SELECT COUNT(*) FROM attempt_answers aa JOIN quiz_attempts a ON a.id = aa.attempt_id
                                WHERE aa.question_id = ? AND a.status <> 'in_progress' AND aa.marked_key IS NOT NULL AND aa.marked_key <> ?
                                  AND aa.marked_key <> 'bonus' AND aa.marked_key NOT LIKE 'either:%'", [$id, (string)Rescore::keyOf($keyed)]);
      if ($stale > 0): ?>
        <div class="notice notice-warn">
          <?= $stale ?> closed paper<?= $stale === 1 ? ' was' : 's were' ?> marked with an earlier key of this question; their marks stay until they are marked again.
          <?php if (StaffAccess::allowsPage('admin/rescore.php')): ?>
            <a href="<?= e(url('admin/rescore.php?id=' . $id)) ?>">Mark the papers again</a>
          <?php else: ?>
            An admin can mark them again.
          <?php endif; ?>
        </div>
      <?php endif;
    endif; ?>
  </div>

  <form method="post" action="" enctype="multipart/form-data" id="question-form" class="qe-form">
    <?= csrf_field() ?>

    <?php // Save, Cancel and "Visible" stay in sight while the form scrolls. ?>
    <div class="qe-top">
      <div class="qe-top-title">
        <strong><?= $id ? 'Question #' . (int)$id : 'New question' ?></strong>
        <?php if ($verified && !empty($verified['row']['verified_at'])): ?>
          <span class="qe-chip is-ok" title="Changing the text, options, key, solution or a picture takes it off.">Verified by <?= e($verified['by']) ?>, <?= e(fmt_datetime((string)$verified['row']['verified_at'])) ?></span>
        <?php elseif ($verified): ?>
          <span class="qe-chip">Not checked yet</span>
        <?php endif; ?>
      </div>
      <div class="qe-top-actions">
        <label class="qe-switch">
          <input type="checkbox" class="visually-hidden" name="is_active" value="1" <?= $q['is_active'] ? 'checked' : '' ?>>
          <span class="qe-switch-track" aria-hidden="true"></span>
          <span>Visible to students</span>
        </label>
        <a href="<?= e($cancelHref) ?>" class="btn qe-top-cancel">Cancel</a>
        <?php if ($id): ?><a href="question_history.php?id=<?= $id ?>" class="btn">History</a><?php endif; ?>
        <button type="submit" class="btn btn-primary qe-save-btn" title="Ctrl + S saves">Save question</button>
      </div>
    </div>

    <?php if ($duplicateWarning): ?>
      <div class="notice notice-warn qe-dup">
        <strong>This looks like a duplicate.</strong>
        The same question is already in this chapter:
        <?php foreach ($duplicateWarning as $n => $dupId): ?><?= $n ? ', ' : '' ?><a href="question_edit.php?id=<?= (int)$dupId ?>" target="_blank" class="qe-inherit">#<?= (int)$dupId ?></a><?php endforeach; ?>.
        <label class="qe-check"><input type="checkbox" name="force_duplicate_save" value="1"> I know, save another copy anyway</label>
      </div>
    <?php endif; ?>

    <div class="qe-grid">
      <div class="qe-main">
        <!-- 1. Where it goes -->
        <section class="panel qe-card">
          <div class="qe-card-head"><h2><span class="qe-step">1</span> Where it goes</h2></div>
          <div class="qe-where">
            <?= subject_field($chapters, (int)($q['chapter_id'] ?? 0)) ?>
            <div class="qe-field">
              <label for="f-chap" class="qe-label">Chapter</label>
              <select name="chapter_id" id="f-chap" class="form-control" required>
                <option value="">Choose a chapter</option>
                <?= chapter_options($chapters, (int)($q['chapter_id'] ?? 0)) ?>
              </select>
            </div>

            <?php if (Question::topicReady()):
              // The chapter's own topics (migration 061); the script below swaps them when the chapter changes.
              $topicsByChapter = Topic::byChapter(); ?>
              <div class="qe-field">
                <label for="f-topic" class="qe-label">Topic <span class="cell-sub">optional</span></label>
                <select name="topic_id" id="f-topic" class="form-control" data-chosen="<?= (int)($q['topic_id'] ?? 0) ?>">
                  <option value="">No topic</option>
                  <?php foreach ($topicsByChapter[(int)($q['chapter_id'] ?? 0)] ?? [] as $t): ?>
                    <option value="<?= (int)$t['id'] ?>" <?= (int)($q['topic_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option>
                  <?php endforeach; ?>
                </select>
                <script type="application/json" id="f-topic-data"><?= json_encode($topicsByChapter, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
              </div>
            <?php endif; ?>

            <div class="qe-field">
              <label for="f-cat-field" class="qe-label">Course</label>
              <select name="category" id="f-cat-field" class="form-control" required>
                <option value="">Choose a course</option>
                <?php foreach (Course::names() as $cat): ?>
                  <option value="<?= e($cat) ?>" <?= $q['category'] === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="qe-field">
              <span class="qe-label" id="qe-level-label">Difficulty</span>
              <div class="qe-seg qe-seg-fill" role="radiogroup" aria-labelledby="qe-level-label">
                <?php foreach (['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'] as $val => $label): ?>
                  <label><input type="radio" class="visually-hidden" name="difficulty" value="<?= $val ?>" required <?= $q['difficulty'] === $val ? 'checked' : '' ?>><span><?= $label ?></span></label>
                <?php endforeach; ?>
              </div>
            </div>
          </div>
        </section>

        <!-- 2. The question -->
        <section class="panel qe-card">
          <div class="qe-card-head"><h2><span class="qe-step">2</span> Question</h2></div>

          <div class="qe-row">
            <div>
              <span class="qe-label" id="qe-type-label">Type</span>
              <div class="qe-seg" role="radiogroup" aria-labelledby="qe-type-label">
                <?php foreach (['single' => 'Single correct', 'multiple' => 'One or more', 'numerical' => 'Numerical', 'passage' => 'Passage'] as $val => $label): ?>
                  <label><input type="radio" class="visually-hidden" name="question_type" value="<?= $val ?>" <?= $q['question_type'] === $val ? 'checked' : '' ?> onchange="window.qbank.switchType()"><span><?= $label ?></span></label>
                <?php endforeach; ?>
              </div>
            </div>
            <div class="qe-passage" id="passage-select-wrap">
              <label for="f-passage" class="qe-label">Passage</label>
              <select name="passage_id" id="f-passage" class="form-control">
                <option value="">Choose the passage</option>
                <?php foreach ($passages as $p): ?>
                  <option value="<?= $p['id'] ?>" <?= $q['passage_id'] == $p['id'] ? 'selected' : '' ?>><?= e($p['title'] ?: 'Passage #' . $p['id']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="qe-field">
            <label for="f-question" class="qe-label">Question text</label>
            <textarea name="question" id="f-question" class="form-control katex-editor rich-editor" rows="6" required
                      data-upload="<?= e(url('qbank/rich_image.php')) ?>" data-kind="question"><?= e($q['question']) ?></textarea>
            <?php // Shown only while the text holds a picture: its buttons (move, size, replace, remove) sit on it. ?>
            <div class="qe-inline-pics">
              <div class="qe-preview-label" aria-hidden="true">Pictures in the text</div>
              <div class="katex-preview" id="preview-question"></div>
            </div>
          </div>

          <?php $qeFigure('image', 'img-preview-q', $q['image'] ?? null, 'Question figure'); ?>

          <div id="options-in-figure-wrap">
            <label class="qe-check">
              <input type="checkbox" name="options_in_figure" id="f-options-in-figure" value="1" <?= $q['options_in_figure'] ? 'checked' : '' ?> onchange="window.qbank.toggleFigureOptions()">
              The choices are inside the figure above
            </label>
            <div class="hint">Tick it when the figure holds the four options labelled (a) to (d); the text boxes for them are then switched off.</div>
          </div>
        </section>

        <!-- 3. Options (single, one or more, passage) -->
        <section class="panel qe-card" id="options-area">
          <div class="qe-card-head">
            <h2><span class="qe-step">3</span> Options &amp; answer</h2>
            <span class="cell-sub" id="qe-key-hint">Press the letter of the right option.</span>
          </div>

          <div id="options-container">
            <?php for ($i = 1; $i <= 6; $i++):
              $hasPic = !empty($q["option{$i}_image"]); ?>
              <div class="option-row qe-opt" id="option-row-<?= $i ?>" style="display: <?= $i <= $showOptions ? 'flex' : 'none' ?>;">
                <label class="qe-key correct-tick-label" title="Mark <?= option_letter($i) ?> as a right answer">
                  <input type="checkbox" class="correct-tick visually-hidden" name="correct_options[]" value="<?= $i ?>" <?= in_array($i, $correctList, true) ? 'checked' : '' ?> onchange="window.qbank.enforceSingleTick(this)">
                  <span><?= option_letter($i) ?></span>
                </label>
                <div class="qe-opt-body option-text-wrap">
                  <textarea name="option<?= $i ?>" id="f-opt<?= $i ?>" class="form-control katex-editor" rows="2" aria-label="Option <?= option_letter($i) ?>" placeholder="Option <?= option_letter($i) ?>"><?= e($q["option$i"] ?? '') ?></textarea>
                  <div class="katex-preview qe-opt-preview" id="preview-opt<?= $i ?>"></div>
                  <details class="qe-pic"<?= $hasPic ? ' open' : '' ?>>
                    <summary><?= $hasPic ? 'Picture' : 'Add a picture' ?></summary>
                    <?php $qeFigure("option{$i}_image", "img-preview-opt{$i}", $q["option{$i}_image"] ?? null, 'Option ' . option_letter($i) . ' picture'); ?>
                  </details>
                </div>
                <?php if ($i > MIN_OPTIONS): // (a) to (d) are always there; only the last extra one can go. ?>
                  <button type="button" class="qe-opt-remove" data-remove-option="<?= $i ?>" title="Remove option <?= option_letter($i) ?>" hidden>Remove</button>
                <?php endif; ?>
              </div>
            <?php endfor; ?>
          </div>

          <p class="qe-opt-missing" id="qe-opt-missing" role="alert" hidden></p>
          <div class="qe-opt-foot">
            <div id="add-option-wrap" <?= $showOptions >= 6 ? 'hidden' : '' ?>>
              <button type="button" class="btn btn-sm" onclick="window.qbank.addOption()">+ Add option <?= option_letter($showOptions + 1) ?></button>
            </div>
            <span class="cell-sub">Options (a) to (d) are needed. Add (e) and (f) only when the question has them.</span>
          </div>
        </section>

        <!-- 3. Numerical answer -->
        <section class="panel qe-card" id="numerical-area" style="display: none;">
          <div class="qe-card-head"><h2><span class="qe-step">3</span> Answer</h2></div>
          <div class="qe-num">
            <div>
              <label for="f-num-ans" class="qe-label">Answer</label>
              <input type="number" step="any" name="numerical_answer" id="f-num-ans" class="form-control" value="<?= e((string)$q['numerical_answer']) ?>">
            </div>
            <div>
              <label for="f-num-tol" class="qe-label">Tolerance (±)</label>
              <input type="number" step="any" name="numerical_tolerance" id="f-num-tol" class="form-control" value="<?= e((string)$q['numerical_tolerance']) ?>" min="0">
            </div>
          </div>
          <p class="hint">A student's answer within the tolerance of the answer is marked right.</p>
        </section>

        <!-- 4. Solution -->
        <section class="panel qe-card">
          <div class="qe-card-head"><h2><span class="qe-step">4</span> Solution</h2><span class="cell-sub">optional</span></div>
          <div class="qe-field">
            <label for="f-solution" class="visually-hidden">Solution</label>
            <textarea name="solution" id="f-solution" class="form-control katex-editor rich-editor" rows="5"
                      data-upload="<?= e(url('qbank/rich_image.php')) ?>" data-kind="solution"><?= e($q['solution']) ?></textarea>
            <div class="qe-inline-pics">
              <div class="qe-preview-label" aria-hidden="true">Pictures in the text</div>
              <div class="katex-preview" id="preview-solution"></div>
            </div>
          </div>
          <?php $qeFigure('solution_image', 'img-preview-sol', $q['solution_image'] ?? null, 'Solution figure'); ?>
        </section>
      </div>

      <aside class="qe-side">
        <?php // The question as a student sees it, drawn from the form as it is typed (assets/js/question-preview.js). ?>
        <section class="panel qe-card qe-live" id="qe-live" aria-labelledby="qe-live-title">
          <div class="qe-live-head">
            <div>
              <h2 id="qe-live-title">Live preview</h2>
              <span class="cell-sub">What the student sees</span>
            </div>
            <button type="button" class="btn btn-sm qe-live-close" data-qe-live-close>Close</button>
          </div>
          <label class="qe-check qe-live-toggle"><input type="checkbox" id="qe-live-key"> Show the answer and solution</label>
          <div class="qe-live-body" id="qe-live-body">
            <p class="qe-live-note">The preview needs JavaScript.</p>
          </div>
        </section>

        <?php if (Ai::enabled() || ($id && AiFixer::enabled())): ?>
          <section class="panel qe-card">
            <div class="qe-card-head"><h2>AI</h2></div>
            <?php if (Ai::enabled()): ?>
              <p class="hint qe-tight">Works on what is in the form now, saved or not. Nothing changes until you save; figures are not sent.</p>
              <div class="qe-ai-btns">
                <button type="button" class="btn btn-sm" data-qai="solution">Draft a solution</button>
                <button type="button" class="btn btn-sm" data-qai="check">Check this question</button>
                <button type="button" class="btn btn-sm" data-qai="tags">Suggest difficulty and chapter</button>
              </div>
              <div id="qai-out" class="notice notice-info qe-ai-out" hidden></div>
            <?php endif; ?>
            <?php if ($id && AiFixer::enabled()): ?>
              <p class="hint qe-tight">The AI fixer checks the saved version, figures included. Nothing changes until you accept a fix.</p>
              <div class="qe-ai-btns"><button type="button" class="btn btn-sm" id="aifix-one">Check with AI fixer</button></div>
              <div id="aifix-out" class="notice notice-info qe-ai-out" hidden></div>
            <?php endif; ?>
          </section>
        <?php endif; ?>

        <?php // What students did with it (lib/ItemStats.php), as saved, not as typed.
        if ($id && ItemStats::ready() && ($saved = Question::find($id))):
          require_once __DIR__ . '/../includes/item_stats_view.php';
          $st = ItemStats::of([$id])[$id] ?? null; ?>
          <details class="panel qe-card istat-wrap"<?= $st && (int)$st['key_doubt'] ? ' open' : '' ?>>
            <summary>Students' results: <?= $st ? e(ItemStats::line($st)) . ((int)$st['key_doubt'] ? ' · key in doubt' : '') : 'not sat yet' ?></summary>
            <?= item_stats_box($saved, $st) ?>
          </details>
        <?php endif; ?>
      </aside>
    </div>

    <?php // Below 1100px: Save, and the preview as a full screen, stay in reach at the foot of the screen. ?>
    <div class="qe-bar">
      <button type="button" class="btn" data-qe-live-open>Preview</button>
      <a href="<?= e($cancelHref) ?>" class="btn">Cancel</a>
      <button type="submit" class="btn btn-primary">Save question</button>
    </div>
  </form>
  <script type="application/json" id="qe-passage-data"><?= json_encode($passageData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
</div>

<?php if ($id && AiFixer::enabled()): ?>
  <script>
    (function () {
      var btn = document.getElementById('aifix-one'), out = document.getElementById('aifix-out');
      btn.addEventListener('click', function () {
        var fd = new FormData();
        fd.append('_csrf', document.querySelector('#question-form input[name="_csrf"]').value);
        fd.append('question_id', <?= (int)$id ?>);
        btn.disabled = true; out.hidden = false; out.className = 'notice notice-info qe-ai-out';
        out.textContent = 'The AI is reading the question. This can take up to half a minute.';
        fetch(<?= json_encode(url('qbank/ai_fix_one.php')) ?>, { method: 'POST', body: fd, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .catch(function () { return { ok: false, error: 'Could not reach the server.' }; })
          .then(function (res) {
            btn.disabled = false;
            out.innerHTML = '';
            if (!res.ok) { out.className = 'notice notice-error qe-ai-out'; out.textContent = res.error; return; }
            var head = document.createElement('div');
            head.textContent = res.issues.length
              ? res.issues.length + ' thing(s) found' + (res.fixes ? ', ' + res.fixes + ' field(s) with a suggested fix' : '') + (res.proposal ? ', and a proposal for missing content' : '') + '.'
              : 'Nothing found.';
            out.appendChild(head);
            var ul = document.createElement('ul');
            res.issues.forEach(function (t) { var li = document.createElement('li'); li.textContent = t; ul.appendChild(li); });
            out.appendChild(ul);
            if (res.issues.length) {
              var a = document.createElement('a');
              a.href = res.review; a.className = 'btn btn-sm btn-primary'; a.textContent = 'Review and accept';
              out.appendChild(a);
            }
            out.className = 'notice ' + (res.agrees === false ? 'notice-error' : 'notice-info') + ' qe-ai-out';
          });
      });
    })();
  </script>
<?php endif; ?>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-text.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-editor.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/qbank.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/question-preview.js')) ?>"></script>
<?php if (Ai::enabled()): ?>
<script>
  (function () {
    var form = document.getElementById('question-form');
    var out = document.getElementById('qai-out');
    document.querySelectorAll('[data-qai]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var kind = btn.getAttribute('data-qai');
        if (kind === 'solution' && document.getElementById('f-solution').value.trim() !== '' &&
            !confirm('Replace the solution in the box with an AI draft? Nothing is saved until you press Save.')) return;
        // The text fields only: the figures stay on this machine.
        var fd = new FormData();
        Array.prototype.forEach.call(form.elements, function (el) {
          if (!el.name || el.type === 'file' || ((el.type === 'checkbox' || el.type === 'radio') && !el.checked)) return;
          fd.append(el.name, el.value);
        });
        fd.append('action', kind);
        var label = btn.textContent;
        btn.disabled = true; btn.textContent = 'Working…';
        out.hidden = false; out.textContent = 'The AI is reading the question. This can take up to half a minute.';
        fetch(<?= json_encode(url('qbank/ai_tools.php')) ?>, { method: 'POST', body: fd, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .catch(function () { return { ok: false, error: 'Could not reach the server.' }; })
          .then(function (res) {
            btn.disabled = false; btn.textContent = label;
            if (!res.ok) { out.textContent = res.error; return; }
            if (kind === 'solution') {
              document.getElementById('f-solution').value = res.text;
              document.getElementById('f-solution').dispatchEvent(new Event('input'));
              out.textContent = 'A draft is in the Solution box. Read it and correct it before saving.';
            } else if (kind === 'tags') {
              if (res.difficulty) { var lv = form.querySelector('input[name="difficulty"][value="' + res.difficulty + '"]'); if (lv) lv.checked = true; }
              if (res.chapter_id) { document.getElementById('f-chap').value = String(res.chapter_id); document.getElementById('f-chap').dispatchEvent(new Event('change')); }
              out.textContent = 'Suggested: ' + (res.difficulty || '—') + ', ' + (res.chapter_name || '—') + '. ' + res.reason + ' The fields are filled in; change them if you disagree.';
            } else {
              out.textContent = res.text;
            }
          });
      });
    });
  })();
</script>
<?php endif; ?>

<script>
  // A course still empty takes the chosen chapter's (1.97.0); one already chosen is never changed.
  (function () {
    var chap = document.getElementById('f-chap');
    var course = document.getElementById('f-cat-field');
    if (!chap || !course) return;
    chap.addEventListener('change', function () {
      var o = chap.options[chap.selectedIndex];
      if (course.value === '' && o && o.dataset.category) course.value = o.dataset.category;
    });
  })();
</script>

<script>
  // A topic belongs to one chapter: the list follows the chapter chosen.
  (function () {
    var chap = document.getElementById('f-chap');
    var sel = document.getElementById('f-topic');
    var data = document.getElementById('f-topic-data');
    if (!chap || !sel || !data) return;
    var byChapter = JSON.parse(data.textContent || '{}');
    chap.addEventListener('change', function () {
      var keep = sel.value;
      while (sel.options.length > 1) sel.remove(1);
      (byChapter[chap.value] || []).forEach(function (t) {
        var o = document.createElement('option');
        o.value = String(t.id);
        o.textContent = t.name;
        if (String(t.id) === keep) o.selected = true;
        sel.appendChild(o);
      });
    });
  })();
</script>

<script>
  // The line above the options says how many may be right; Ctrl+S saves; leaving
  // with changes not saved asks first (a save, or Cancel pressed on purpose, does not).
  (function () {
    var form = document.getElementById('question-form');
    var hint = document.getElementById('qe-key-hint');
    function sayKey() {
      var t = form.querySelector('input[name="question_type"]:checked');
      if (hint && t) hint.textContent = t.value === 'multiple' ? 'Press the letter of every right option.' : 'Press the letter of the right option.';
    }
    form.querySelectorAll('input[name="question_type"]').forEach(function (r) { r.addEventListener('change', sayKey); });
    sayKey();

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