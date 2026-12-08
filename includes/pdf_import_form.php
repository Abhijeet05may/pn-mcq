<?php

/**
 * Bulk upload's PDF tab (lib/PdfImport.php): the chapter and ticks, the PDF
 * opened here in the browser with PDF.js, its pages to tick, and the run.
 * Nothing is posted as a form: assets/js/pdf_import.js sends each ticked
 * page as a picture to qbank/bulk_pdf.php. Uses $chapters and $picked.
 */

declare(strict_types=1);

$pdfReady = PdfImport::available() && is_file(APP_ROOT . '/assets/vendor/pdfjs/pdf.min.js');
?>
<p class="hint" style="margin-bottom: var(--space-4);">
  The PDF opens here, in your browser. Only the pages you tick are sent, one at a time, as pictures to this site and on to the AI, which copies out the
  questions, the options, any answer or solution the page prints, and where each figure is. It never works out a key: a question with no printed
  answer is flagged for you. Everything then waits in the same preview as a Word or Excel file. Use only papers the institute may use.
</p>

<?php if (!$pdfReady): ?>
  <div class="notice notice-warn"><?= PdfImport::available()
      ? 'The PDF reader (assets/vendor/pdfjs) is missing on this server.'
      : 'Reading a PDF needs the AI checker switched on with a key: Super admin → AI helpers.' ?></div>
<?php else: ?>
  <div id="pdf-import" data-endpoint="<?= e(url('qbank/bulk_pdf.php')) ?>" data-csrf="<?= e(csrf_token()) ?>"
       data-lib="<?= e(url('assets/vendor/pdfjs/pdf.min.js')) ?>" data-worker="<?= e(url('assets/vendor/pdfjs/pdf.worker.min.js')) ?>"
       data-left="<?= PdfImport::pagesLeft() ?>" data-daily="<?= PdfImport::dailyPages() ?>" data-max="<?= PdfImport::MAX_PAGES ?>">
    <div class="field-row">
      <?php require_once __DIR__ . '/chapter_options.php'; ?>
      <?= subject_field($chapters, (int)$picked, 'pdf-chap', true, 'form-group', 'form-label') ?>
      <div class="form-group grow-2">
        <label for="pdf-chap" class="form-label">Target Chapter</label>
        <select id="pdf-chap" class="form-control" required>
          <option value="">-- Select --</option>
          <?php require_once __DIR__ . '/chapter_options.php'; ?>
          <?= chapter_options($chapters, $picked) ?>
        </select>
      </div>
      <div class="form-group col-auto">
        <label for="pdf-diff" class="form-label">Default Difficulty</label>
        <select id="pdf-diff" class="form-control">
          <option value="easy">Easy</option>
          <option value="medium" selected>Medium</option>
          <option value="hard">Hard</option>
        </select>
      </div>
      <div class="form-group col-narrow">
        <label for="pdf-tol" class="form-label">Tolerance (±)</label>
        <input type="number" step="0.01" min="0" id="pdf-tol" value="0.01" class="form-control">
      </div>
    </div>
    <div class="form-group">
      <label for="pdf-file" class="form-label">The paper (.pdf)</label>
      <input type="file" id="pdf-file" accept=".pdf,application/pdf" class="form-control">
    </div>
    <div class="form-group">
      <label class="check-inline"><input type="checkbox" id="pdf-ai" checked> The AI read these questions (they get the AI label)</label><br>
      <label class="check-inline"><input type="checkbox" id="pdf-hidden" checked> Keep them hidden from students until checked</label>
    </div>

    <div id="pdf-pages" class="pdf-pages" hidden>
      <p class="hint" id="pdf-summary" aria-live="polite"></p>
      <div class="pdf-page-tools">
        <button type="button" class="btn btn-sm" data-pdf-all="1">Tick all</button>
        <button type="button" class="btn btn-sm" data-pdf-all="0">Untick all</button>
      </div>
      <ol class="pdf-grid" id="pdf-grid"></ol>
    </div>

    <div class="pdf-run">
      <button type="button" class="btn btn-primary" id="pdf-start" disabled>Read the ticked pages</button>
      <button type="button" class="btn" id="pdf-cancel" hidden>Stop and throw away</button>
      <span class="hint">Today: <?= PdfImport::pagesLeft() ?> of <?= PdfImport::dailyPages() ?> pages left. Each page is one AI call.</span>
    </div>
    <div class="pdf-progress" id="pdf-progress" role="status" aria-live="polite" hidden></div>
  </div>
  <script src="<?= e(url('assets/vendor/pdfjs/pdf.min.js')) ?>"></script>
  <script src="<?= e(asset_url('assets/js/pdf_import.js')) ?>"></script>
<?php endif; ?>
