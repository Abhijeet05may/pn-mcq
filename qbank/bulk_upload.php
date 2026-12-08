<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Chapter.php';
require_once __DIR__ . '/../lib/OmmlToLatex.php';
require_once __DIR__ . '/../lib/ImageExtractor.php';
require_once __DIR__ . '/../lib/DocxParser.php';
require_once __DIR__ . '/../lib/SheetImport.php';

Auth::require(AREA_QBANK);

// Three ways in: a Word paper with its key, one Excel or CSV file holding
// both, or a PDF read page by page by the AI (lib/PdfImport.php).
$mode = in_array($_REQUEST['mode'] ?? '', ['excel', 'pdf'], true) ? (string)$_REQUEST['mode'] : 'word';

$chapters = Subject::chapters();
require_once __DIR__ . '/../includes/chapter_options.php';

$picked = (int)($_GET['chapter_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // A PDF is read through qbank/bulk_pdf.php, a page at a time, never posted here.
    if ($mode === 'pdf') {
        redirect('qbank/bulk_upload.php?mode=pdf');
    }

    $chapterId = (int)($_POST['chapter_id'] ?? 0);
    $back = 'qbank/bulk_upload.php?mode=' . $mode . ($chapterId > 0 ? '&chapter_id=' . $chapterId : '');
    $ch = Db::one("SELECT * FROM chapters WHERE id = ?", [$chapterId]);
    if (!$ch) {
        flash('Select a chapter.', 'error');
        redirect($back);
    }

    $difficulty = in_array($_POST['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $_POST['difficulty'] : 'medium';
    $tolerance = max(0, (float)($_POST['numerical_tolerance'] ?? 0.01));

    if ($mode === 'excel') {
        $up = is_array($_FILES['sheet'] ?? null) ? $_FILES['sheet'] : [];
        $err = $up['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err !== UPLOAD_ERR_OK || empty($up['tmp_name']) || !is_uploaded_file($up['tmp_name'])) {
            flash($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE
                ? 'That file is larger than this server accepts. Split it into smaller files.'
                : 'Choose the Excel or CSV file.', 'error');
            redirect($back);
        }
    } elseif (empty($_FILES['paper']['tmp_name']) || empty($_FILES['key']['tmp_name'])) {
        flash('Upload both the question paper and the answer key.', 'error');
        redirect($back);
    }

    $stageToken = bin2hex(random_bytes(8));
    @set_time_limit(180);

    try {
        $fileNotes = [];
        if ($mode === 'excel') {
            $read = (new SheetImport($stageToken))->parse($up['tmp_name'], $difficulty, $tolerance, Topic::forChapter($chapterId));
            $merged = $read['questions'];
            $fileNotes = $read['notes'];
            $fileName = (string)$up['name'];
            $keyName = null;
        } else {
            $parser = new DocxParser($stageToken);
            $questions = $parser->parseQuestions($_FILES['paper']['tmp_name'], $difficulty);
            $answers = $parser->parseAnswers($_FILES['key']['tmp_name']);

            $merged = DocxParser::mergeAnswers($questions, $answers, $tolerance);
            $fileName = (string)$_FILES['paper']['name'];
            $keyName = mb_substr(mb_scrub((string)$_FILES['key']['name']), 0, 255);
        }

        $batchId = Db::insert('import_batches', [
            'filename' => mb_substr(mb_scrub($fileName), 0, 255),
            'answer_file' => $keyName,
            'chapter_id' => $chapterId,
            'category' => $ch['category'],
            'parsed_count' => count($merged),
            'notes' => 'Import staged',
            // The session holds the display name, not the username.
            'created_by' => mb_substr((string)(Auth::user()['name'] ?? 'Unknown'), 0, 60)
        ]);

        // An earlier import left open is replaced; its staged pictures go with it.
        if (!empty($_SESSION['bulk_import']['stageToken'])) {
            ImageExtractor::discard((string)$_SESSION['bulk_import']['stageToken']);
        }

        $_SESSION['bulk_import'] = [
            'stageToken' => $stageToken,
            'batchId' => $batchId,
            'chapter_id' => $chapterId,
            'category' => $ch['category'],
            'difficulty' => $difficulty,
            'questions' => $merged,
            'format' => $mode,
            'file_notes' => $fileNotes,
            // Decided here and kept in the session, never read back from the preview.
            'from_ai' => $mode === 'excel' && !empty($_POST['from_ai']),
            'hidden' => $mode === 'excel' && !empty($_POST['hidden']),
        ];

        redirect('qbank/bulk_preview.php');
    } catch (Exception $e) {
        ImageExtractor::discard($stageToken);
        flash('Import failed: ' . error_text($e), 'error');
        redirect($back);
    }
}

// Clean old temp directories
ImageExtractor::sweepOld();

// What to hand an AI so that its file reads here without hand work. The
// column names are the ones SheetImport::role() knows.
$aiFormat = <<<'TXT'
Write [NUMBER] [SUBJECT] questions on [CHAPTER] for [EXAM], level [easy / medium / hard], and give them to me as one Excel .xlsx file.

FILE
- One sheet. Row 1 holds exactly these column names, then one question per row:
  S.No | Type | Question | Question Image (SVG) | Option (a) | Option (a) Image (SVG) | Option (b) | Option (b) Image (SVG) | Option (c) | Option (c) Image (SVG) | Option (d) | Option (d) Image (SVG) | Correct Option | Solution | Solution Image (SVG) | Difficulty | Topic
- Every cell is plain text. No formulas, no merged cells, no bold, superscript or subscript formatting, no inserted pictures.
- Store answers such as 16/13 or 1-2 as text, so Excel does not turn them into dates.

COLUMNS
- Type: single, multiple or numerical.
- Correct Option: the letter, such as (b). For multiple: (a), (c). For numerical: only the number, with the four option cells empty.
- Difficulty: easy, medium or hard.
- Topic: leave empty, or use exactly one of these names: [TOPICS]
- Solution: the working, ending on the answer. A new line in the cell for each step.

MATHS
- Put all maths in single dollar signs, opened and closed on the same line: $\vec{A}\cdot\vec{B}$, $\hat{i}$, $x^{2}$, $r_{P}$, $\sqrt{3}$, $30^\circ$.
- Write a fraction as $\frac{a}{b}$. Never write a/3√2 or 1/4π: which part is below the line is not clear.
- Write per cent inside maths as \%. Use no HTML and no Markdown.

FIGURES
- An image cell holds the complete SVG code, or is empty. No file names, links or descriptions.
- Each SVG has a viewBox, is under 20 KB and uses only: svg, g, path, line, polyline, polygon, rect, circle, ellipse, text, tspan, defs, marker, title.
- Set colours as attributes (fill, stroke). No style, class, image, use or gradients.
- A question's figure must not give away the answer. Every question that mentions a figure has one.

QUALITY
- Work each question out again before writing its key. Exactly one option is right for single.
- No two options equal in value, and no repeated questions.
- Vary the kind of question: no more than 5 of one pattern with only the numbers changed.
TXT;

$pageTitle = 'Bulk Import';
$area = AREA_QBANK;
$navKey = 'upload';
require __DIR__ . '/../includes/header.php';
$modeLink = static fn(string $m): string => url('qbank/bulk_upload.php') . '?mode=' . $m . ($picked > 0 ? '&chapter_id=' . $picked : '');
?>
<div class="panel">
  <div class="panel-head">Upload Documents</div>
  <div class="panel-body">
    <nav class="tab-row" aria-label="Kind of file">
      <a class="btn<?= $mode === 'word' ? ' btn-primary' : '' ?>" href="<?= e($modeLink('word')) ?>"<?= $mode === 'word' ? ' aria-current="page"' : '' ?>>Word: paper and key</a>
      <a class="btn<?= $mode === 'excel' ? ' btn-primary' : '' ?>" href="<?= e($modeLink('excel')) ?>"<?= $mode === 'excel' ? ' aria-current="page"' : '' ?>>Single file (Excel or CSV)</a>
      <a class="btn<?= $mode === 'pdf' ? ' btn-primary' : '' ?>" href="<?= e($modeLink('pdf')) ?>"<?= $mode === 'pdf' ? ' aria-current="page"' : '' ?>>PDF (read by AI)</a>
    </nav>

    <?php if ($mode === 'pdf'): require __DIR__ . '/../includes/pdf_import_form.php'; ?>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; return; endif; ?>

    <p class="hint" style="margin-bottom: var(--space-6);">
      <?php if ($mode === 'excel'): ?>
        Upload one Excel file (.xlsx), or a CSV saved as "CSV UTF-8", with the question, options, answer and solution on one row. Figures are SVG code in their own columns. Up to <?= SheetImport::MAX_ROWS ?> questions.
      <?php else: ?>
        Upload a Word document (.docx) containing the questions, and a second document containing the answer key.
      <?php endif; ?>
    </p>

    <form method="post" action="" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="mode" value="<?= e($mode) ?>">

      <div class="field-row">
        <?= subject_field($chapters, (int)$picked, 'f-chap', true, 'form-group', 'form-label') ?>
        <div class="form-group grow-2">
          <label for="f-chap" class="form-label">Target Chapter</label>
          <select name="chapter_id" id="f-chap" class="form-control" required>
            <option value="">-- Select --</option>
            <?= chapter_options($chapters, $picked) ?>
          </select>
        </div>

        <div class="form-group col-auto">
          <label for="f-diff" class="form-label">Default Difficulty</label>
          <select name="difficulty" id="f-diff" class="form-control">
            <option value="easy">Easy</option>
            <option value="medium" selected>Medium</option>
            <option value="hard">Hard</option>
          </select>
        </div>

        <div class="form-group col-narrow">
          <label for="f-tol" class="form-label">Tolerance (±)</label>
          <input type="number" step="0.01" min="0" name="numerical_tolerance" id="f-tol" value="0.01" class="form-control">
        </div>
      </div>

      <?php if ($mode === 'excel'): ?>
        <div class="form-group">
          <label for="f-sheet" class="form-label">Questions, answers and solutions (.xlsx or .csv)</label>
          <input type="file" name="sheet" id="f-sheet" accept=".xlsx,.csv" class="form-control" required>
        </div>
        <div class="form-group">
          <label class="check-inline"><input type="checkbox" name="from_ai" value="1" checked> An AI wrote these questions (they get the AI label)</label>
        </div>
        <div class="form-group">
          <label class="check-inline"><input type="checkbox" name="hidden" value="1" checked> Keep them hidden from students until checked</label>
          <p class="hint">After checking, show them all with one button on the Questions list.</p>
        </div>
      <?php else: ?>
        <div class="field-row">
          <div class="form-group grow-2">
            <label for="f-paper" class="form-label">Question Paper (.docx)</label>
            <input type="file" name="paper" id="f-paper" accept=".docx" class="form-control" required>
          </div>

          <div class="form-group grow-2">
            <label for="f-key" class="form-label">Answer Key (.docx)</label>
            <input type="file" name="key" id="f-key" accept=".docx" class="form-control" required>
          </div>
        </div>
      <?php endif; ?>

      <div style="margin-top: var(--space-6);">
        <button type="submit" class="btn btn-primary"><?= $mode === 'excel' ? 'Read the file' : 'Parse Documents' ?></button>
        <span class="hint" style="margin-left: var(--space-4);">You can review all questions and change difficulties before saving.</span>
      </div>
    </form>
  </div>
</div>

<?php if ($mode === 'excel'): ?>
  <?php // The chosen chapter's topics go into the copied text, so the AI names only those.
    $topicNames = [];
    foreach (Topic::byChapter() as $cid => $list) {
        $topicNames[$cid] = implode('; ', array_column($list, 'name'));
    } ?>
  <details class="panel" style="margin-top: var(--space-5);">
    <summary class="panel-head" style="cursor: pointer;">The format for the AI</summary>
    <div class="panel-body">
      <p class="hint" style="margin-bottom: var(--space-3);">Copy this and give it to the AI, with the parts in [ ] filled in. A chapter chosen above fills its own name, exam and topics.</p>
      <label class="form-label" for="ai-format">Text to copy</label>
      <textarea id="ai-format" class="form-control" rows="16" readonly style="font-family: monospace; font-size: 13px;"><?= e($aiFormat) ?></textarea>
      <div style="margin-top: var(--space-3);">
        <button type="button" class="btn" id="ai-format-copy">Copy</button>
        <span class="hint" id="ai-format-done" role="status"></span>
      </div>
    </div>
  </details>
  <script>
  (function () {
      const box = document.getElementById('ai-format');
      const chap = document.getElementById('f-chap');
      const done = document.getElementById('ai-format-done');
      const template = box.value;
      const info = <?= json_encode(array_reduce($chapters, static function (array $o, array $c) use ($topicNames): array {
          $o['c' . $c['id']] = [$c['name'], $c['category'], $topicNames[(int)$c['id']] ?? '', (string)($c['subject_name'] ?? '')];
          return $o;
      }, []), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

      function fill() {
          const c = info['c' + chap.value];
          box.value = !c ? template : template
              .replace('[SUBJECT] ', () => c[3] ? c[3] + ' ' : '')
              .replace('[CHAPTER]', () => c[0])
              .replace('[EXAM]', () => c[1])
              .replace('[TOPICS]', () => c[2] || '(none are set for this chapter, so leave it empty)');
          done.textContent = '';
      }
      chap.addEventListener('change', fill);
      fill();

      document.getElementById('ai-format-copy').addEventListener('click', async () => {
          box.select();
          let ok = false;
          try { await navigator.clipboard.writeText(box.value); ok = true; }
          catch (e) { try { ok = document.execCommand('copy'); } catch (e2) { ok = false; } }
          done.textContent = ok ? 'Copied.' : 'Select the text and copy it.';
      });
  })();
  </script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
