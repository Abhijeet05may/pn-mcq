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
require_once __DIR__ . '/../includes/drop_field.php';
$modeLink = static fn(string $m): string => url('qbank/bulk_upload.php') . '?mode=' . $m . ($picked > 0 ? '&chapter_id=' . $picked : '');
$limits = upload_limits();

// The three ways in, as cards. The titles are the ones the help box names.
$kinds = [
    'word' => ['Word: paper and key', 'Two .docx files: the questions, and the answer key',
        '<path d="M9 3h7l4 4v10a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M16 3v4h4M4 8v11a2 2 0 0 0 2 2h9M10 11h6M10 15h4"/>'],
    'excel' => ['Single file (Excel or CSV)', 'One .xlsx or .csv file, a question on each row',
        '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M3 15h18M9 4v16"/>'],
    'pdf' => ['PDF (read by AI)', 'The AI copies the questions from the pages you tick',
        '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h4"/><path d="M14 3v5h5v3"/><path d="m17 13 1.2 2.8L21 17l-2.8 1.2L17 21l-1.2-2.8L13 17l2.8-1.2z"/>'],
];

// What each kind of file needs, beside the form. The full list is the help box.
$tips = [
    'word' => [
        'Two Word files (.docx): the questions in one, the answer key in the other.',
        'Number the questions with Word\'s own numbering button, not numbers typed by hand. Options are (a) to (d); a fifth and sixth are picked up.',
        'The key gives the answers in the paper\'s order, one a line: (c), (a, c) or a number.',
        'Equations from Word\'s equation tool and pictures come across. Shapes drawn in Word do not: save them as pictures first.',
        'A DPP laid out as one big table is read too.',
    ],
    'excel' => [
        'One .xlsx file, or a CSV saved as "CSV UTF-8". Up to ' . SheetImport::MAX_ROWS . ' questions.',
        'Row 1 names the columns: Question, Option (a) to Option (d), Correct Option and Solution; Type, Difficulty, Topic and figures if you like.',
        'A figure is SVG code in its own column. A picture pasted on the sheet cannot be read.',
        'Asking an AI to write the file? Copy "The format for the AI" under the form.',
    ],
    'pdf' => [
        'The PDF opens here, in your browser. Only the pages you tick are sent, one at a time, as pictures to the AI.',
        'Mark a page that holds the answer key as "Answer key".',
        'The AI only copies: a question with no printed answer is flagged for you, never given a key.',
        'Each page is one AI call, at most ' . PdfImport::dailyPages() . ' pages a day.',
        'Use only papers the institute may use.',
    ],
];
?>
<div class="bu">
  <nav class="bu-kinds" aria-label="Kind of file">
    <?php foreach ($kinds as $k => [$kTitle, $kLine, $kIcon]): ?>
      <a class="bu-kind<?= $mode === $k ? ' is-on' : '' ?>" href="<?= e($modeLink($k)) ?>"<?= $mode === $k ? ' aria-current="page"' : '' ?>>
        <span class="bu-kind-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $kIcon ?></svg></span>
        <span class="bu-kind-text"><strong><?= e($kTitle) ?></strong><span><?= e($kLine) ?></span></span>
      </a>
    <?php endforeach; ?>
  </nav>

  <div class="bu-grid">
    <div class="bu-main">
      <?php if ($mode === 'pdf'): ?>
        <?php require __DIR__ . '/../includes/pdf_import_form.php'; ?>
      <?php else: ?>
        <form method="post" action="" enctype="multipart/form-data" class="bu-form" id="bu-form" data-post-max="<?= (int)$limits['post'] ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="mode" value="<?= e($mode) ?>">

          <section class="panel bu-card">
            <div class="bu-card-head"><h2><span class="bu-step">1</span> Where they go</h2></div>
            <div class="bu-where">
              <?= subject_field($chapters, (int)$picked, 'f-chap', true, 'form-group', 'form-label') ?>
              <div class="form-group grow-2">
                <label for="f-chap" class="form-label">Chapter</label>
                <select name="chapter_id" id="f-chap" class="form-control" required>
                  <option value="">Choose a chapter</option>
                  <?= chapter_options($chapters, $picked) ?>
                </select>
              </div>
              <div class="form-group">
                <label for="f-diff" class="form-label">Level</label>
                <select name="difficulty" id="f-diff" class="form-control" aria-describedby="f-diff-hint">
                  <option value="easy">Easy</option>
                  <option value="medium" selected>Medium</option>
                  <option value="hard">Hard</option>
                </select>
                <p class="hint" id="f-diff-hint">For every question; change any in the preview.</p>
              </div>
              <div class="form-group">
                <label for="f-tol" class="form-label">Tolerance (±)</label>
                <input type="number" step="0.01" min="0" name="numerical_tolerance" id="f-tol" value="0.01" class="form-control" aria-describedby="f-tol-hint">
                <p class="hint" id="f-tol-hint">Only for numerical answers.</p>
              </div>
            </div>
          </section>

          <section class="panel bu-card">
            <?php if ($mode === 'excel'): ?>
              <div class="bu-card-head"><h2><span class="bu-step">2</span> The file</h2></div>
              <?= drop_field(['id' => 'f-sheet', 'name' => 'sheet', 'required' => true, 'label' => 'Questions, answers and solutions',
                  'accept' => '.xlsx,.csv', 'kinds' => 'Excel (.xlsx) or CSV (.csv)', 'max' => $limits['file']]) ?>
            <?php else: ?>
              <div class="bu-card-head"><h2><span class="bu-step">2</span> The two files</h2></div>
              <div class="bu-files is-two">
                <?= drop_field(['id' => 'f-paper', 'name' => 'paper', 'required' => true, 'label' => 'Question paper',
                    'accept' => '.docx', 'kinds' => 'Word (.docx)', 'max' => $limits['file'], 'group' => 'word']) ?>
                <?= drop_field(['id' => 'f-key', 'name' => 'key', 'required' => true, 'label' => 'Answer key',
                    'accept' => '.docx', 'kinds' => 'Word (.docx)', 'max' => $limits['file'], 'group' => 'word',
                    // A file whose name says it is the key goes here when both are dropped at once.
                    'match' => 'key|answer|solution|soln|(^|[^a-z])ans([^a-z]|$)']) ?>
              </div>
              <div class="bu-files-foot">
                <p class="hint">Drop both files at once on either box: the one named key, answer or solution goes to Answer key.</p>
                <button type="button" class="btn btn-sm" data-drop-swap="word" hidden>Swap the two files</button>
              </div>
            <?php endif; ?>
          </section>

          <?php if ($mode === 'excel'): ?>
            <section class="panel bu-card">
              <div class="bu-card-head"><h2><span class="bu-step">3</span> Before saving</h2></div>
              <div class="bu-options">
                <label class="check-inline"><input type="checkbox" name="from_ai" value="1" checked> An AI wrote these questions (they get the AI label)</label>
                <label class="check-inline"><input type="checkbox" name="hidden" value="1" checked> Keep them hidden from students until checked</label>
                <p class="hint">After checking, show them all with one button on the Questions list.</p>
              </div>
            </section>
          <?php endif; ?>

          <div class="bu-go">
            <button type="submit" class="btn btn-primary" id="bu-read"><?= $mode === 'excel' ? 'Read the file' : 'Read the files' ?></button>
            <p class="hint">Nothing is saved yet: the next screen shows every question for you to check.</p>
          </div>
        </form>

        <?php if ($mode === 'excel'):
          // The chosen chapter's topics go into the copied text, so the AI names only those.
          $topicNames = [];
          foreach (Topic::byChapter() as $cid => $list) {
              $topicNames[$cid] = implode('; ', array_column($list, 'name'));
          } ?>
          <details class="panel bu-format">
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
        <script>
        // Reading a file takes a few seconds: say so, and stop a second press.
        (function () {
            const form = document.getElementById('bu-form');
            const btn = document.getElementById('bu-read');
            const label = btn.textContent;
            form.addEventListener('submit', (ev) => {
                if (ev.defaultPrevented) return;
                btn.disabled = true;
                btn.textContent = 'Reading…';
            });
            window.addEventListener('pageshow', () => { btn.disabled = false; btn.textContent = label; });
        })();
        </script>
      <?php endif; ?>
    </div>

    <aside class="bu-side">
      <section class="panel bu-tips">
        <h2>What the <?= $mode === 'word' ? 'files need' : ($mode === 'pdf' ? 'PDF needs' : 'file needs') ?></h2>
        <ul>
          <?php foreach ($tips[$mode] as $tip): ?>
            <li><?= e($tip) ?></li>
          <?php endforeach; ?>
        </ul>
      </section>
    </aside>
  </div>
</div>
<script src="<?= e(asset_url('assets/js/dropzone.js')) ?>"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
