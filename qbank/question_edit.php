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
$chapters = Db::all("SELECT id, name, category FROM chapters ORDER BY category, sort_order, name");
$passages = Db::all("SELECT id, title FROM passages ORDER BY created_at DESC");

$pageTitle = $id ? 'Edit Question' : 'New Question';
$area = AREA_QBANK;
$navKey = 'questions';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel" style="max-width: 900px; margin: 0 auto var(--space-6);">
  <div class="panel-body">

    <?php if ($mockOf): ?>
      <p class="hint" style="margin-top: 0;">This question belongs to the uploaded mock test
        <a href="<?= e(url('qbank/mock_paper.php?id=' . (int)$mockOf['id'])) ?>"><?= e((string)$mockOf['name']) ?></a> only: it stays out of the bank and practice, whatever "Visible" says.</p>
    <?php endif; ?>

    <?php if ($errors): ?>
      <div class="notice notice-error" style="margin-bottom: var(--space-5);">
        <strong>Could not save:</strong>
        <ul style="margin: var(--space-2) 0 0 var(--space-4);">
          <?php foreach ($errors as $e): ?>
            <li><?= e($e) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <?php // Checking (migration 062): what a checker said, or that it passed.
    if ($id && Question::verifyReady() && ($vrow = Question::find($id))):
      $checker = $vrow['verified_by'] ? (string)(Db::value('SELECT display_name FROM admin_users WHERE id = ?', [(int)$vrow['verified_by']]) ?? 'a checker') : 'a checker';
      if (!empty($vrow['verify_note']) && empty($vrow['verified_at'])): ?>
        <div class="notice notice-warn" style="margin-bottom: var(--space-4);"><strong>Sent back by <?= e($checker) ?>:</strong> <?= e((string)$vrow['verify_note']) ?> <span class="cell-sub">Put it right and save: it goes back to be checked.</span></div>
      <?php elseif (!empty($vrow['verified_at'])): ?>
        <div class="notice notice-success" style="margin-bottom: var(--space-4);">Verified by <?= e($checker) ?> on <?= e(fmt_datetime((string)$vrow['verified_at'])) ?>. <span class="cell-sub">Changing the text, options, key, solution or a picture takes the verification off.</span></div>
      <?php endif;
    endif; ?>

    <?php if ($alike['same'] || $alike['near']):
      $alikeLinks = [];
      foreach ($alike['same'] as $sameId) {
        $alikeLinks[] = [$sameId, 'the same question'];
      }
      foreach ($alike['near'] as $nearId => $why) {
        $alikeLinks[] = [$nearId, Question::nearWhy($why)];
      } ?>
      <div class="notice notice-<?= $alike['same'] ? 'warn' : 'info' ?>" style="margin-bottom: var(--space-4);">
        <strong>Also in this chapter:</strong>
        <?php foreach (array_slice($alikeLinks, 0, 5) as $n => [$otherId, $why]): ?><?= $n ? '; ' : '' ?><a href="question_edit.php?id=<?= (int)$otherId ?>" target="_blank" style="color: inherit; text-decoration: underline;">#<?= (int)$otherId ?></a> (<?= e($why) ?>)<?php endforeach; ?><?= count($alikeLinks) > 5 ? '; and ' . (count($alikeLinks) - 5) . ' more' : '' ?>.
        <a href="<?= e(url('qbank/duplicate_question.php') . '?' . http_build_query(['view' => $alike['same'] ? null : 'near', 'chapter' => (int)$q['chapter_id'], 'search' => (string)$id])) ?>">Compare on the Duplicates page</a>
      </div>
    <?php endif; ?>

    <?php // Closed papers marked with a key this question no longer has (lib/Rescore.php).
    if ($id && Rescore::ready() && ($keyed = Question::find($id)) && $keyed['question_type'] !== 'subjective'):
      $stale = (int)Db::value("SELECT COUNT(*) FROM attempt_answers aa JOIN quiz_attempts a ON a.id = aa.attempt_id
                                WHERE aa.question_id = ? AND a.status <> 'in_progress' AND aa.marked_key IS NOT NULL AND aa.marked_key <> ?
                                  AND aa.marked_key <> 'bonus' AND aa.marked_key NOT LIKE 'either:%'", [$id, (string)Rescore::keyOf($keyed)]);
      if ($stale > 0): ?>
        <div class="notice notice-warn" style="margin-bottom: var(--space-4);">
          <?= $stale ?> closed paper<?= $stale === 1 ? ' was' : 's were' ?> marked with an earlier key of this question; their marks stay until they are marked again.
          <?php if (StaffAccess::allowsPage('admin/rescore.php')): ?>
            <a href="<?= e(url('admin/rescore.php?id=' . $id)) ?>">Mark the papers again</a>
          <?php else: ?>
            An admin can mark them again.
          <?php endif; ?>
        </div>
      <?php endif;
    endif; ?>

    <?php // What students did with it (lib/ItemStats.php), as saved, not as typed.
    if ($id && ItemStats::ready() && ($saved = Question::find($id))):
      require_once __DIR__ . '/../includes/item_stats_view.php';
      $st = ItemStats::of([$id])[$id] ?? null; ?>
      <details class="istat-wrap" style="margin-bottom: var(--space-4);"<?= $st && (int)$st['key_doubt'] ? ' open' : '' ?>>
        <summary>Students' results: <?= $st ? e(ItemStats::line($st)) . ((int)$st['key_doubt'] ? ' · key in doubt' : '') : 'not sat yet' ?></summary>
        <?= item_stats_box($saved, $st) ?>
      </details>
    <?php endif; ?>

    <form method="post" action="" enctype="multipart/form-data" id="question-form">
      <?= csrf_field() ?>

      <?php if ($duplicateWarning): ?>
        <div class="notice notice-warn" style="margin-bottom: var(--space-5);">
          <strong>Warning: This looks like a duplicate.</strong>
          <p style="margin: var(--space-1) 0;">
            The same question is already in this chapter:
            <?php foreach ($duplicateWarning as $n => $dupId): ?><?= $n ? ', ' : '' ?><a href="question_edit.php?id=<?= (int)$dupId ?>" target="_blank" style="color: inherit; text-decoration: underline;">#<?= (int)$dupId ?></a><?php endforeach; ?>.
          </p>
          <label style="display: flex; align-items: center; gap: var(--space-2); margin-top: var(--space-3); font-weight: 600; cursor: pointer;">
            <input type="checkbox" name="force_duplicate_save" value="1">
            I know, save another copy anyway
          </label>
        </div>
      <?php endif; ?>

      <!-- 1. Type & Metadata -->
      <div style="display: flex; gap: var(--space-4); flex-wrap: wrap; margin-bottom: var(--space-5);">
        <div class="form-group" style="flex: 1; min-width: 200px;">
          <label class="form-label">Type</label>
          <div style="display: flex; gap: var(--space-4); flex-wrap: wrap; margin-top: 8px;">
            <?php foreach (['single' => 'Single', 'multiple' => 'One or more', 'numerical' => 'Numerical', 'passage' => 'Passage'] as $val => $label): ?>
              <label style="display: flex; align-items: center; gap: var(--space-2); cursor: pointer;">
                <input type="radio" name="question_type" value="<?= $val ?>" <?= $q['question_type'] === $val ? 'checked' : '' ?> onchange="window.qbank.switchType()">
                <?= $label ?>
              </label>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="form-group" style="flex: 1; min-width: 200px;" id="passage-select-wrap">
          <label for="f-passage" class="form-label">Passage</label>
          <select name="passage_id" id="f-passage" class="form-control">
            <option value="">-- Select Passage --</option>
            <?php foreach ($passages as $p): ?>
              <option value="<?= $p['id'] ?>" <?= $q['passage_id'] == $p['id'] ? 'selected' : '' ?>><?= e($p['title'] ?: 'Passage #' . $p['id']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <!-- 2. Question Body -->
      <div class="form-group">
        <label for="f-question" class="form-label">Question</label>
        <textarea name="question" id="f-question" class="form-control katex-editor rich-editor" rows="5" required
                  data-upload="<?= e(url('qbank/rich_image.php')) ?>" data-kind="question"><?= e($q['question']) ?></textarea>
        <div class="katex-preview" id="preview-question"></div>
      </div>

      <div class="form-group" style="background: var(--surface-sunken); padding: var(--space-3); border-radius: var(--radius); display: flex; align-items: center; gap: var(--space-4); flex-wrap: wrap;">
        <div style="flex: 1; min-width: 200px;">
          <label class="form-label">Question Figure (Optional)</label>
          <input type="file" name="image" class="form-control image-upload" accept=".jpg,.jpeg,.png,.gif,.webp" data-preview="img-preview-q">
          <?php if (!empty($q['image'])): ?>
            <div style="margin-top: var(--space-2);">
              <label style="cursor:pointer; color: var(--state-danger);">
                <input type="checkbox" name="remove_image" value="1"> Remove current image
              </label>
            </div>
          <?php endif; ?>
        </div>
        <div id="img-preview-q" style="width: 100px; height: 100px; border: 1px solid var(--border); background: var(--surface-page); display: flex; align-items: center; justify-content: center; overflow: hidden;">
          <?php if (!empty($q['image'])): ?>
            <img src="<?= e(image_url($q['image'])) ?>" style="max-width: 100%; max-height: 100%;">
          <?php else: ?>
            <span style="color: var(--text-faint); font-size: 12px;">No image</span>
          <?php endif; ?>
        </div>
      </div>

      <div class="form-group" style="margin: var(--space-4) 0;" id="options-in-figure-wrap">
        <label style="display: flex; align-items: center; gap: var(--space-2); cursor: pointer; font-weight: 500;">
          <input type="checkbox" name="options_in_figure" id="f-options-in-figure" value="1" <?= $q['options_in_figure'] ? 'checked' : '' ?> onchange="window.qbank.toggleFigureOptions()">
          The choices are inside the figure above
        </label>
        <div class="hint">Check this if the image contains the four options labelled (a) to (d). The text fields below will be disabled.</div>
      </div>

      <!-- 3. Options (Single / Multiple / Passage) -->
      <div id="options-area" style="border-top: 1px solid var(--border); padding-top: var(--space-4); margin-top: var(--space-4);">
        <h3 style="font-size: 15px; margin-bottom: var(--space-4);">Options & Correct Answer</h3>

        <?php
        $correctList = parse_options((string)$q['correct_options']);
        ?>

        <div id="options-container">
          <?php for ($i = 1; $i <= 6; $i++): ?>
            <div class="option-row" id="option-row-<?= $i ?>" style="display: <?= $i <= $showOptions ? 'flex' : 'none' ?>; gap: var(--space-3); margin-bottom: var(--space-4); align-items: flex-start; padding: var(--space-3); background: var(--surface-sunken); border-radius: var(--radius); border: 1px solid var(--border);">

              <div style="padding-top: 10px;">
                <label style="display: flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 50%; border: 2px solid var(--border-strong); background: var(--surface-page); cursor: pointer;" title="Mark correct" class="correct-tick-label">
                  <input type="checkbox" name="correct_options[]" value="<?= $i ?>" <?= in_array($i, $correctList, true) ? 'checked' : '' ?> class="correct-tick" onchange="window.qbank.enforceSingleTick(this)">
                  <span style="font-weight: bold;"><?= option_letter($i) ?></span>
                </label>
              </div>

              <div style="flex: 1;" class="option-text-wrap">
                <textarea name="option<?= $i ?>" id="f-opt<?= $i ?>" class="form-control katex-editor" rows="2" placeholder="Text for option <?= option_letter($i) ?>"><?= e($q["option$i"] ?? '') ?></textarea>
                <div class="katex-preview" id="preview-opt<?= $i ?>" style="min-height: 24px;"></div>
                
                <div class="form-group" style="margin-top: var(--space-4); background: var(--surface-sunken); padding: var(--space-3); border-radius: var(--radius); display: flex; align-items: center; gap: var(--space-4); flex-wrap: wrap;">
                  <div style="flex: 1; min-width: 200px;">
                    <label class="form-label">Option Figure (Optional)</label>
                    <input type="file" name="option<?= $i ?>_image" class="form-control image-upload" accept=".jpg,.jpeg,.png,.gif,.webp" data-preview="img-preview-opt<?= $i ?>">
                    <?php if (!empty($q["option{$i}_image"])): ?>
                      <div style="margin-top: var(--space-2);">
                        <label style="cursor:pointer; color: var(--state-danger);">
                          <input type="checkbox" name="remove_option<?= $i ?>_image" value="1"> Remove current image
                        </label>
                      </div>
                    <?php endif; ?>
                  </div>
                  <div id="img-preview-opt<?= $i ?>" style="width: 100px; height: 100px; border: 1px solid var(--border); background: var(--surface-page); display: flex; align-items: center; justify-content: center; overflow: hidden; flex-shrink: 0;">
                    <?php if (!empty($q["option{$i}_image"])): ?>
                      <img src="<?= e(image_url($q["option{$i}_image"])) ?>" style="max-width: 100%; max-height: 100%;">
                    <?php else: ?>
                      <span style="color: var(--text-faint); font-size: 12px;">No image</span>
                    <?php endif; ?>
                  </div>
                </div>
              </div>

            </div>
          <?php endfor; ?>
        </div>

        <div style="margin-bottom: var(--space-4);" id="add-option-wrap" <?= $showOptions >= 6 ? 'hidden' : '' ?>>
          <button type="button" class="btn" onclick="window.qbank.addOption()">+ Add option <?= option_letter($showOptions + 1) ?></button>
        </div>
      </div>

      <!-- 4. Answer (Numerical) -->
      <div id="numerical-area" style="border-top: 1px solid var(--border); padding-top: var(--space-4); margin-top: var(--space-4); display: none;">
        <h3 style="font-size: 15px; margin-bottom: var(--space-4);">Numerical Answer</h3>
        <div style="display: flex; gap: var(--space-4);">
          <div class="form-group" style="width: 150px;">
            <label for="f-num-ans" class="form-label">Answer Value</label>
            <input type="number" step="any" name="numerical_answer" id="f-num-ans" class="form-control" value="<?= e((string)$q['numerical_answer']) ?>">
          </div>
          <div class="form-group" style="width: 150px;">
            <label for="f-num-tol" class="form-label">Tolerance (±)</label>
            <input type="number" step="any" name="numerical_tolerance" id="f-num-tol" class="form-control" value="<?= e((string)$q['numerical_tolerance']) ?>" min="0">
          </div>
        </div>
      </div>

      <!-- 5. Solution -->
      <div style="border-top: 1px solid var(--border); padding-top: var(--space-4); margin-top: var(--space-4);">
        <h3 style="font-size: 15px; margin-bottom: var(--space-4);">Solution (Optional)</h3>

        <div class="form-group">
          <textarea name="solution" id="f-solution" class="form-control katex-editor rich-editor" rows="4"
                    data-upload="<?= e(url('qbank/rich_image.php')) ?>" data-kind="solution"><?= e($q['solution']) ?></textarea>
          <div class="katex-preview" id="preview-solution"></div>
        </div>

        <div class="form-group" style="background: var(--surface-sunken); padding: var(--space-3); border-radius: var(--radius); display: flex; align-items: center; gap: var(--space-4); flex-wrap: wrap;">
          <div style="flex: 1; min-width: 200px;">
            <label class="form-label">Solution Figure</label>
            <input type="file" name="solution_image" class="form-control image-upload" accept=".jpg,.jpeg,.png,.gif,.webp" data-preview="img-preview-sol">
            <?php if (!empty($q['solution_image'])): ?>
              <div style="margin-top: var(--space-2);">
                <label style="cursor:pointer; color: var(--state-danger);">
                  <input type="checkbox" name="remove_solution_image" value="1"> Remove current image
                </label>
              </div>
            <?php endif; ?>
          </div>
          <div id="img-preview-sol" style="width: 100px; height: 100px; border: 1px solid var(--border); background: var(--surface-page); display: flex; align-items: center; justify-content: center; overflow: hidden;">
            <?php if (!empty($q['solution_image'])): ?>
              <img src="<?= e(image_url($q['solution_image'])) ?>" style="max-width: 100%; max-height: 100%;">
            <?php else: ?>
              <span style="color: var(--text-faint); font-size: 12px;">No image</span>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- 6. Categorisation & Settings -->
      <div style="border-top: 1px solid var(--border); padding-top: var(--space-4); margin-top: var(--space-4); display: flex; gap: var(--space-4); flex-wrap: wrap;">
        <div class="form-group" style="flex: 1; min-width: 200px;">
          <label for="f-chap" class="form-label">Chapter</label>
          <select name="chapter_id" id="f-chap" class="form-control" required>
            <option value="">-- Select --</option>
            <?php foreach ($chapters as $ch): ?>
              <option value="<?= $ch['id'] ?>" data-category="<?= e($ch['category']) ?>" <?= $q['chapter_id'] == $ch['id'] ? 'selected' : '' ?>><?= e($ch['name']) ?> — <?= e($ch['category']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <?php if (Question::topicReady()):
          // The chapter's own topics (migration 061); the script below swaps them when the chapter changes.
          $topicsByChapter = Topic::byChapter(); ?>
          <div class="form-group" style="flex: 1; min-width: 200px;">
            <label for="f-topic" class="form-label">Topic <span class="cell-sub">optional</span></label>
            <select name="topic_id" id="f-topic" class="form-control" data-chosen="<?= (int)($q['topic_id'] ?? 0) ?>">
              <option value="">— No topic —</option>
              <?php foreach ($topicsByChapter[(int)($q['chapter_id'] ?? 0)] ?? [] as $t): ?>
                <option value="<?= (int)$t['id'] ?>" <?= (int)($q['topic_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <script type="application/json" id="f-topic-data"><?= json_encode($topicsByChapter, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
          </div>
        <?php endif; ?>

        <div class="form-group" style="flex: 1; min-width: 200px;">
          <label for="f-cat-field" class="form-label">Category</label>
          <select name="category" id="f-cat-field" class="form-control" required>
            <option value="">-- Select --</option>
            <?php foreach (Course::names() as $cat): ?>
              <option value="<?= e($cat) ?>" <?= $q['category'] === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group" style="flex: 1; min-width: 150px;">
          <label for="f-diff-field" class="form-label">Difficulty</label>
          <select name="difficulty" id="f-diff-field" class="form-control" required>
            <option value="easy" <?= $q['difficulty'] === 'easy' ? 'selected' : '' ?>>Easy</option>
            <option value="medium" <?= $q['difficulty'] === 'medium' ? 'selected' : '' ?>>Medium</option>
            <option value="hard" <?= $q['difficulty'] === 'hard' ? 'selected' : '' ?>>Hard</option>
          </select>
        </div>

        <div class="form-group" style="width: 100%; padding-top: var(--space-2);">
          <label style="display: flex; align-items: center; gap: var(--space-2); cursor: pointer;">
            <input type="checkbox" name="is_active" value="1" <?= $q['is_active'] ? 'checked' : '' ?>>
            <span class="form-label" style="margin: 0;">Visible to students</span>
          </label>
        </div>
      </div>

      <?php if (Ai::enabled()): ?>
        <div class="ai-panel" style="border-top: 1px solid var(--border); padding-top: var(--space-4); margin-top: var(--space-4);">
          <h3 style="font-size: 15px; margin-bottom: var(--space-2);">AI assistant</h3>
          <p class="hint" style="margin-top: 0;">Works on what is in the form now, saved or not. Nothing is changed until you save; figures are not sent, so the AI cannot see them.</p>
          <div style="display: flex; gap: var(--space-2); flex-wrap: wrap;">
            <button type="button" class="btn btn-sm" data-qai="solution">Draft a solution</button>
            <button type="button" class="btn btn-sm" data-qai="check">Check this question</button>
            <button type="button" class="btn btn-sm" data-qai="tags">Suggest difficulty and chapter</button>
          </div>
          <div id="qai-out" class="notice notice-info" style="margin-top: var(--space-3); white-space: pre-wrap;" hidden></div>
        </div>
      <?php endif; ?>

      <?php if ($id && AiFixer::enabled()): ?>
        <div style="border-top: 1px solid var(--border); padding-top: var(--space-4); margin-top: var(--space-4);">
          <h3 style="font-size: 15px; margin-bottom: var(--space-2);">AI fixer</h3>
          <p class="hint" style="margin-top: 0;">Checks the saved version: wording, LaTeX, the solution, the options, the key and the figures. Nothing changes until you accept a fix.</p>
          <button type="button" class="btn btn-sm" id="aifix-one">Check with AI</button>
          <div id="aifix-out" class="notice notice-info" style="margin-top: var(--space-3);" hidden></div>
        </div>
        <script>
          (function () {
            var btn = document.getElementById('aifix-one'), out = document.getElementById('aifix-out');
            btn.addEventListener('click', function () {
              var fd = new FormData();
              fd.append('_csrf', document.querySelector('#question-form input[name="_csrf"]').value);
              fd.append('question_id', <?= (int)$id ?>);
              btn.disabled = true; out.hidden = false; out.className = 'notice notice-info';
              out.textContent = 'The AI is reading the question. This can take up to half a minute.';
              fetch(<?= json_encode(url('qbank/ai_fix_one.php')) ?>, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .catch(function () { return { ok: false, error: 'Could not reach the server.' }; })
                .then(function (res) {
                  btn.disabled = false;
                  out.innerHTML = '';
                  if (!res.ok) { out.className = 'notice notice-error'; out.textContent = res.error; return; }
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
                  out.className = 'notice ' + (res.agrees === false ? 'notice-error' : 'notice-info');
                });
            });
          })();
        </script>
      <?php endif; ?>

      <div style="border-top: 1px solid var(--border); padding-top: var(--space-4); margin-top: var(--space-4);">
        <button type="submit" class="btn btn-primary" style="font-size: 16px; padding: 12px 24px;">Save Question</button>
        <a href="<?= e($listPage) ?><?= $q['chapter_id'] ? '?chapter_id=' . $q['chapter_id'] : '' ?>" class="btn" style="margin-left: var(--space-3);">Cancel</a>
        <?php if ($id): ?>
          <a href="question_history.php?id=<?= $id ?>" class="btn" style="margin-left: var(--space-3);">History</a>
        <?php endif; ?>
      </div>
    </form>

  </div>
</div>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-text.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-editor.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/qbank.js')) ?>"></script>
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
              if (res.difficulty) document.getElementById('f-diff-field').value = res.difficulty;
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

<style>
  /* Local style adjustments for the form */
  .correct-tick:checked+span {
    color: var(--state-success);
  }

  .katex-preview {
    margin-top: 8px;
    padding: 8px;
    background: var(--surface-page);
    border: 1px solid var(--border-strong);
    border-radius: var(--radius);
    min-height: 38px;
  }

  .katex-error {
    color: var(--state-danger);
    font-size: 13px;
    display: block;
    margin-top: 4px;
  }
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>