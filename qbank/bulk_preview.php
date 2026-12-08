<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Chapter.php';
require_once __DIR__ . '/../lib/Question.php';

Auth::require(AREA_QBANK);

if (empty($_SESSION['bulk_import'])) {
    flash('No bulk import in progress.', 'error');
    redirect('qbank/bulk_upload.php');
}

$import = $_SESSION['bulk_import'];
$chapterId = $import['chapter_id'];
$questions = &$import['questions'];
$isSheet = ($import['format'] ?? 'word') === 'excel';
// A PDF read by the AI (lib/PdfImport.php): the same ticks as a sheet, and each card's page.
$isPdf = ($import['format'] ?? 'word') === 'pdf';
$figureHint = $isPdf
    ? 'Figures are cut from the page where the AI said they are. Replace one that is cut wrongly with a PNG here.'
    : ($isSheet
    ? 'Only SVG code is read from Excel. Attach a PNG here for anything else.'
    : 'Figures drawn inside Word have no image file and cannot be extracted. Attach a PNG here.');

// Re-check duplicates and problems every time we load the preview.
// The same fingerprint is not enough to call two questions one: it drops
// signs and decimal points (QuestionMatch::signature).
$fingerprintsInBatch = [];
$nearNote = ', but a sign, decimal or symbol differs, so it is not counted as a repeat.';
// Alike, not the same: the same words with other numbers, or most of the
// words in the same order. Never a duplicate. Inside one file this is
// summed up once above the cards: a file made from patterns has hundreds
// (the AI's 500 Vectors questions had 430), and a note on every card
// would bury the real problems.
$skeletonsInBatch = [];
$gramsInBatch = ['grams' => [], 'post' => []];
$similarAt = AiGenerator::simWarn();
$rewordedInBatch = 0;
foreach ($questions as $i => &$q) {
    if (empty($q['issues'])) {
        $q['issues'] = [];
    }

    // Check missing figures from disk
    if (!empty($q['image']) && !is_file(APP_ROOT . '/' . $q['image'])) {
        $q['issues'][] = 'Question figure missing from disk: ' . $q['image'];
    }
    if (!empty($q['solution_image']) && !is_file(APP_ROOT . '/' . $q['solution_image'])) {
        $q['notes'][] = 'Solution figure missing from disk: ' . $q['solution_image'];
    }
    // Pictures and tables inside the text: a marker pointing at nothing,
    // or a table that cannot be shown, needs a person.
    foreach (['question' => 'Question', 'solution' => 'Solution'] as $f => $label) {
        foreach (RichText::problems((string)($q[$f] ?? '')) as $problem) {
            $q['issues'][] = "$label: $problem";
        }
    }

    $fp = question_fingerprint($q['question']);
    $q['fingerprint'] = $fp;

    if ($fp !== '') {
        $sign = QuestionMatch::signature((string)$q['question']);
        if (isset($fingerprintsInBatch[$fp][$sign])) {
            $q['issues'][] = 'Duplicate question within this same document (matches question #' . $fingerprintsInBatch[$fp][$sign] . ').';
        } else {
            if (!empty($fingerprintsInBatch[$fp])) {
                $q['notes'][] = 'Worded like question #' . implode(', #', $fingerprintsInBatch[$fp]) . $nearNote;
            }
            $fingerprintsInBatch[$fp][$sign] = $i + 1; // 1-indexed for display
        }

        if (($q['question_type'] ?? '') !== 'passage') {
            $sk = QuestionMatch::skeletonText((string)$q['question']);
            $grams = QuestionMatch::grams($sk);
            $sameWords = false;
            foreach ($skeletonsInBatch[sha1($sk)] ?? [] as $otherFp) {
                $sameWords = $sameWords || $otherFp !== $fp;
            }
            if (!$sameWords) {
                foreach (QuestionMatch::nearest($gramsInBatch, $grams, $similarAt) as $pos => $score) {
                    if ($questions[$pos - 1]['fingerprint'] !== $fp) {
                        $rewordedInBatch++;
                        break;
                    }
                }
            }
            $skeletonsInBatch[sha1($sk)][$i + 1] = $fp;
            $gramsInBatch['grams'][$i + 1] = $grams;
            foreach ($grams as $gram => $_) {
                $gramsInBatch['post'][$gram][] = $i + 1;
            }
        }
    }
}
unset($q); // break reference

// One line for the whole file: how many questions only change another's
// numbers, and the patterns used most.
$alikeSummary = '';
$patterns = array_filter($skeletonsInBatch, static fn(array $set): bool => count(array_unique($set)) > 1);
if ($patterns || $rewordedInBatch) {
    uasort($patterns, static fn(array $a, array $b): int => count($b) <=> count($a));
    $inPatterns = array_sum(array_map('count', $patterns));
    $largest = array_map(static fn(array $set): string => '#' . array_key_first($set) . ' (' . count($set) . ' times)', array_slice($patterns, 0, 3));
    $alikeSummary = ($inPatterns ? $inPatterns . ' questions in this file have the same words as another with other numbers, in '
            . count($patterns) . ' pattern' . (count($patterns) === 1 ? '' : 's') . '; the most used start at ' . implode(', ', $largest) . '.' : '')
        . ($rewordedInBatch ? ($inPatterns ? ' ' : '') . $rewordedInBatch . ' more share most of their words with an earlier one.' : '')
        . ' This is not counted as a repeat. After saving, Duplicates > Alike lists them by chapter.';
}

// Against the chapter in the bank: the same question, or one alike.
$texts = [];
foreach ($questions as $i => $q) {
    if (!empty($q['fingerprint'])) {
        $texts[$i] = (string)$q['question'];
    }
}
$inBank = Question::repeats($texts, (int)$chapterId);

// Stats
$stats = [
    'parsed' => count($questions),
    'ready' => 0,
    'needs_look' => 0,
    'in_figure' => 0,
    'with_figure' => 0,
    'with_table' => 0,
    'mixed' => 0,
    'duplicates' => 0,
    'no_options' => 0,
    'key_problem' => 0,
    'types' => ['single' => 0, 'multiple' => 0, 'numerical' => 0, 'passage' => 0]
];

foreach ($questions as $i => &$q) {
    $hasProblem = false;
    
    if (isset($inBank[$i])) {
        $same = $inBank[$i]['same'];
        $near = ($q['question_type'] ?? '') === 'passage' ? [] : $inBank[$i]['near'];
        $bySign = array_keys($near, 'sign', true);
        $alike = array_diff_key($near, array_flip($bySign));
        if ($same) {
            $q['issues'][] = 'Already exists in this chapter (ID ' . implode(', ', $same) . ').';
        } elseif ($bySign) {
            $q['notes'][] = 'Worded like ID ' . implode(', ', $bySign) . ' in this chapter' . $nearNote;
        }
        if (!$same && $alike) {
            $q['notes'][] = 'Like ' . implode('; ', array_map(static fn($id, $why): string => 'ID ' . $id . ' (' . Question::nearWhy((string)$why) . ')',
                array_keys(array_slice($alike, 0, 3, true)), array_slice($alike, 0, 3, true))) . (count($alike) > 3 ? ' and ' . (count($alike) - 3) . ' more' : '') . ' in this chapter. Check it is not a repeat.';
        }
    }

    if (!empty($q['issues'])) {
        $hasProblem = true;
    }

    if (!empty($q['options_in_figure'])) {
        $stats['in_figure']++;
    }

    // Any picture at all: on the question, on the solution, or as an
    // option. These are the questions most worth a look before saving —
    // a figure read from Word can be the wrong one, cropped, or a symbol
    // that was never meant to be a figure — so they get their own tab.
    $inQuestion = count(RichText::images($q['question'] ?? ''));
    $inSolution = count(RichText::images($q['solution'] ?? ''));
    $hasFigure = !empty($q['image']) || !empty($q['solution_image']) || $inQuestion > 0 || $inSolution > 0;
    for ($o = 1; $o <= MAX_OPTIONS && !$hasFigure; $o++) {
        $hasFigure = !empty($q["option{$o}_image"]);
    }
    $q['has_figure'] = $hasFigure;
    if ($hasFigure) {
        $stats['with_figure']++;
    }
    // Two or more pictures woven into the question or the solution: worth
    // checking that they came out in the order of the Word file.
    $q['is_mixed'] = $inQuestion >= 2 || $inSolution >= 2;
    $q['has_table'] = RichText::tables($q['question'] ?? '') !== [] || RichText::tables($q['solution'] ?? '') !== [];
    $stats['mixed'] += $q['is_mixed'] ? 1 : 0;
    $stats['with_table'] += $q['has_table'] ? 1 : 0;

    $type = $q['question_type'] ?? 'single';
    if (isset($stats['types'][$type])) {
        $stats['types'][$type]++;
    }

    $isDuplicate = false;
    $noOptions = false;
    // The key could not be joined to this question, or what it gives does
    // not fit. "The key gives a letter but the options could not be read"
    // is left out: the key is fine there, and Options unreadable has it.
    // An answer still empty after the merge counts too, whatever the
    // reason, so a question can never be saved with no key unnoticed.
    $keyProblem = $type === 'numerical'
        ? !isset($q['numerical_answer']) || $q['numerical_answer'] === ''
        : trim((string)($q['correct_options'] ?? '')) === '';
    foreach ($q['issues'] as $issue) {
        if (str_contains($issue, 'Duplicate') || str_contains($issue, 'Already exists')) {
            $isDuplicate = true;
        }
        if (str_contains($issue, 'Could not read four options')) {
            $noOptions = true;
        }
        if (str_contains($issue, 'No answer found')
            || str_contains($issue, 'The key gives a number')
            || str_contains($issue, 'answer key entry here is neither')
            || str_contains($issue, 'answer-key table gives')) {
            $keyProblem = true;
        }
    }
    $q['is_duplicate'] = $isDuplicate;
    $q['no_options'] = $noOptions;
    $q['key_problem'] = $keyProblem;
    if ($isDuplicate) {
        $stats['duplicates']++;
    }
    if ($noOptions) {
        $stats['no_options']++;
    }
    if ($keyProblem) {
        $stats['key_problem']++;
        $hasProblem = true;
    }

    if ($hasProblem) {
        $stats['needs_look']++;
    } else {
        $stats['ready']++;
    }
    $q['has_problem'] = $hasProblem;
}
unset($q);

// Only decides which tab is showing when the page first loads. Every
// question is always in the page; see the tab script at the bottom.
$filter = in_array($_GET['filter'] ?? '', ['needs_look', 'figures', 'tables', 'no_options', 'key_problem', 'duplicates'], true) ? $_GET['filter'] : 'all';

$pageTitle = 'Preview Import';
$area = AREA_QBANK;
// Where these questions go, so a file meant for Chemistry is not saved into Physics (1.98.0).
$into = Subject::chapters('c.id = ?', [(int)$chapterId])[0] ?? null;
require __DIR__ . '/../includes/header.php';
?>

<?php if ($into): ?>
  <div class="notice notice-info">Going into <strong><?= e((Subject::many() && $into['subject_name'] ? $into['subject_name'] . ' › ' : '') . $into['name']) ?></strong><?= $into['category'] ? ' · ' . e((string)$into['category']) : '' ?>.</div>
<?php endif; ?>

<?php if (!empty($import['file_notes'])): ?>
  <div class="notice notice-warn">
    <ul style="margin: 0; padding-left: var(--space-4);">
      <?php foreach ($import['file_notes'] as $fileNote): ?><li><?= e($fileNote) ?></li><?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>
<?php if ($alikeSummary !== ''): ?>
  <div class="notice notice-info"><?= e($alikeSummary) ?></div>
<?php endif; ?>
<?php if ($isSheet || $isPdf): ?>
  <div class="notice notice-info">
    <?= !empty($import['hidden']) ? 'On commit these questions stay hidden from students until you show them from the Questions list.' : 'On commit these questions are shown to students at once.' ?>
    <?= !empty($import['from_ai']) ? 'They get the AI label.' : '' ?>
  </div>
<?php endif; ?>

<div class="panel" style="margin-bottom: var(--space-5);">
  <div class="panel-body">
    <div style="display: flex; gap: var(--space-6); flex-wrap: wrap;">
      <div>
        <div style="font-size: 24px; font-weight: 600;"><?= $stats['parsed'] ?></div>
        <div class="hint">Parsed</div>
      </div>
      <div>
        <div style="font-size: 24px; font-weight: 600; color: var(--state-success);"><?= $stats['ready'] ?></div>
        <div class="hint">Ready to save</div>
      </div>
      <div>
        <div style="font-size: 24px; font-weight: 600; color: <?= $stats['needs_look'] > 0 ? 'var(--state-danger)' : 'inherit' ?>;"><?= $stats['needs_look'] ?></div>
        <div class="hint">Needs a look</div>
      </div>
      <div>
        <div style="font-size: 24px; font-weight: 600;"><?= $stats['in_figure'] ?></div>
        <div class="hint">Choices in figure</div>
      </div>
      <div title="A picture on the question, on its solution, or as one of its options">
        <div style="font-size: 24px; font-weight: 600;"><?= $stats['with_figure'] ?></div>
        <div class="hint">With figures</div>
      </div>
      <div>
        <div style="font-size: 24px; font-weight: 600; color: <?= $stats['duplicates'] > 0 ? 'var(--state-warning)' : 'inherit' ?>;"><?= $stats['duplicates'] ?></div>
        <div class="hint">Duplicates</div>
      </div>
      <div>
        <div style="font-size: 24px; font-weight: 600; color: <?= $stats['no_options'] > 0 ? 'var(--state-danger)' : 'inherit' ?>;"><?= $stats['no_options'] ?></div>
        <div class="hint">Options unreadable</div>
      </div>
      <div title="No answer in the key for this question, or the key's answer does not fit it">
        <div style="font-size: 24px; font-weight: 600; color: <?= $stats['key_problem'] > 0 ? 'var(--state-danger)' : 'inherit' ?>;"><?= $stats['key_problem'] ?></div>
        <div class="hint">Answer key problems</div>
      </div>
    </div>
    
    <div style="margin-top: var(--space-4); padding-top: var(--space-4); border-top: 1px solid var(--border);">
      <strong style="margin-right: var(--space-3);">Detected type mix:</strong>
      Single: <?= $stats['types']['single'] ?> | Multiple: <?= $stats['types']['multiple'] ?> | Numerical: <?= $stats['types']['numerical'] ?> | Passage: <?= $stats['types']['passage'] ?>
    </div>
  </div>
</div>

<div style="margin-bottom: var(--space-4); display: flex; flex-wrap: wrap; gap: var(--space-3); justify-content: space-between; align-items: center;">
  <div style="flex: 1 1 320px; min-width: 0;">
    <a href="?filter=all" data-filter="all" class="btn js-preview-tab <?= $filter === 'all' ? 'btn-primary' : '' ?>">All (<?= $stats['parsed'] ?>)</a>
    <a href="?filter=needs_look" data-filter="needs_look" class="btn js-preview-tab <?= $filter === 'needs_look' ? 'btn-primary' : '' ?>">Needs a look (<?= $stats['needs_look'] ?>)</a>
    <a href="?filter=figures" data-filter="figures" class="btn js-preview-tab <?= $filter === 'figures' ? 'btn-primary' : '' ?>">With figures (<?= $stats['with_figure'] ?>)</a>
    <a href="?filter=tables" data-filter="tables" class="btn js-preview-tab <?= $filter === 'tables' ? 'btn-primary' : '' ?>">With tables (<?= $stats['with_table'] ?>)</a>
    <a href="?filter=no_options" data-filter="no_options" class="btn js-preview-tab <?= $filter === 'no_options' ? 'btn-primary' : '' ?>">Options unreadable (<?= $stats['no_options'] ?>)</a>
    <a href="?filter=key_problem" data-filter="key_problem" class="btn js-preview-tab <?= $filter === 'key_problem' ? 'btn-primary' : '' ?>">Answer key problems (<?= $stats['key_problem'] ?>)</a>
    <a href="?filter=duplicates" data-filter="duplicates" class="btn js-preview-tab <?= $filter === 'duplicates' ? 'btn-primary' : '' ?>">Duplicates (<?= $stats['duplicates'] ?>)</a>
    <span style="margin-left: var(--space-3);">
      <button type="button" class="btn btn-warning" id="skip-shown" title="Ticks Skip this question on every question in the tab you are looking at">Skip all shown</button>
      <button type="button" class="btn btn-success" id="unskip-shown" title="Takes the tick off again for every question in this tab">Un-skip all shown</button>
    </span>
  </div>
  <?php if (AiFixer::enabled()): ?>
    <button type="button" class="btn btn-accent" id="aifix-batch" style="white-space: nowrap;" title="Suggestions are shown on each card; nothing changes until you press Use these fixes">AI check this batch</button>
  <?php endif; ?>
  <form action="bulk_upload_cancel.php" method="post" onsubmit="return confirm('Discard all parsed questions and staged images?');">
    <?= csrf_field() ?>
    <button type="submit" class="btn btn-danger" style="white-space: nowrap;">Cancel Import</button>
  </form>
</div>

<form action="bulk_commit.php" method="post" id="bulk-form" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <input type="hidden" name="edits" id="edits-json" value="">
  <input type="hidden" name="file_count" id="file-count" value="" data-max="<?= (int)ini_get('max_file_uploads') ?>">

  <div style="background: var(--surface-page); padding: var(--space-4); border: 1px solid var(--border-strong); border-radius: var(--radius); margin-bottom: var(--space-5); position: sticky; top: var(--topbar-h); z-index: 25; box-shadow: 0 4px 6px var(--shadow-sm); display: flex; justify-content: space-between; align-items: center;">
    <div><strong>Ready to commit?</strong> Review the questions below. <strong id="skip-count" style="color: var(--state-danger);"></strong></div>
    <button type="submit" class="btn btn-primary" style="font-size: 16px; padding: 10px 24px;">Commit to Database</button>
  </div>

  <?php foreach ($questions as $i => $q): 
      // Never skipped, only hidden. A question left out of the page
      // loses whatever was typed into it the moment the tab changes,
      // and its edits never reach the commit.
      $shown = $filter === 'all'
          || ($filter === 'needs_look' && $q['has_problem'])
          || ($filter === 'figures' && $q['has_figure'])
          || ($filter === 'tables' && $q['has_table'])
          || ($filter === 'no_options' && $q['no_options'])
          || ($filter === 'key_problem' && $q['key_problem'])
          || ($filter === 'duplicates' && $q['is_duplicate']);
      $idx = $i; // 0-indexed form fields
      $pos = $q['position']; // 1-indexed display
  ?>
    <div class="panel js-preview-q" data-problem="<?= $q['has_problem'] ? '1' : '0' ?>" data-figure="<?= $q['has_figure'] ? '1' : '0' ?>" data-table="<?= $q['has_table'] ? '1' : '0' ?>" data-no-options="<?= $q['no_options'] ? '1' : '0' ?>" data-key-problem="<?= $q['key_problem'] ? '1' : '0' ?>" data-duplicate="<?= $q['is_duplicate'] ? '1' : '0' ?>"<?= $shown ? '' : ' hidden' ?>
         style="margin-bottom: var(--space-5); border: 1px solid <?= $q['has_problem'] ? 'var(--state-danger)' : 'var(--border)' ?>;">
      <div class="panel-body">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: var(--space-4);">
          <h3 style="margin: 0;">Question #<?= $pos ?>
            <?php if ($q['is_mixed']): ?><span class="pill" style="margin-left: var(--space-2); vertical-align: middle;">Mixed text + images</span><?php endif; ?>
            <?php if ($q['has_table']): ?><span class="pill" style="margin-left: var(--space-2); vertical-align: middle;">Table</span><?php endif; ?>
            <?php if (!empty($q['sheet_ref'])): ?><span class="hint" style="margin-left: var(--space-2); font-weight: 400;"><?= e($q['sheet_ref']) ?></span><?php endif; ?>
          </h3>
          <label style="display: flex; align-items: center; gap: 8px; font-weight: 600; color: var(--state-danger);">
            <input type="checkbox" name="questions[<?= $idx ?>][skip]" value="1">
            Skip this question
          </label>
        </div>

        <?php if (!empty($q['issues'])): ?>
          <div class="notice notice-error" style="margin-bottom: var(--space-4);">
            <ul style="margin: 0; padding-left: var(--space-4);">
              <?php foreach ($q['issues'] as $issue): ?>
                <li><?= e($issue) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>

        <?php if ($q['no_options'] && AiFixer::enabled()): ?>
          <?php /* The options are still inside the question text. The AI
                   only divides that text; nothing is written until the
                   split is accepted below (qbank/ai_split_preview.php). */ ?>
          <div class="aisplit" data-idx="<?= $idx ?>" style="margin-bottom: var(--space-4);">
            <button type="button" class="btn btn-sm btn-accent aisplit-go" title="The AI moves the options out of the question text. Nothing changes until you press Use this split.">Split options with AI</button>
            <div class="aisplit-out" hidden></div>
          </div>
        <?php endif; ?>

        <?php if (!empty($q['notes'])): ?>
          <div class="notice notice-info" style="margin-bottom: var(--space-4);">
            <ul style="margin: 0; padding-left: var(--space-4);">
              <?php foreach ($q['notes'] as $note): ?>
                <li><?= e($note) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>
        <?php if ($isPdf && !empty($q['page_image']) && str_starts_with((string)$q['page_image'], 'uploads/temp/') && is_file(APP_ROOT . '/' . $q['page_image'])): ?>
          <details class="pdf-page-view" style="margin-bottom: var(--space-4);">
            <summary>Page <?= (int)($q['pdf_page'] ?? 0) ?> of the PDF, to compare</summary>
            <img src="<?= e(image_url((string)$q['page_image'])) ?>" alt="Page <?= (int)($q['pdf_page'] ?? 0) ?> of the PDF" loading="lazy" style="display: block; width: 100%; max-width: 560px; height: auto; margin-top: var(--space-2); border: 1px solid var(--border); background: var(--surface-page);">
          </details>
        <?php endif; ?>

        <div style="display: flex; gap: var(--space-4); flex-wrap: wrap; margin-bottom: var(--space-4);">
          <div class="form-group" style="flex: 1; min-width: 150px;">
            <label class="form-label">Type</label>
            <select name="questions[<?= $idx ?>][question_type]" class="form-control type-selector" data-idx="<?= $idx ?>">
              <option value="single" <?= ($q['question_type'] ?? '') === 'single' ? 'selected' : '' ?>>Single Correct</option>
              <option value="multiple" <?= ($q['question_type'] ?? '') === 'multiple' ? 'selected' : '' ?>>Multiple Correct</option>
              <option value="numerical" <?= ($q['question_type'] ?? '') === 'numerical' ? 'selected' : '' ?>>Numerical</option>
            </select>
          </div>
          <div class="form-group" style="flex: 1; min-width: 150px;">
            <label class="form-label">Difficulty</label>
            <select name="questions[<?= $idx ?>][difficulty]" class="form-control">
              <?php $diff = $q['difficulty'] ?? $import['difficulty']; ?>
              <option value="easy" <?= $diff === 'easy' ? 'selected' : '' ?>>Easy</option>
              <option value="medium" <?= $diff === 'medium' ? 'selected' : '' ?>>Medium</option>
              <option value="hard" <?= $diff === 'hard' ? 'selected' : '' ?>>Hard</option>
            </select>
          </div>
          <div class="form-group" style="display: flex; align-items: flex-end; padding-bottom: 8px;">
            <label style="display: flex; align-items: center; gap: 8px; font-weight: 500;">
              <?php /* An unticked box sends nothing, and "nothing" reads
                       as "unchanged" on commit — so the tick could never
                       be taken off. This sends the 0; a ticked box below
                       it overrides with 1. */ ?>
              <input type="hidden" name="questions[<?= $idx ?>][options_in_figure]" value="0">
              <input type="checkbox" name="questions[<?= $idx ?>][options_in_figure]" value="1" <?= !empty($q['options_in_figure']) ? 'checked' : '' ?> class="fig-opts-check" data-idx="<?= $idx ?>">
              Choices inside figure
            </label>
          </div>
        </div>

        <div style="display: flex; gap: var(--space-4);">
          <!-- Left side: Question & Solution -->
          <div style="flex: 1; min-width: 0;">
            <div class="form-group">
              <label class="form-label">Question Text</label>
              <textarea name="questions[<?= $idx ?>][question]" class="form-control katex-editor rich-editor" rows="3"
                        data-upload="<?= e(url('qbank/rich_image.php')) ?>" data-kind="question" data-target="import"><?= e($q['question']) ?></textarea>
              <div class="katex-preview"></div>
            </div>

            <!-- Inline figure replacement / addition -->
            <div style="margin-bottom: var(--space-4); background: var(--surface-sunken); padding: var(--space-3); border-radius: var(--radius); border: 1px solid var(--border);">
              <?php if (!empty($q['image'])): ?>
                <div class="hint figure-caption" style="margin-bottom: 8px;">Question Figure:</div>
                <img src="<?= e(url($q['image'])) ?>" alt="Question Image" style="max-width: 100%; max-height: 200px; border: 1px solid var(--border); border-radius: var(--radius); display: block; margin-bottom: 12px;">
                <label class="form-label" style="font-size: 13px;">Replace this figure (PNG/JPG)</label>
              <?php else: ?>
                <label class="form-label" style="font-size: 13px; margin-bottom: 4px;">Add a question figure (PNG/JPG)</label>
                <div class="hint" style="margin-bottom: 12px; font-size: 12px; line-height: 1.4;"><?= e($figureHint) ?></div>
              <?php endif; ?>
              <?php /* Always in the page, hidden while there is nothing
                       to remove, so a figure added a moment ago can be
                       taken off again without a reload. */ ?>
              <button type="button" class="btn btn-sm btn-danger figure-remover" data-idx="<?= $idx ?>" data-type="image" data-what="question"
                style="margin-bottom: 12px;<?= empty($q['image']) ? ' display: none;' : '' ?>">Remove this figure</button>
              <input type="file" class="form-control file-replacer" data-idx="<?= $idx ?>" data-type="image" data-what="question" accept="<?= implode(',', array_map(fn($e) => '.'.$e, ALLOWED_IMAGE_EXT)) ?>">
            </div>

            <div class="form-group" style="margin-top: var(--space-4);">
              <label class="form-label">Solution (Optional)</label>
              <textarea name="questions[<?= $idx ?>][solution]" class="form-control katex-editor rich-editor" rows="2"
                        data-upload="<?= e(url('qbank/rich_image.php')) ?>" data-kind="solution" data-target="import"><?= e($q['solution'] ?? '') ?></textarea>
              <div class="katex-preview"></div>
            </div>

            <div style="margin-bottom: var(--space-4); background: var(--surface-sunken); padding: var(--space-3); border-radius: var(--radius); border: 1px solid var(--border);">
              <?php if (!empty($q['solution_image'])): ?>
                <div class="hint figure-caption" style="margin-bottom: 8px;">Solution Figure:</div>
                <img src="<?= e(url($q['solution_image'])) ?>" alt="Solution Image" style="max-width: 100%; max-height: 200px; border: 1px solid var(--border); border-radius: var(--radius); display: block; margin-bottom: 12px;">
                <label class="form-label" style="font-size: 13px;">Replace this figure (PNG/JPG)</label>
              <?php else: ?>
                <label class="form-label" style="font-size: 13px; margin-bottom: 4px;">Add a solution figure (PNG/JPG)</label>
                <div class="hint" style="margin-bottom: 12px; font-size: 12px; line-height: 1.4;"><?= e($figureHint) ?></div>
              <?php endif; ?>
              <button type="button" class="btn btn-sm btn-danger figure-remover" data-idx="<?= $idx ?>" data-type="solution_image" data-what="solution"
                style="margin-bottom: 12px;<?= empty($q['solution_image']) ? ' display: none;' : '' ?>">Remove this figure</button>
              <input type="file" class="form-control file-replacer" data-idx="<?= $idx ?>" data-type="solution_image" data-what="solution" accept="<?= implode(',', array_map(fn($e) => '.'.$e, ALLOWED_IMAGE_EXT)) ?>">
            </div>
          </div>

          <!-- Right side: Options -->
          <div style="flex: 1; min-width: 0;">
            <?php 
            $optsType = $q['question_type'] ?? 'single';
            $correct = parse_options($q['correct_options'] ?? '');
            ?>
            <div class="numerical-section" style="display: <?= $optsType === 'numerical' ? 'block' : 'none' ?>;" id="num-sec-<?= $idx ?>">
              <div class="form-group">
                <label class="form-label">Numerical Answer</label>
                <input type="text" name="questions[<?= $idx ?>][numerical_answer]" class="form-control" value="<?= e((string)($q['numerical_answer'] ?? '')) ?>">
              </div>
              <div class="form-group">
                <label class="form-label">Tolerance</label>
                <input type="number" step="any" name="questions[<?= $idx ?>][numerical_tolerance]" class="form-control" value="<?= e((string)($q['numerical_tolerance'] ?? $import['difficulty'])) ?>">
              </div>
            </div>

            <div class="options-section" style="display: <?= $optsType !== 'numerical' ? 'block' : 'none' ?>;" id="opt-sec-<?= $idx ?>">
              <label class="form-label">Options & Correct Answer</label>
              <?php for ($o = 1; $o <= 6; $o++): 
                  $optText = $q["option$o"] ?? '';
                  // Show 4 minimum, plus any extra filled ones
                  if ($o > 4 && trim($optText) === '' && empty($q["option{$o}_image"])) {
                      continue;
                  }
              ?>
                <div style="display: flex; gap: var(--space-3); margin-bottom: var(--space-3); align-items: flex-start;">
                  <div style="padding-top: 8px;">
                    <input type="checkbox" name="questions[<?= $idx ?>][correct_options][]" value="<?= $o ?>" <?= in_array($o, $correct) ? 'checked' : '' ?> class="correct-tick" data-idx="<?= $idx ?>" style="transform: scale(1.2);">
                  </div>
                  <div style="flex: 1;">
                    <textarea name="questions[<?= $idx ?>][option<?= $o ?>]" class="form-control katex-editor opt-text" rows="1"><?= e($optText) ?></textarea>
                    <div class="katex-preview" style="min-height: 28px;"></div>
                    <div style="margin-top: var(--space-2); background: var(--surface-sunken); padding: var(--space-3); border-radius: var(--radius); border: 1px solid var(--border);">
                      <?php if (!empty($q["option{$o}_image"])): ?>
                        <div class="hint" style="margin-bottom: 8px;">Option Figure:</div>
                        <img src="<?= e(url($q["option{$o}_image"])) ?>" alt="Option <?= $o ?> Image" style="max-width: 100%; max-height: 100px; border: 1px solid var(--border); border-radius: var(--radius); display: block; margin-bottom: 12px;">
                        <label class="form-label" style="font-size: 13px;">Replace this figure (PNG/JPG)</label>
                      <?php else: ?>
                        <label class="form-label" style="font-size: 13px; margin-bottom: 4px;">Add an option figure (PNG/JPG)</label>
                      <?php endif; ?>
                      <input type="file" name="questions[<?= $idx ?>][option<?= $o ?>_image]" class="form-control opt-file" data-idx="<?= $idx ?>" data-type="option<?= $o ?>_image" accept="<?= implode(',', array_map(fn($e) => '.'.$e, ALLOWED_IMAGE_EXT)) ?>">
                    </div>
                  </div>
                </div>
              <?php endfor; ?>
            </div>
          </div>
        </div>

      </div>
    </div>
  <?php endforeach; ?>

  <?php /*
    Last field in the form on purpose. PHP stops reading a POST once it
    passes max_input_vars / max_multipart_body_parts, and says nothing:
    everything after the cut-off simply is not there. If this arrives,
    the whole form arrived.
  */ ?>
  <input type="hidden" name="form_complete" value="1">
</form>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-text.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-editor.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/qbank.js')) ?>"></script>

<script>
// Tabs switch in place. Following the link would load the page again
// from the session and throw away every edit and skip tick made so far;
// here the questions just show and hide, and all of them, seen or not,
// go with the commit. The address is updated so a reload keeps the tab.
// Without JavaScript the links still work as ordinary links.
document.addEventListener('DOMContentLoaded', () => {
    const tabs = document.querySelectorAll('.js-preview-tab');
    const cards = document.querySelectorAll('.js-preview-q');

    function showTab(filter) {
        cards.forEach(card => {
            card.hidden = !(filter === 'all'
                || (filter === 'needs_look' && card.dataset.problem === '1')
                || (filter === 'figures' && card.dataset.figure === '1')
                || (filter === 'tables' && card.dataset.table === '1')
                || (filter === 'no_options' && card.dataset.noOptions === '1')
                || (filter === 'key_problem' && card.dataset.keyProblem === '1')
                || (filter === 'duplicates' && card.dataset.duplicate === '1'));
        });
        tabs.forEach(t => t.classList.toggle('btn-primary', t.dataset.filter === filter));
        try {
            const url = new URL(window.location.href);
            if (filter === 'all') url.searchParams.delete('filter'); else url.searchParams.set('filter', filter);
            history.replaceState(null, '', url);
        } catch (e) { /* an old browser keeps the old address; nothing else changes */ }
    }

    tabs.forEach(tab => tab.addEventListener('click', ev => {
        ev.preventDefault();
        showTab(tab.dataset.filter);
        window.scrollTo({ top: 0 });
    }));

    // Skip or un-skip every question the open tab shows, in one go. Only
    // the ticks change; a skipped card stays in the page, dimmed, and its
    // tick can still be taken off by hand.
    const skipCount = document.getElementById('skip-count');
    const skipBox = card => card.querySelector('input[name$="[skip]"]');
    function refreshSkips() {
        let n = 0;
        cards.forEach(card => {
            const on = !!(skipBox(card) && skipBox(card).checked);
            if (on) n++;
            card.style.opacity = on ? '0.55' : '';
        });
        skipCount.textContent = n ? n + ' question(s) will be skipped.' : '';
    }
    function setShown(on) {
        cards.forEach(card => {
            if (!card.hidden && skipBox(card)) skipBox(card).checked = on;
        });
        refreshSkips();
    }
    document.getElementById('skip-shown').addEventListener('click', () => {
        const shown = Array.from(cards).filter(card => !card.hidden && skipBox(card)).length;
        if (shown && confirm('Tick "Skip this question" on the ' + shown + ' question(s) shown in this tab? They will be left out of the import.')) {
            setShown(true);
        }
    });
    document.getElementById('unskip-shown').addEventListener('click', () => setShown(false));
    document.addEventListener('change', ev => {
        if (ev.target.matches && ev.target.matches('input[name$="[skip]"]')) refreshSkips();
    });
});

document.addEventListener('DOMContentLoaded', () => {
    // A batch of a few hundred questions is several thousand form
    // fields, and PHP reads only the first thousand or so. The rest —
    // "skip this question" ticks included — were dropped without a
    // word and those questions were imported as parsed. So the edits
    // travel as one JSON field, and only file inputs that actually hold
    // a file are sent, since an empty one still counts against the limit.
    const bulkForm = document.getElementById('bulk-form');
    bulkForm.addEventListener('submit', ev => {
        // PHP takes max_file_uploads files per request and drops the
        // rest without an error, which would save a picture-option
        // question with some of its pictures missing. Stop here, where
        // it can still be put right.
        const fileCount = document.getElementById('file-count');
        const maxFiles  = parseInt(fileCount.dataset.max, 10) || 0;
        const attached  = Array.from(
            bulkForm.querySelectorAll('input[type="file"][name^="questions["]')
        ).filter(el => el.files.length).length;

        if (maxFiles > 0 && attached > maxFiles) {
            ev.preventDefault();
            alert('You have attached ' + attached + ' option figures, and the server '
                + 'accepts ' + maxFiles + ' in one commit. Remove '
                + (attached - maxFiles) + ' of them, commit, then add those from '
                + 'the question editor.');
            return;
        }
        fileCount.value = attached;

        const edits = {};
        for (const [name, value] of new FormData(bulkForm).entries()) {
            if (typeof value !== 'string') continue;
            const m = name.match(/^questions\[(\d+)\]\[(\w+)\](\[\])?$/);
            if (!m) continue;
            const q = edits[m[1]] || (edits[m[1]] = {});
            if (m[3]) {
                (q[m[2]] || (q[m[2]] = [])).push(value);
            } else {
                q[m[2]] = value;
            }
        }
        document.getElementById('edits-json').value = JSON.stringify(edits);

        bulkForm.querySelectorAll('[name^="questions["]').forEach(el => {
            if (el.type !== 'file' || !el.files.length) el.disabled = true;
        });
    });

    // Type switching
    document.querySelectorAll('.type-selector').forEach(sel => {
        sel.addEventListener('change', e => {
            const idx = e.target.dataset.idx;
            const isNum = e.target.value === 'numerical';
            const isSingle = e.target.value === 'single';
            
            document.getElementById('num-sec-' + idx).style.display = isNum ? 'block' : 'none';
            document.getElementById('opt-sec-' + idx).style.display = isNum ? 'none' : 'block';

            // Clean up ticks if single
            if (isSingle) {
                const checked = document.querySelectorAll(`.correct-tick[data-idx="${idx}"]:checked`);
                if (checked.length > 1) {
                    checked.forEach((cb, i) => { if (i > 0) cb.checked = false; });
                }
            }
        });
    });

    // Enforce single tick
    document.querySelectorAll('.correct-tick').forEach(cb => {
        cb.addEventListener('change', e => {
            const idx = e.target.dataset.idx;
            const sel = document.querySelector(`.type-selector[data-idx="${idx}"]`);
            if (sel && sel.value === 'single' && e.target.checked) {
                document.querySelectorAll(`.correct-tick[data-idx="${idx}"]`).forEach(other => {
                    if (other !== e.target) other.checked = false;
                });
            }
        });
    });

    // Disable option text if choices in figure
    document.querySelectorAll('.fig-opts-check').forEach(cb => {
        const toggle = () => {
            const idx = cb.dataset.idx;
            document.querySelectorAll(`#opt-sec-${idx} .opt-text`).forEach(t => {
                t.disabled = cb.checked;
                t.style.opacity = cb.checked ? '0.5' : '1';
            });
        };
        cb.addEventListener('change', toggle);
        toggle(); // initial run
    });

    // Inline image replacement via AJAX
    document.querySelectorAll('.file-replacer').forEach(input => {
        input.addEventListener('change', e => {
            if (!e.target.files[0]) return;
            const idx = e.target.dataset.idx;
            const type = e.target.dataset.type;
            
            const fd = new FormData();
            fd.append('file', e.target.files[0]);
            fd.append('index', idx);
            fd.append('type', type);
            // csrf_field() names its input "_csrf"; the endpoint reads
            // the value back as "csrf_token".
            fd.append('csrf_token', bulkForm.querySelector('input[name="_csrf"]').value);

            e.target.disabled = true;
            const originalVal = e.target.value;
            
            fetch('bulk_replace_image.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    if (res.error) {
                        alert(res.error);
                        e.target.disabled = false;
                        e.target.value = '';
                    } else {
                        // Shown in place. Reloading here threw away every
                        // edit and skip tick made on the page so far —
                        // on a four-hundred-question batch, an afternoon.
                        const box = e.target.parentElement;
                        let img = box.querySelector('img');
                        if (!img) {
                            img = document.createElement('img');
                            img.alt = type === 'solution_image' ? 'Solution figure' : 'Question figure';
                            img.style.cssText = 'max-width: 100%; max-height: 200px; border: 1px solid var(--border); border-radius: var(--radius); display: block; margin-bottom: 12px;';
                            box.insertBefore(img, box.firstChild);
                        }
                        img.src = res.url;

                        // The box now holds a figure, whatever it held
                        // before: offer to replace it or take it off.
                        const label = box.querySelector('label.form-label');
                        if (label) label.textContent = 'Replace this figure (PNG/JPG)';
                        const remover = box.querySelector('.figure-remover');
                        if (remover) remover.style.display = '';

                        figureNote(box, 'Figure saved. It replaces any earlier one for this '
                            + e.target.dataset.what + '.');

                        e.target.disabled = false;
                        e.target.value = '';
                    }
                })
                .catch(err => {
                    alert("Network error.");
                    e.target.disabled = false;
                    e.target.value = '';
                });
        });
    });

    // One line of feedback under a figure box, reused rather than stacked.
    function figureNote(box, text) {
        let note = box.querySelector('.replace-note');
        if (!note) {
            note = document.createElement('div');
            note.className = 'hint replace-note';
            note.style.marginTop = '8px';
            box.appendChild(note);
        }
        note.textContent = text;
    }

    // Take an attached figure off. Word papers carry small pictures that
    // are not figures at all — a stray symbol saved as an image — and
    // the importer attaches whatever it finds.
    document.querySelectorAll('.figure-remover').forEach(btn => {
        btn.addEventListener('click', () => {
            const what = btn.dataset.what;
            if (!confirm('Remove this figure? The ' + what + ' will be imported without it.')) return;

            const fd = new FormData();
            fd.append('action', 'remove');
            fd.append('index', btn.dataset.idx);
            fd.append('type', btn.dataset.type);
            fd.append('csrf_token', bulkForm.querySelector('input[name="_csrf"]').value);

            btn.disabled = true;
            fetch('bulk_replace_image.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    btn.disabled = false;
                    if (res.error) {
                        alert(res.error);
                        return;
                    }
                    const box = btn.parentElement;
                    const img = box.querySelector('img');
                    if (img) img.remove();
                    const caption = box.querySelector('.figure-caption');
                    if (caption) caption.remove();
                    const label = box.querySelector('label.form-label');
                    if (label) label.textContent = 'Add a ' + what + ' figure (PNG/JPG)';
                    btn.style.display = 'none';

                    // A question whose choices were read off the figure
                    // has nothing to choose from once the figure is gone.
                    const inFigure = document.querySelector('.fig-opts-check[data-idx="' + btn.dataset.idx + '"]');
                    figureNote(box, btn.dataset.type === 'image' && inFigure && inFigure.checked
                        ? 'Figure removed. This question takes its choices from the figure, so '
                            + 'add a figure, or untick "Choices inside figure" and type the options.'
                        : 'Figure removed.');
                })
                .catch(() => {
                    btn.disabled = false;
                    alert('Network error.');
                });
        });
    });

    // Inline image preview for plain file inputs (options)
    document.querySelectorAll('.opt-file').forEach(input => {
        input.addEventListener('change', e => {
            if (!e.target.files.length) return;
            const file = e.target.files[0];
            const url = URL.createObjectURL(file);
            let img = e.target.parentElement.querySelector('img');
            if (!img) {
                img = document.createElement('img');
                img.style.cssText = 'max-width: 100%; max-height: 100px; border: 1px solid var(--border); border-radius: var(--radius); display: block; margin-bottom: 12px;';
                e.target.parentElement.insertBefore(img, e.target);
            }
            img.src = url;
            
            const hint = e.target.parentElement.querySelector('.form-label');
            if (hint) {
                hint.textContent = 'Replace this figure (PNG/JPG)';
            }
        });
    });
});
</script>

<?php if (AiFixer::enabled()): ?>
<script src="<?= e(asset_url('assets/js/ai-activity.js')) ?>"></script>
<script>
// AI check this batch: one question at a time, from the boxes as they
// stand. A card with suggestions gets a box listing them and a button
// that writes the fixes into its boxes; the commit saves them like any
// other edit.
document.addEventListener('DOMContentLoaded', () => {
    const btn = document.getElementById('aifix-batch');
    if (!btn) return;
    const form = document.getElementById('bulk-form');
    const fields = ['question', 'option1', 'option2', 'option3', 'option4', 'option5', 'option6', 'solution', 'question_type'];
    btn.addEventListener('click', async () => {
        const cards = Array.from(document.querySelectorAll('.js-preview-q'));
        if (!confirm('Send ' + cards.length + ' questions to the AI for checking? Each counts against today\'s limit.')) return;
        btn.disabled = true;
        // Which question is being checked now, and what each one got.
        let host = document.getElementById('aifix-activity');
        if (!host) {
            host = document.createElement('div');
            host.id = 'aifix-activity';
            form.insertBefore(host, form.querySelector('.js-preview-q'));
        }
        const act = AiActivity(host, {});
        let n = 0, found = 0;
        for (const card of cards) {
            const idx = card.querySelector('.type-selector').dataset.idx;
            const qText = (card.querySelector(`[name="questions[${idx}][question]"]`) || {}).value || '';
            const item = { title: card.querySelector('h3').firstChild.textContent.trim(), text: qText.replace(/\[\[[^\]]*\]\]|<[^>]*>/g, ' ').replace(/\s+/g, ' ').slice(0, 110) };
            act.now(item, 'Checking ' + (n + 1) + ' of ' + cards.length + ':');
            const fd = new FormData();
            fd.append('_csrf', form.querySelector('input[name="_csrf"]').value);
            fd.append('index', idx);
            fields.forEach(f => {
                const el = card.querySelector(`[name="questions[${idx}][${f}]"]`);
                if (el) fd.append(f, el.value);
            });
            fd.append('correct_options', Array.from(card.querySelectorAll('.correct-tick:checked')).map(c => c.value).join(','));
            btn.textContent = 'Checking ' + (++n) + ' of ' + cards.length + '…';
            let res;
            try { res = await (await fetch('ai_fix_preview.php', { method: 'POST', body: fd, credentials: 'same-origin' })).json(); }
            catch (e) { res = { ok: false, error: 'Could not reach the server.' }; }
            if (!res.ok) {
                act.done(Object.assign({}, item, { result: res.error, kind: 'error' }));
                if (res.stop) { alert(res.error); break; }
                continue;
            }
            act.done(Object.assign({}, item, {
                result: res.issues.length ? res.issues.length + ' suggestion(s)' + (res.fixed && Object.keys(res.fixed).length ? ', fixes ready' : '') : 'nothing to fix',
                kind: res.agrees === false ? 'flag' : (res.issues.length ? 'fix' : 'clean')
            }));
            if (!res.issues.length) continue;
            found++;
            let box = card.querySelector('.aifix-box');
            if (!box) {
                box = document.createElement('div');
                box.className = 'notice notice-warn aifix-box';
                card.querySelector('.panel-body').insertBefore(box, card.querySelector('.panel-body').children[1]);
            }
            box.innerHTML = '<strong>AI suggestions</strong><ul></ul>';
            res.issues.forEach(t => { const li = document.createElement('li'); li.textContent = t; box.querySelector('ul').appendChild(li); });
            const fixes = res.fixed || {};
            if (Object.keys(fixes).length) {
                const use = document.createElement('button');
                use.type = 'button';
                use.className = 'btn btn-sm btn-primary';
                use.textContent = 'Use these fixes (' + Object.keys(fixes).join(', ') + ')';
                use.addEventListener('click', () => {
                    Object.keys(fixes).forEach(f => {
                        const el = card.querySelector(`[name="questions[${idx}][${f}]"]`);
                        if (el) { el.value = fixes[f]; el.dispatchEvent(new Event('input')); }
                    });
                    use.disabled = true;
                    use.textContent = 'Fixes written into the boxes; they are saved when you commit.';
                });
                box.appendChild(use);
            }
            if (res.proposal) {
                const p = document.createElement('p');
                p.className = 'hint';
                p.textContent = 'Proposal for missing content: ' + (res.proposal.reason || '') + ' Type it in yourself if you agree.';
                box.appendChild(p);
            }
            card.dataset.problem = '1';
        }
        btn.disabled = false;
        btn.textContent = 'AI check this batch (' + found + ' with suggestions)';
        act.idle('Finished: ' + n + ' checked, ' + found + ' with suggestions.');
    });
});

// Split options with AI: for a card whose options are still inside the
// question text. The server holds the AI to the same text, labels aside;
// the split is shown here and written into the boxes only on "Use this
// split", and saved with the commit like any other edit.
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('bulk-form');
    document.querySelectorAll('.aisplit-go').forEach(go => {
        go.addEventListener('click', async () => {
            const wrap = go.closest('.aisplit');
            const card = go.closest('.js-preview-q');
            const idx = wrap.dataset.idx;
            const out = wrap.querySelector('.aisplit-out');
            const qBox = card.querySelector(`[name="questions[${idx}][question]"]`);
            const fd = new FormData();
            fd.append('_csrf', form.querySelector('input[name="_csrf"]').value);
            fd.append('index', idx);
            fd.append('question', qBox ? qBox.value : '');
            go.disabled = true;
            go.textContent = 'Asking the AI…';
            let res;
            try { res = await (await fetch('ai_split_preview.php', { method: 'POST', body: fd, credentials: 'same-origin' })).json(); }
            catch (e) { res = { ok: false, error: 'Could not reach the server.' }; }
            go.disabled = false;
            go.textContent = 'Split options with AI';
            out.hidden = false;
            out.innerHTML = '';
            if (!res.ok) {
                out.className = 'aisplit-out notice notice-warn';
                out.textContent = res.error;
                return;
            }
            const boxes = res.options.map((_, i) => card.querySelector(`[name="questions[${idx}][option${i + 1}]"]`));
            out.className = 'aisplit-out notice notice-info';
            const h = document.createElement('strong');
            h.textContent = 'Proposed split — check it, then use it or discard it';
            out.appendChild(h);
            const stem = document.createElement('p');
            stem.style.whiteSpace = 'pre-wrap';
            stem.style.margin = '8px 0';
            stem.textContent = res.stem;
            out.appendChild(stem);
            const ol = document.createElement('ol');
            ol.type = 'a';
            res.options.forEach(o => { const li = document.createElement('li'); li.textContent = o; ol.appendChild(li); });
            out.appendChild(ol);
            if (boxes.some(b => !b)) {
                const p = document.createElement('p');
                p.className = 'hint';
                p.textContent = 'This question has ' + res.options.length + ' options and the card has room for fewer. Type them in by hand.';
                out.appendChild(p);
                return;
            }
            const row = document.createElement('div');
            row.style.display = 'flex';
            row.style.gap = '8px';
            const use = document.createElement('button');
            use.type = 'button';
            use.className = 'btn btn-sm btn-primary';
            use.textContent = 'Use this split';
            const drop = document.createElement('button');
            drop.type = 'button';
            drop.className = 'btn btn-sm';
            drop.textContent = 'Discard';
            use.addEventListener('click', () => {
                qBox.value = res.stem;
                qBox.dispatchEvent(new Event('input'));
                res.options.forEach((o, i) => { boxes[i].value = o; boxes[i].dispatchEvent(new Event('input')); });
                out.className = 'aisplit-out notice notice-success';
                out.textContent = 'Split written into the boxes. Tick the correct answer if it is not ticked; it is saved when you commit.';
                card.dataset.noOptions = '0';
                go.hidden = true;
            });
            drop.addEventListener('click', () => { out.hidden = true; out.innerHTML = ''; });
            row.append(use, drop);
            out.appendChild(row);
        });
    });
});
</script>
<?php endif; ?>

<style>
.katex-preview {
    margin-top: 4px;
    padding: 4px;
    background: var(--surface-page);
    border: 1px solid var(--border-strong);
    border-radius: var(--radius);
    min-height: 28px;
    font-size: 14px;
}
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>
