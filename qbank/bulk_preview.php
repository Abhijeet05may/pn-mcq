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
$batchRow = Db::one('SELECT filename, answer_file FROM import_batches WHERE id = ?', [(int)($import['batchId'] ?? 0)]);
$kindName = $isPdf ? 'PDF read by the AI' : ($isSheet ? 'Excel or CSV' : 'Word');
$readyShare = $stats['parsed'] > 0 ? round($stats['ready'] * 100 / $stats['parsed'], 1) : 0;
$imageAccept = implode(',', array_map(static fn($x) => '.' . $x, ALLOWED_IMAGE_EXT));
$saveLabel = static fn(int $n): string => 'Save ' . $n . ' question' . ($n === 1 ? '' : 's');
// The tabs: every question stays in the page, a tab only shows or hides it.
$tabs = [
    'all' => ['All', $stats['parsed']],
    'needs_look' => ['Needs a look', $stats['needs_look']],
    'figures' => ['With figures', $stats['with_figure']],
    'tables' => ['With tables', $stats['with_table']],
    'no_options' => ['Options unreadable', $stats['no_options']],
    'key_problem' => ['Answer key problems', $stats['key_problem']],
    'duplicates' => ['Duplicates', $stats['duplicates']],
];
require __DIR__ . '/../includes/header.php';
?>

<section class="panel bp-head">
  <div class="bp-head-top">
    <div class="bp-into">
      <?php if ($into): ?>
        <span class="bp-into-label">Going into</span>
        <div><strong><?= e((Subject::many() && $into['subject_name'] ? $into['subject_name'] . ' › ' : '') . $into['name']) ?></strong><?= $into['category'] ? '<span class="bp-into-course"> · ' . e((string)$into['category']) . '</span>' : '' ?></div>
      <?php endif; ?>
      <div class="bp-files">
        <span class="bp-chip is-kind"><?= e($kindName) ?></span>
        <?php if (!empty($batchRow['filename'])): ?><span class="bp-file"><?= e((string)$batchRow['filename']) ?></span><?php endif; ?>
        <?php if (!empty($batchRow['answer_file'])): ?><span class="bp-file">+ <?= e((string)$batchRow['answer_file']) ?></span><?php endif; ?>
      </div>
    </div>
    <form action="bulk_upload_cancel.php" method="post" class="bp-cancel" onsubmit="return confirm('Throw away every question read from this file, and its pictures?');">
      <?= csrf_field() ?>
      <button type="submit" class="btn btn-sm bp-cancel-btn">Cancel import</button>
    </form>
  </div>

  <div class="bp-ready">
    <p class="bp-ready-line">
      <strong class="bp-ok"><?= $stats['ready'] ?></strong> ready to save
      <span class="bp-dot" aria-hidden="true">·</span>
      <strong class="<?= $stats['needs_look'] > 0 ? 'bp-bad' : '' ?>"><?= $stats['needs_look'] ?></strong> need<?= $stats['needs_look'] === 1 ? 's' : '' ?> a look
      <span class="bp-ready-of">of <?= $stats['parsed'] ?> read from the file</span>
    </p>
    <div class="bp-meter" role="img" aria-label="<?= $stats['ready'] ?> of <?= $stats['parsed'] ?> ready to save">
      <span class="bp-meter-ok" style="width: <?= $readyShare ?>%"></span><span class="bp-meter-bad" style="width: <?= 100 - $readyShare ?>%"></span>
    </div>
  </div>

  <dl class="bp-tiles">
    <?php foreach ([
        ['Read from the file', $stats['parsed'], ''],
        ['With figures', $stats['with_figure'], ''],
        ['Choices in figure', $stats['in_figure'], ''],
        ['Duplicates', $stats['duplicates'], $stats['duplicates'] > 0 ? 'is-warn' : ''],
        ['Options unreadable', $stats['no_options'], $stats['no_options'] > 0 ? 'is-bad' : ''],
        ['Answer key problems', $stats['key_problem'], $stats['key_problem'] > 0 ? 'is-bad' : ''],
    ] as [$tLabel, $tCount, $tClass]): ?>
      <div class="bp-tile <?= $tClass ?>"><dt><?= e($tLabel) ?></dt><dd><?= (int)$tCount ?></dd></div>
    <?php endforeach; ?>
  </dl>

  <div class="bp-head-foot">
    <div class="bp-types" aria-label="Kinds of question">
      <?php foreach (['single' => 'Single', 'multiple' => 'Multiple', 'numerical' => 'Numerical', 'passage' => 'Passage'] as $tKey => $tName): ?>
        <span class="bp-type<?= $stats['types'][$tKey] === 0 ? ' is-zero' : '' ?>"><?= $tName ?> <b><?= $stats['types'][$tKey] ?></b></span>
      <?php endforeach; ?>
    </div>
    <?php if ($isSheet || $isPdf): ?>
      <p class="bp-head-note">
        <?= !empty($import['hidden']) ? 'Once saved, these questions stay hidden from students until you show them from the Questions list.' : 'Once saved, these questions are shown to students at once.' ?>
        <?= !empty($import['from_ai']) ? 'They get the AI label.' : '' ?>
      </p>
    <?php endif; ?>
    <p class="bp-head-note"><?= e($figureHint) ?></p>
  </div>
</section>

<?php if (!empty($import['file_notes'])): ?>
  <div class="notice notice-warn bp-notice">
    <ul>
      <?php foreach ($import['file_notes'] as $fileNote): ?><li><?= e($fileNote) ?></li><?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>
<?php if ($alikeSummary !== ''): ?>
  <div class="notice notice-info bp-notice"><?= e($alikeSummary) ?></div>
<?php endif; ?>

<div class="bp-sticky" id="bp-sticky">
  <nav class="bp-tabs" aria-label="Show">
    <?php foreach ($tabs as $tKey => [$tName, $tCount]): ?>
      <a href="?filter=<?= $tKey ?>" data-filter="<?= $tKey ?>" class="bp-tab js-preview-tab<?= $filter === $tKey ? ' is-on' : '' ?><?= $tKey !== 'all' && $tCount === 0 ? ' is-zero' : '' ?>"<?= $filter === $tKey ? ' aria-current="true"' : '' ?>><?= e($tName) ?> (<?= (int)$tCount ?>)</a>
    <?php endforeach; ?>
  </nav>
  <div class="bp-actions">
    <button type="button" class="btn btn-sm bp-next" id="bp-next"<?= $stats['needs_look'] > 0 ? '' : ' hidden' ?> title="Go to the next question that needs a look">Next to check ↓</button>
    <details class="bp-more">
      <summary class="btn btn-sm">More</summary>
      <div class="bp-menu">
        <button type="button" id="skip-shown" title="Ticks Skip on every question in the tab you are looking at">Skip all shown</button>
        <button type="button" id="unskip-shown" title="Takes the tick off again for every question in this tab">Un-skip all shown</button>
        <?php if (AiFixer::enabled()): ?>
          <button type="button" id="aifix-batch" title="Suggestions are shown on each card; nothing changes until you press Use these fixes">AI check this batch</button>
        <?php endif; ?>
      </div>
    </details>
    <button type="submit" form="bulk-form" class="btn btn-primary bp-save js-save"><?= e($saveLabel($stats['parsed'])) ?></button>
  </div>
  <p class="bp-skip-line" id="skip-count" role="status"></p>
</div>

<form action="bulk_commit.php" method="post" id="bulk-form" class="bp-form" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <input type="hidden" name="edits" id="edits-json" value="">
  <input type="hidden" name="file_count" id="file-count" value="" data-max="<?= (int)ini_get('max_file_uploads') ?>">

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
      $optsType = $q['question_type'] ?? 'single';
      $correct = parse_options($q['correct_options'] ?? '');
      $diff = $q['difficulty'] ?? $import['difficulty'];
      $status = $q['has_problem'] ? 'Needs a look' : 'Ready';
  ?>
    <article class="panel bp-card js-preview-q<?= $q['has_problem'] ? ' is-problem' : '' ?>" id="bp-q-<?= $idx ?>" data-title="Question #<?= $pos ?>"
             data-problem="<?= $q['has_problem'] ? '1' : '0' ?>" data-figure="<?= $q['has_figure'] ? '1' : '0' ?>" data-table="<?= $q['has_table'] ? '1' : '0' ?>" data-no-options="<?= $q['no_options'] ? '1' : '0' ?>" data-key-problem="<?= $q['key_problem'] ? '1' : '0' ?>" data-duplicate="<?= $q['is_duplicate'] ? '1' : '0' ?>"<?= $shown ? '' : ' hidden' ?>>
      <header class="bp-card-head">
        <div class="bp-card-id">
          <h3 class="bp-card-name">Question <?= $pos ?></h3>
          <?php if (!empty($q['sheet_ref'])): ?><span class="bp-ref"><?= e($q['sheet_ref']) ?></span><?php endif; ?>
        </div>
        <div class="bp-chips">
          <span class="bp-status <?= $q['has_problem'] ? 'is-bad' : 'is-ok' ?>" data-text="<?= e($status) ?>"><?= e($status) ?></span>
          <?php if ($q['has_figure']): ?><span class="bp-chip">Figure</span><?php endif; ?>
          <?php if ($q['is_mixed']): ?><span class="bp-chip">Mixed text + images</span><?php endif; ?>
          <?php if ($q['has_table']): ?><span class="bp-chip">Table</span><?php endif; ?>
          <?php if ($q['is_duplicate']): ?><span class="bp-chip is-warn">Duplicate</span><?php endif; ?>
        </div>
        <label class="bp-skip" title="Leave this question out of the import">
          <input type="checkbox" name="questions[<?= $idx ?>][skip]" value="1">
          <span class="bp-skip-track" aria-hidden="true"></span>
          <span>Skip</span>
        </label>
      </header>

      <div class="bp-card-body">
        <div class="bp-alerts">
          <?php if (!empty($q['issues'])): ?>
            <ul class="bp-issues">
              <?php foreach ($q['issues'] as $issue): ?><li><?= e($issue) ?></li><?php endforeach; ?>
            </ul>
          <?php endif; ?>

          <?php if ($q['no_options'] && AiFixer::enabled()): ?>
            <?php /* The options are still inside the question text. The AI
                     only divides that text; nothing is written until the
                     split is accepted below (qbank/ai_split_preview.php). */ ?>
            <div class="aisplit" data-idx="<?= $idx ?>">
              <button type="button" class="btn btn-sm btn-accent aisplit-go" title="The AI moves the options out of the question text. Nothing changes until you press Use this split.">Split options with AI</button>
              <div class="aisplit-out" hidden></div>
            </div>
          <?php endif; ?>

          <?php if (!empty($q['notes'])): ?>
            <ul class="bp-notes">
              <?php foreach ($q['notes'] as $note): ?><li><?= e($note) ?></li><?php endforeach; ?>
            </ul>
          <?php endif; ?>

          <?php if ($isPdf && !empty($q['page_image']) && str_starts_with((string)$q['page_image'], 'uploads/temp/') && is_file(APP_ROOT . '/' . $q['page_image'])): ?>
            <details class="pdf-page-view">
              <summary>Page <?= (int)($q['pdf_page'] ?? 0) ?> of the PDF, to compare</summary>
              <img src="<?= e(image_url((string)$q['page_image'])) ?>" alt="Page <?= (int)($q['pdf_page'] ?? 0) ?> of the PDF" loading="lazy" class="bp-page-img">
            </details>
          <?php endif; ?>
        </div>

        <div class="bp-meta">
          <div class="bp-meta-field">
            <label class="bp-label" for="bp-type-<?= $idx ?>">Type</label>
            <select name="questions[<?= $idx ?>][question_type]" id="bp-type-<?= $idx ?>" class="form-control type-selector" data-idx="<?= $idx ?>">
              <option value="single" <?= $optsType === 'single' ? 'selected' : '' ?>>Single correct</option>
              <option value="multiple" <?= $optsType === 'multiple' ? 'selected' : '' ?>>Multiple correct</option>
              <option value="numerical" <?= $optsType === 'numerical' ? 'selected' : '' ?>>Numerical</option>
            </select>
          </div>
          <div class="bp-meta-field">
            <label class="bp-label" for="bp-diff-<?= $idx ?>">Level</label>
            <select name="questions[<?= $idx ?>][difficulty]" id="bp-diff-<?= $idx ?>" class="form-control">
              <option value="easy" <?= $diff === 'easy' ? 'selected' : '' ?>>Easy</option>
              <option value="medium" <?= $diff === 'medium' ? 'selected' : '' ?>>Medium</option>
              <option value="hard" <?= $diff === 'hard' ? 'selected' : '' ?>>Hard</option>
            </select>
          </div>
          <label class="check-inline bp-infig">
            <?php /* An unticked box sends nothing, and "nothing" reads
                     as "unchanged" on commit, so the tick could never
                     be taken off. This sends the 0; a ticked box below
                     it overrides with 1. */ ?>
            <input type="hidden" name="questions[<?= $idx ?>][options_in_figure]" value="0">
            <input type="checkbox" name="questions[<?= $idx ?>][options_in_figure]" value="1" <?= !empty($q['options_in_figure']) ? 'checked' : '' ?> class="fig-opts-check" data-idx="<?= $idx ?>">
            Choices inside the figure
          </label>
        </div>

        <div class="bp-cols">
          <div class="bp-col">
            <div class="bp-field">
              <label class="bp-label" for="bp-f-q-<?= $idx ?>">Question</label>
              <textarea name="questions[<?= $idx ?>][question]" id="bp-f-q-<?= $idx ?>" class="form-control katex-editor rich-editor" rows="3"
                        data-upload="<?= e(url('qbank/rich_image.php')) ?>" data-kind="question" data-target="import"><?= e($q['question']) ?></textarea>
              <div class="katex-preview" id="bp-preview-q-<?= $idx ?>"></div>
            </div>
            <?= bp_figure_box($idx, 'image', 'question', (string)($q['image'] ?? ''), $imageAccept, $figureHint) ?>

            <details class="bp-sol"<?= trim((string)($q['solution'] ?? '')) !== '' || !empty($q['solution_image']) ? ' open' : '' ?>>
              <summary>Solution<?= trim((string)($q['solution'] ?? '')) === '' && empty($q['solution_image']) ? ' <span class="bp-sum-note">none yet</span>' : '' ?></summary>
              <div class="bp-field">
                <label class="bp-label visually-hidden" for="bp-f-s-<?= $idx ?>">Solution</label>
                <textarea name="questions[<?= $idx ?>][solution]" id="bp-f-s-<?= $idx ?>" class="form-control katex-editor rich-editor" rows="2"
                          data-upload="<?= e(url('qbank/rich_image.php')) ?>" data-kind="solution" data-target="import"><?= e($q['solution'] ?? '') ?></textarea>
                <div class="katex-preview" id="bp-preview-s-<?= $idx ?>"></div>
              </div>
              <?= bp_figure_box($idx, 'solution_image', 'solution', (string)($q['solution_image'] ?? ''), $imageAccept, $figureHint) ?>
            </details>
          </div>

          <div class="bp-col">
            <div class="numerical-section bp-num" style="display: <?= $optsType === 'numerical' ? 'grid' : 'none' ?>;" id="num-sec-<?= $idx ?>">
              <div class="bp-field">
                <label class="bp-label" for="bp-num-<?= $idx ?>">Numerical answer</label>
                <input type="text" name="questions[<?= $idx ?>][numerical_answer]" id="bp-num-<?= $idx ?>" class="form-control" value="<?= e((string)($q['numerical_answer'] ?? '')) ?>">
              </div>
              <div class="bp-field">
                <label class="bp-label" for="bp-tol-<?= $idx ?>">Tolerance (±)</label>
                <input type="number" step="any" name="questions[<?= $idx ?>][numerical_tolerance]" id="bp-tol-<?= $idx ?>" class="form-control" value="<?= e((string)($q['numerical_tolerance'] ?? $import['difficulty'])) ?>">
              </div>
            </div>

            <div class="options-section" style="display: <?= $optsType !== 'numerical' ? 'block' : 'none' ?>;" id="opt-sec-<?= $idx ?>">
              <p class="bp-label">Options <span class="bp-label-note">press the letter of the right answer</span></p>
              <?php for ($o = 1; $o <= MAX_OPTIONS; $o++):
                  $optText = (string)($q["option$o"] ?? '');
                  $optImage = (string)($q["option{$o}_image"] ?? '');
                  // Four always, then any extra one that holds something.
                  if ($o > 4 && trim($optText) === '' && $optImage === '') {
                      continue;
                  }
                  $letter = option_letter($o);
              ?>
                <div class="bp-opt">
                  <label class="bp-key" title="Mark (<?= $letter ?>) as a right answer">
                    <input type="checkbox" name="questions[<?= $idx ?>][correct_options][]" value="<?= $o ?>" <?= in_array($o, $correct) ? 'checked' : '' ?> class="correct-tick visually-hidden" data-idx="<?= $idx ?>">
                    <span><?= $letter ?></span>
                  </label>
                  <div class="bp-opt-body">
                    <label class="visually-hidden" for="bp-f-o-<?= $idx ?>-<?= $o ?>">Option (<?= $letter ?>)</label>
                    <textarea name="questions[<?= $idx ?>][option<?= $o ?>]" id="bp-f-o-<?= $idx ?>-<?= $o ?>" class="form-control katex-editor opt-text" rows="1"><?= e($optText) ?></textarea>
                    <div class="katex-preview bp-opt-preview" id="bp-preview-o-<?= $idx ?>-<?= $o ?>"></div>
                    <div class="bp-opt-fig">
                      <?php if ($optImage !== ''): ?>
                        <img src="<?= e(url($optImage)) ?>" alt="Picture for option (<?= $letter ?>)" class="bp-opt-img">
                      <?php endif; ?>
                      <label class="bp-opt-pick">
                        <input type="file" name="questions[<?= $idx ?>][option<?= $o ?>_image]" class="opt-file visually-hidden" data-idx="<?= $idx ?>" data-type="option<?= $o ?>_image" accept="<?= e($imageAccept) ?>">
                        <span class="bp-opt-pick-text"><?= $optImage !== '' ? 'Replace picture' : 'Add picture' ?></span>
                      </label>
                    </div>
                  </div>
                </div>
              <?php endfor; ?>
            </div>
          </div>
        </div>
      </div>
    </article>
  <?php endforeach; ?>

  <?php /*
    Last field in the form on purpose. PHP stops reading a POST once it
    passes max_input_vars / max_multipart_body_parts, and says nothing:
    everything after the cut-off simply is not there. If this arrives,
    the whole form arrived.
  */ ?>
  <input type="hidden" name="form_complete" value="1">
</form>

<?php // On a phone the save button sits at the foot of the screen. ?>
<div class="bp-foot">
  <span class="bp-foot-skip" id="bp-foot-skip"></span>
  <button type="submit" form="bulk-form" class="btn btn-primary js-save"><?= e($saveLabel($stats['parsed'])) ?></button>
</div>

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
    const cards = Array.from(document.querySelectorAll('.js-preview-q'));
    const more = document.querySelector('.bp-more');

    function matches(card, filter) {
        return filter === 'all'
            || (filter === 'needs_look' && card.dataset.problem === '1')
            || (filter === 'figures' && card.dataset.figure === '1')
            || (filter === 'tables' && card.dataset.table === '1')
            || (filter === 'no_options' && card.dataset.noOptions === '1')
            || (filter === 'key_problem' && card.dataset.keyProblem === '1')
            || (filter === 'duplicates' && card.dataset.duplicate === '1');
    }
    function showTab(filter) {
        cards.forEach(card => { card.hidden = !matches(card, filter); });
        tabs.forEach(t => {
            const on = t.dataset.filter === filter;
            t.classList.toggle('is-on', on);
            if (on) t.setAttribute('aria-current', 'true'); else t.removeAttribute('aria-current');
        });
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

    // The next card that needs a look, below the one at the top of the
    // screen; round to the first again at the end. A tab hiding them all
    // gives way to "Needs a look".
    const next = document.getElementById('bp-next');
    window.bpNextRefresh = () => { next.hidden = !cards.some(c => c.dataset.problem === '1'); };
    next.addEventListener('click', () => {
        let list = cards.filter(c => c.dataset.problem === '1' && !c.hidden);
        if (!list.length) {
            showTab('needs_look');
            list = cards.filter(c => c.dataset.problem === '1');
        }
        if (!list.length) return;
        const line = document.getElementById('bp-sticky').getBoundingClientRect().bottom + 8;
        const target = list.find(c => c.getBoundingClientRect().top > line + 4) || list[0];
        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        target.classList.remove('is-flash');
        void target.offsetWidth;
        target.classList.add('is-flash');
    });

    // Skip or un-skip every question the open tab shows, in one go. Only
    // the ticks change; a skipped card stays in the page, dimmed, and its
    // tick can still be taken off by hand.
    const skipCount = document.getElementById('skip-count');
    const footSkip = document.getElementById('bp-foot-skip');
    const saves = document.querySelectorAll('.js-save');
    const skipBox = card => card.querySelector('input[name$="[skip]"]');
    function refreshSkips() {
        let n = 0;
        cards.forEach(card => {
            const on = !!(skipBox(card) && skipBox(card).checked);
            if (on) n++;
            card.classList.toggle('is-skipped', on);
            const chip = card.querySelector('.bp-status');
            chip.textContent = on ? 'Skipped' : chip.dataset.text;
            chip.classList.toggle('is-skip', on);
        });
        const left = cards.length - n;
        saves.forEach(b => { b.textContent = 'Save ' + left + ' question' + (left === 1 ? '' : 's'); });
        skipCount.textContent = n ? n + ' question' + (n === 1 ? '' : 's') + ' will be skipped.' : '';
        footSkip.textContent = n ? n + ' skipped' : '';
    }
    function setShown(on) {
        cards.forEach(card => {
            if (!card.hidden && skipBox(card)) skipBox(card).checked = on;
        });
        refreshSkips();
    }
    document.getElementById('skip-shown').addEventListener('click', () => {
        more.open = false;
        const shown = cards.filter(card => !card.hidden && skipBox(card)).length;
        if (shown && confirm('Skip the ' + shown + ' question(s) shown in this tab? They will be left out of the import.')) {
            setShown(true);
        }
    });
    document.getElementById('unskip-shown').addEventListener('click', () => { more.open = false; setShown(false); });
    document.addEventListener('change', ev => {
        if (ev.target.matches && ev.target.matches('input[name$="[skip]"]')) refreshSkips();
    });
    // The menu closes when a click lands anywhere else.
    document.addEventListener('click', ev => { if (more.open && !more.contains(ev.target)) more.open = false; });
    window.bpRefreshSkips = refreshSkips;
    refreshSkips();
});

document.addEventListener('DOMContentLoaded', () => {
    // A batch of a few hundred questions is several thousand form
    // fields, and PHP reads only the first thousand or so. The rest,
    // "skip this question" ticks included, were dropped without a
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
            alert('You have attached ' + attached + ' option pictures, and the server '
                + 'accepts ' + maxFiles + ' in one save. Remove '
                + (attached - maxFiles) + ' of them, save, then add those from '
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
        document.querySelectorAll('.js-save').forEach(b => { b.disabled = true; b.textContent = 'Saving…'; });
    });
    // Back from the next page: the boxes are live again.
    window.addEventListener('pageshow', ev => {
        if (!ev.persisted) return;
        bulkForm.querySelectorAll('[name^="questions["]').forEach(el => { el.disabled = false; });
        document.querySelectorAll('.js-save').forEach(b => { b.disabled = false; });
        // Options of a question whose choices are in its figure stay shut.
        document.querySelectorAll('.fig-opts-check').forEach(cb => cb.dispatchEvent(new Event('change')));
        if (window.bpRefreshSkips) window.bpRefreshSkips();
    });

    // Type switching
    document.querySelectorAll('.type-selector').forEach(sel => {
        sel.addEventListener('change', e => {
            const idx = e.target.dataset.idx;
            const isNum = e.target.value === 'numerical';
            const isSingle = e.target.value === 'single';

            document.getElementById('num-sec-' + idx).style.display = isNum ? 'grid' : 'none';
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
            });
        };
        cb.addEventListener('change', toggle);
        toggle(); // initial run
    });

    // An option of plain words reads the same in its box: its preview is
    // shown only when the text holds maths, a picture or markup.
    const plain = v => !/[$\\<]|\[\[/.test(v);
    document.querySelectorAll('.opt-text').forEach(t => {
        const p = t.nextElementSibling;
        if (!p || !p.classList.contains('katex-preview')) return;
        const set = () => p.classList.toggle('is-plain', plain(t.value));
        set();
        t.addEventListener('input', set);
    });

    const what = fig => fig.dataset.what === 'solution' ? 'solution' : 'question';
    const cap = s => s.charAt(0).toUpperCase() + s.slice(1);
    // One line of feedback under a figure box, reused rather than stacked.
    function figureNote(fig, text) {
        const note = fig.querySelector('.replace-note');
        note.textContent = text;
        note.hidden = !text;
    }
    function drawFigure(fig, url) {
        let img = fig.querySelector('.bp-fig-img');
        if (url) {
            if (!img) {
                img = document.createElement('img');
                img.className = 'bp-fig-img';
                img.alt = cap(what(fig)) + ' figure';
                fig.querySelector('.bp-fig-row').insertBefore(img, fig.querySelector('.bp-fig-side'));
            }
            img.src = url;
        } else if (img) {
            img.remove();
        }
        fig.classList.toggle('has-figure', !!url);
        fig.querySelector('.bp-fig-label').textContent = url ? cap(what(fig)) + ' figure' : 'No ' + what(fig) + ' figure';
        fig.querySelector('.bp-fig-pick-text').textContent = url ? 'Replace' : 'Add a figure';
        fig.querySelector('.figure-remover').hidden = !url;
    }

    // Inline image replacement via AJAX
    document.querySelectorAll('.file-replacer').forEach(input => {
        input.addEventListener('change', e => {
            if (!e.target.files[0]) return;
            const fig = input.closest('.bp-fig');
            const fd = new FormData();
            fd.append('file', e.target.files[0]);
            fd.append('index', e.target.dataset.idx);
            fd.append('type', e.target.dataset.type);
            // csrf_field() names its input "_csrf"; the endpoint reads
            // the value back as "csrf_token".
            fd.append('csrf_token', bulkForm.querySelector('input[name="_csrf"]').value);

            e.target.disabled = true;
            fetch('bulk_replace_image.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    e.target.disabled = false;
                    e.target.value = '';
                    if (res.error) {
                        alert(res.error);
                        return;
                    }
                    // Shown in place. Reloading here threw away every
                    // edit and skip tick made on the page so far:
                    // on a four-hundred-question batch, an afternoon.
                    drawFigure(fig, res.url);
                    figureNote(fig, 'Figure saved. It replaces any earlier one for this ' + what(fig) + '.');
                })
                .catch(() => {
                    alert('Network error.');
                    e.target.disabled = false;
                    e.target.value = '';
                });
        });
    });

    // Take an attached figure off. Word papers carry small pictures that
    // are not figures at all (a stray symbol saved as an image), and
    // the importer attaches whatever it finds.
    document.querySelectorAll('.figure-remover').forEach(btn => {
        btn.addEventListener('click', () => {
            const fig = btn.closest('.bp-fig');
            if (!confirm('Remove this figure? The ' + what(fig) + ' will be imported without it.')) return;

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
                    drawFigure(fig, '');
                    // A question whose choices were read off the figure
                    // has nothing to choose from once the figure is gone.
                    const inFigure = document.querySelector('.fig-opts-check[data-idx="' + btn.dataset.idx + '"]');
                    figureNote(fig, btn.dataset.type === 'image' && inFigure && inFigure.checked
                        ? 'Figure removed. This question takes its choices from the figure, so '
                            + 'add a figure, or untick "Choices inside the figure" and type the options.'
                        : 'Figure removed.');
                })
                .catch(() => {
                    btn.disabled = false;
                    alert('Network error.');
                });
        });
    });

    // An option's picture is sent with the save; until then it shows here.
    document.querySelectorAll('.opt-file').forEach(input => {
        input.addEventListener('change', e => {
            if (!e.target.files.length) return;
            const box = input.closest('.bp-opt-fig');
            let img = box.querySelector('.bp-opt-img');
            if (!img) {
                img = document.createElement('img');
                img.className = 'bp-opt-img';
                img.alt = 'Picture chosen for this option';
                box.insertBefore(img, box.firstChild);
            }
            img.src = URL.createObjectURL(e.target.files[0]);
            box.querySelector('.bp-opt-pick-text').textContent = 'Replace picture';
        });
    });
});
</script>

<?php if (AiFixer::enabled()): ?>
<script src="<?= e(asset_url('assets/js/ai-activity.js')) ?>"></script>
<script>
// AI check this batch: one question at a time, from the boxes as they
// stand. A card with suggestions gets a box listing them and a button
// that writes the fixes into its boxes; the save keeps them like any
// other edit.
document.addEventListener('DOMContentLoaded', () => {
    const btn = document.getElementById('aifix-batch');
    if (!btn) return;
    const form = document.getElementById('bulk-form');
    const fields = ['question', 'option1', 'option2', 'option3', 'option4', 'option5', 'option6', 'solution', 'question_type'];
    btn.addEventListener('click', async () => {
        const more = btn.closest('details');
        if (more) more.open = false;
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
            const item = { title: card.dataset.title, text: qText.replace(/\[\[[^\]]*\]\]|<[^>]*>/g, ' ').replace(/\s+/g, ' ').slice(0, 110) };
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
                card.querySelector('.bp-alerts').appendChild(box);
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
                    use.textContent = 'Fixes written into the boxes; they are kept when you save.';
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
            card.classList.add('is-problem');
            const chip = card.querySelector('.bp-status');
            chip.dataset.text = 'Needs a look';
            chip.classList.replace('is-ok', 'is-bad');
            if (!card.classList.contains('is-skipped')) chip.textContent = 'Needs a look';
        }
        if (window.bpNextRefresh) window.bpNextRefresh();
        btn.disabled = false;
        btn.textContent = 'AI check this batch (' + found + ' with suggestions)';
        act.idle('Finished: ' + n + ' checked, ' + found + ' with suggestions.');
    });
});

// Split options with AI: for a card whose options are still inside the
// question text. The server holds the AI to the same text, labels aside;
// the split is shown here and written into the boxes only on "Use this
// split", and saved with the rest like any other edit.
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
            h.textContent = 'Proposed split: check it, then use it or discard it';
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
                out.textContent = 'Split written into the boxes. Press the letter of the right answer if it is not marked; it is kept when you save.';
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

<?php require __DIR__ . '/../includes/footer.php'; ?>
<?php
/**
 * The figure box under the question or the solution: the picture, or a line
 * saying there is none, and Add / Replace / Remove. The file goes to
 * bulk_replace_image.php the moment it is chosen (the script above), never
 * with the save.
 */
function bp_figure_box(int $idx, string $type, string $what, string $path, string $accept, string $hint): string
{
    $has = $path !== '';
    $name = ucfirst($what) . ' figure';
    return '<div class="bp-fig' . ($has ? ' has-figure' : '') . '" data-what="' . e($what) . '">'
        . '<div class="bp-fig-row">'
        . ($has ? '<img src="' . e(url($path)) . '" alt="' . e($name) . '" class="bp-fig-img">' : '')
        . '<div class="bp-fig-side">'
        . '<p class="bp-fig-label">' . e($has ? $name : 'No ' . $what . ' figure') . '</p>'
        . '<div class="bp-fig-btns">'
        . '<label class="btn btn-sm bp-fig-pick" title="' . e('A PNG or JPG. ' . $hint) . '">'
        . '<input type="file" class="file-replacer visually-hidden" data-idx="' . $idx . '" data-type="' . e($type) . '" data-what="' . e($what) . '" accept="' . e($accept) . '">'
        . '<span class="bp-fig-pick-text">' . ($has ? 'Replace' : 'Add a figure') . '</span></label>'
        // Always in the page, hidden while there is nothing to remove, so a
        // figure added a moment ago can be taken off again without a reload.
        . '<button type="button" class="btn btn-sm bp-fig-remove figure-remover" data-idx="' . $idx . '" data-type="' . e($type) . '" data-what="' . e($what) . '"' . ($has ? '' : ' hidden') . '>Remove</button>'
        . '</div>'
        . '<p class="hint replace-note" role="status" hidden></p>'
        . '</div></div></div>';
}
