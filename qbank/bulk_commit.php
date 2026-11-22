<?php

/**
 * Write a reviewed import batch into the question bank.
 *
 * Every question goes through Question::validate() and
 * Question::save() — the same path the editor uses — so the rules
 * about gaps in options, figure-choices and the duplicate fingerprint
 * hold whether a question arrives one at a time or four hundred at
 * once.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Chapter.php';
require_once __DIR__ . '/../lib/Question.php';
require_once __DIR__ . '/../lib/ImageExtractor.php';

Auth::require(AREA_QBANK);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('qbank/bulk_upload.php');
}
csrf_check();

if (empty($_SESSION['bulk_import'])) {
    flash('No bulk import in progress.', 'error');
    redirect('qbank/bulk_upload.php');
}

$import     = $_SESSION['bulk_import'];
$chapterId  = (int)$import['chapter_id'];
$stageToken = $import['stageToken'];
$batchId    = (int)$import['batchId'];

/**
 * What the preview form is allowed to change.
 *
 * The parsed batch lives in the session and the browser only ever
 * sends edits to text. Merging raw POST over the session row would let
 * a crafted request supply its own `image` paths, which then drive a
 * rename() on the server — the exact round-trip that rule 9 exists to
 * stop. Image paths come from the session and nowhere else.
 */
const EDITABLE_FIELDS = [
    'question',
    'option1',
    'option2',
    'option3',
    'option4',
    'option5',
    'option6',
    'correct_options',
    'question_type',
    'difficulty',
    'solution',
    'numerical_answer',
    'numerical_tolerance',
    'options_in_figure',
];

// The preview's last field. Without it the POST was cut short by
// max_input_vars or max_multipart_body_parts, and every question past
// the cut-off would be imported as parsed — skip ticks and corrections
// lost, with nothing on screen to say so. Refusing is the only safe
// reading of a form that did not finish arriving.
if (empty($_POST['form_complete'])) {
    flash('The preview form did not arrive in full, so nothing was imported. '
        . 'Reload this page and commit again.', 'error');
    redirect('qbank/bulk_preview.php');
}

// The preview packs every edit into one JSON field so the batch size
// cannot run into those limits. The plain fields are the fallback for
// a browser that did not run the script.
$editsJson = (string)($_POST['edits'] ?? '');
if ($editsJson !== '') {
    $submitted = json_decode($editsJson, true);
    if (!is_array($submitted)) {
        flash('The preview form could not be read, so nothing was imported. '
            . 'Reload this page and commit again.', 'error');
        redirect('qbank/bulk_preview.php');
    }
} else {
    $submitted = (array)($_POST['questions'] ?? []);
}

// The preview says how many option figures it sent. PHP drops any past
// max_file_uploads without an error, and a picture-option question
// saved with a picture missing looks complete until a student opens
// it. Blank when the script did not run, in which case there is
// nothing to compare against.
$sentFiles = (string)($_POST['file_count'] ?? '');
if ($sentFiles !== '') {
    $gotFiles = 0;
    foreach ((array)($_FILES['questions']['error'] ?? []) as $perQuestion) {
        foreach ((array)$perQuestion as $err) {
            if ($err !== UPLOAD_ERR_NO_FILE) {
                $gotFiles++;
            }
        }
    }
    if ($gotFiles !== (int)$sentFiles) {
        flash('Only ' . $gotFiles . ' of the ' . (int)$sentFiles . ' option figures '
            . 'arrived, so nothing was imported. Attach fewer figures and commit again.', 'error');
        redirect('qbank/bulk_preview.php');
    }
}

// Asked for at upload and kept in the session: wait hidden until checked.
$waits = !empty($import['hidden']);
$lostIds = [];
@set_time_limit(180);

$importedCount = 0;
$hiddenCount   = 0;
$skippedCount  = 0;
$lostFigures   = 0;
$failures      = [];

try {
    Db::begin();

    foreach ($import['questions'] as $idx => $sessionQ) {

        $edit = (array)($submitted[$idx] ?? []);

        if (!empty($edit['skip'])) {
            $skippedCount++;
            continue;
        }

        $q = $sessionQ;
        foreach (EDITABLE_FIELDS as $f) {
            if (array_key_exists($f, $edit)) {
                $q[$f] = $edit[$f];
            }
        }

        $q['chapter_id'] = $chapterId;
        $q['category']   = $import['category'];
        $q['is_active']  = $waits ? 0 : 1;
        $q['batch_id']   = $batchId;
        if (!empty($import['from_ai'])) {
            $q['source'] = 'ai';
        }
        $q['options_in_figure'] = !empty($q['options_in_figure']) ? 1 : 0;

        if (is_array($q['correct_options'] ?? null)) {
            $q['correct_options'] = implode(',', $q['correct_options']);
        }

        // ---- images -------------------------------------------------
        //
        // Moved out of staging *before* the row is written, so the
        // path stored is the final one. Saving the staging path first
        // and correcting it afterwards leaves a row pointing into
        // uploads/temp/ whenever the move fails — and that folder is
        // deleted moments later, which turns a failed move into a
        // question whose figure has silently vanished.

        $imageFields = ['image' => 'questions', 'solution_image' => 'solutions'];
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            $imageFields["option{$i}_image"] = 'options';
        }

        $figureLost = false;

        foreach ($imageFields as $field => $subdir) {
            $staged = $q[$field] ?? null;
            if (empty($staged)) {
                continue;
            }

            $abs = APP_ROOT . '/' . ltrim($staged, '/');

            // An EMF or WMF drawing extracts fine and then cannot be
            // drawn by any browser. isDrawable() tells a picture (or an
            // SVG converted from one, cleaned) from a vector file wearing
            // an image extension.
            if (!ImageExtractor::isDrawable($abs)) {
                $q[$field] = null;
                if ($field !== 'solution_image') {
                    $figureLost = true;
                }
                continue;
            }

            $final = ImageExtractor::promote($staged, $subdir);
            if ($final === null) {
                $q[$field] = null;
                if ($field !== 'solution_image') {
                    $figureLost = true;
                    $lostFigures++;
                }
                continue;
            }

            $q[$field] = $final;
        }

        // Pictures inside the question and solution text, in their place.
        $moved = [];
        $lostInQuestion = false;
        $lostInSolution = false;
        $q['question'] = ImageExtractor::promoteMarkers((string)$q['question'], $stageToken, 'questions', $lostInQuestion, $moved);
        $q['solution'] = ImageExtractor::promoteMarkers((string)($q['solution'] ?? ''), $stageToken, 'solutions', $lostInSolution, $moved);
        if ($lostInQuestion) {
            $figureLost = true;
            $lostFigures++;
        }

        // A figure the sheet named and could not give: attached in the
        // preview since, or the question is one a student cannot read.
        foreach ((array)($sessionQ['figure_missing'] ?? []) as $field) {
            $there = $field === 'image'
                ? !empty($q['image']) || RichText::images($q['question']) !== []
                : !empty($q[$field]) || !empty($_FILES['questions']['name'][$idx][$field]);
            if (!$there && !$figureLost) {
                $figureLost = true;
                $lostFigures++;
            }
        }

        // A question the student cannot read is worse than one they
        // never see, so it arrives hidden and waits for a figure.
        //
        // A missing *solution* figure is not grounds for hiding: the
        // solution is only shown after the paper is closed, and the
        // question is perfectly answerable without it.
        if ($figureLost) {
            $q['is_active'] = 0;
        }

        // ---- write --------------------------------------------------

        $qFiles = [];
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            $f = "option{$i}_image";
            if (!empty($_FILES['questions']['name'][$idx][$f])) {
                $qFiles[$f] = [
                    'name'     => $_FILES['questions']['name'][$idx][$f],
                    'type'     => $_FILES['questions']['type'][$idx][$f],
                    'tmp_name' => $_FILES['questions']['tmp_name'][$idx][$f],
                    'error'    => $_FILES['questions']['error'][$idx][$f],
                    'size'     => $_FILES['questions']['size'][$idx][$f],
                ];
            }
        }

        $errs = Question::validate($q, $qFiles, $q);
        if ($errs !== []) {
            $failures[] = [
                'index'  => (int)($q['position'] ?? $idx + 1),
                'reason' => implode(' ', $errs),
            ];
            continue;
        }

        $savedId = Question::save($q, $qFiles, null, true);
        if ($figureLost) {
            $hiddenCount++;
            $lostIds[] = $savedId;
        }
        $importedCount++;
    }

    Db::update('import_batches', [
        'imported_count' => $importedCount,
        'skipped_count'  => $skippedCount + count($failures),
        'notes'          => ImportBatch::closingNote($waits && $importedCount > 0, $lostIds, count($failures)),
    ], 'id = ?', [$batchId]);

    Db::commit();
} catch (Throwable $e) {
    Db::rollback();

    // The rows are gone but any file already promoted has moved out of
    // staging. Those are orphans in uploads/, which is recoverable;
    // the alternative — rows pointing at files about to be deleted —
    // is not.
    error_log('Bulk import failed: ' . $e->getMessage());
    flash('The import failed and nothing was saved: ' . error_text($e), 'error');
    redirect('qbank/bulk_preview.php');
}

// Anything left in staging was skipped or failed, and is not coming
// back — the preview is the only place it existed.
ImageExtractor::discard($stageToken);
unset($_SESSION['bulk_import']);

// Failures are kept so the next screen can list them. A wall of error
// text in a flash message is unreadable at forty failures, and by then
// the batch it referred to has been thrown away.
$_SESSION['import_result'] = [
    'imported' => $importedCount,
    'skipped'  => $skippedCount,
    'hidden'   => $waits ? $importedCount : $hiddenCount,
    'lost'     => $lostFigures,
    'failures' => $failures,
];

$msg = "Imported $importedCount question" . ($importedCount === 1 ? '' : 's') . '.';
if ($waits && $importedCount > $hiddenCount) {
    $msg .= ' They are hidden from students: check them, then press "Show to students" below.';
}
if ($hiddenCount > 0) {
    $msg .= " $hiddenCount arrived hidden because the figure could not be "
        . 'displayed. Filter the list to hidden to find them.';
}
if ($failures !== []) {
    $msg .= ' ' . count($failures) . ' could not be saved — see the list below.';
}

flash($msg, $failures === [] ? 'success' : 'warn');
redirect('qbank/questions.php?chapter_id=' . $chapterId . ($waits && $importedCount > 0 ? '&import=' . $batchId : ''));
