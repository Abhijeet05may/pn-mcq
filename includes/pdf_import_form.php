<?php

/**
 * Bulk upload's PDF tab (lib/PdfImport.php): the chapter and ticks, the PDF
 * opened here in the browser with PDF.js, its pages to tick, and the run.
 * Nothing is posted as a form: assets/js/pdf_import.js sends each ticked
 * page as a picture to qbank/bulk_pdf.php. Drawn in the upload page's steps
 * (1.100.0); the PDF box is a drop box (includes/drop_field.php), whose file
 * goes into #pdf-file as before. Uses $chapters and $picked.
 */

declare(strict_types=1);

require_once __DIR__ . '/chapter_options.php';
require_once __DIR__ . '/drop_field.php';

$pdfReady = PdfImport::available() && is_file(APP_ROOT . '/assets/vendor/pdfjs/pdf.min.js');
?>
<?php if (!$pdfReady): ?>
  <div class="notice notice-warn"><?= PdfImport::available()
      ? 'The PDF reader (assets/vendor/pdfjs) is missing on this server.'
      : 'Reading a PDF needs the AI checker switched on with a key: Super admin → AI helpers.' ?></div>
<?php else: ?>
  <div id="pdf-import" class="bu-form" data-endpoint="<?= e(url('qbank/bulk_pdf.php')) ?>" data-csrf="<?= e(csrf_token()) ?>"
       data-lib="<?= e(url('assets/vendor/pdfjs/pdf.min.js')) ?>" data-worker="<?= e(url('assets/vendor/pdfjs/pdf.worker.min.js')) ?>"
       data-left="<?= PdfImport::pagesLeft() ?>" data-daily="<?= PdfImport::dailyPages() ?>" data-max="<?= PdfImport::MAX_PAGES ?>">
    <section class="panel bu-card">
      <div class="bu-card-head"><h2><span class="bu-step">1</span> Where they go</h2></div>
      <div class="bu-where">
        <?= subject_field($chapters, (int)$picked, 'pdf-chap', true, 'form-group', 'form-label') ?>
        <div class="form-group grow-2">
          <label for="pdf-chap" class="form-label">Chapter</label>
          <select id="pdf-chap" class="form-control" required>
            <option value="">Choose a chapter</option>
            <?= chapter_options($chapters, $picked) ?>
          </select>
        </div>
        <div class="form-group">
          <label for="pdf-diff" class="form-label">Level</label>
          <select id="pdf-diff" class="form-control" aria-describedby="pdf-diff-hint">
            <option value="easy">Easy</option>
            <option value="medium" selected>Medium</option>
            <option value="hard">Hard</option>
          </select>
          <p class="hint" id="pdf-diff-hint">For every question; change any in the preview.</p>
        </div>
        <div class="form-group">
          <label for="pdf-tol" class="form-label">Tolerance (±)</label>
          <input type="number" step="0.01" min="0" id="pdf-tol" value="0.01" class="form-control" aria-describedby="pdf-tol-hint">
          <p class="hint" id="pdf-tol-hint">Only for numerical answers.</p>
        </div>
      </div>
    </section>

    <section class="panel bu-card">
      <div class="bu-card-head"><h2><span class="bu-step">2</span> The PDF and its pages</h2></div>
      <?php // No size check: the PDF is opened here and never sent whole. ?>
      <?= drop_field(['id' => 'pdf-file', 'label' => 'The paper', 'accept' => '.pdf,application/pdf', 'kinds' => 'PDF (.pdf)', 'max' => 0]) ?>
      <div id="pdf-pages" class="pdf-pages" hidden>
        <p class="hint" id="pdf-summary" aria-live="polite"></p>
        <div class="pdf-page-tools">
          <button type="button" class="btn btn-sm" data-pdf-all="1">Tick all</button>
          <button type="button" class="btn btn-sm" data-pdf-all="0">Untick all</button>
        </div>
        <ol class="pdf-grid" id="pdf-grid"></ol>
      </div>
    </section>

    <section class="panel bu-card">
      <div class="bu-card-head"><h2><span class="bu-step">3</span> Before saving</h2></div>
      <div class="bu-options">
        <label class="check-inline"><input type="checkbox" id="pdf-ai" checked> The AI read these questions (they get the AI label)</label>
        <label class="check-inline"><input type="checkbox" id="pdf-hidden" checked> Keep them hidden from students until checked</label>
      </div>
    </section>

    <div class="bu-go">
      <button type="button" class="btn btn-primary" id="pdf-start" disabled>Read the ticked pages</button>
      <button type="button" class="btn" id="pdf-cancel" hidden>Stop and throw away</button>
      <p class="hint">Today: <?= PdfImport::pagesLeft() ?> of <?= PdfImport::dailyPages() ?> pages left. Each page is one AI call. Nothing is saved until you check the preview.</p>
    </div>
    <div class="pdf-progress" id="pdf-progress" role="status" aria-live="polite" hidden></div>
  </div>
  <script src="<?= e(url('assets/vendor/pdfjs/pdf.min.js')) ?>"></script>
  <script src="<?= e(asset_url('assets/js/pdf_import.js')) ?>"></script>
<?php endif; ?>
