<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Chapter.php';
require_once __DIR__ . '/../lib/OmmlToLatex.php';
require_once __DIR__ . '/../lib/ImageExtractor.php';
require_once __DIR__ . '/../lib/DocxParser.php';

Auth::require(AREA_QBANK);

$chapters = Db::all("SELECT id, name, category FROM chapters ORDER BY category, sort_order, name");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $chapterId = (int)($_POST['chapter_id'] ?? 0);
    $ch = Db::one("SELECT * FROM chapters WHERE id = ?", [$chapterId]);
    if (!$ch) {
        flash('Select a chapter.', 'error');
        redirect('qbank/bulk_upload.php');
    }

    $difficulty = in_array($_POST['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $_POST['difficulty'] : 'medium';
    $tolerance = max(0, (float)($_POST['numerical_tolerance'] ?? 0.01));

    if (empty($_FILES['paper']['tmp_name']) || empty($_FILES['key']['tmp_name'])) {
        flash('Upload both the question paper and the answer key.', 'error');
        redirect('qbank/bulk_upload.php');
    }

    $stageToken = bin2hex(random_bytes(8));

    try {
        $parser = new DocxParser($stageToken);
        $questions = $parser->parseQuestions($_FILES['paper']['tmp_name'], $difficulty);
        $answers = $parser->parseAnswers($_FILES['key']['tmp_name']);

        $merged = DocxParser::mergeAnswers($questions, $answers, $tolerance);

        $batchId = Db::insert('import_batches', [
            'filename' => $_FILES['paper']['name'],
            'answer_file' => $_FILES['key']['name'],
            'chapter_id' => $chapterId,
            'category' => $ch['category'],
            'parsed_count' => count($merged),
            'notes' => 'Import staged',
            // The session holds the display name, not the username.
            'created_by' => mb_substr((string)(Auth::user()['name'] ?? 'Unknown'), 0, 60)
        ]);

        $_SESSION['bulk_import'] = [
            'stageToken' => $stageToken,
            'batchId' => $batchId,
            'chapter_id' => $chapterId,
            'category' => $ch['category'],
            'difficulty' => $difficulty,
            'questions' => $merged
        ];

        redirect('qbank/bulk_preview.php');
    } catch (Exception $e) {
        ImageExtractor::discard($stageToken);
        flash('Import failed: ' . $e->getMessage(), 'error');
        redirect('qbank/bulk_upload.php');
    }
}

// Clean old temp directories
ImageExtractor::sweepOld();

$pageTitle = 'Bulk Import';
$area = AREA_QBANK;
$navKey = 'upload';
require __DIR__ . '/../includes/header.php';
?>
<div class="panel">
  <div class="panel-head">Upload Documents</div>
  <div class="panel-body">
    <p class="hint" style="margin-bottom: var(--space-6);">
      Upload a Word document (.docx) containing the questions, and a second document containing the answer key.
    </p>

    <form method="post" action="" enctype="multipart/form-data">
      <?= csrf_field() ?>

      <div class="field-row">
        <div class="form-group grow-2">
          <label for="f-chap" class="form-label">Target Chapter</label>
          <select name="chapter_id" id="f-chap" class="form-control" required>
            <option value="">-- Select --</option>
            <?php foreach ($chapters as $ch): ?>
              <option value="<?= $ch['id'] ?>"><?= e($ch['name']) ?> — <?= e($ch['category']) ?></option>
            <?php endforeach; ?>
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

      <div style="margin-top: var(--space-6);">
        <button type="submit" class="btn btn-primary">Parse Documents</button>
        <span class="hint" style="margin-left: var(--space-4);">You can review all questions and change difficulties before saving.</span>
      </div>
    </form>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
