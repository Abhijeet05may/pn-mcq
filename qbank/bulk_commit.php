<?php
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

$import = $_SESSION['bulk_import'];
$chapterId = $import['chapter_id'];
$stageToken = $import['stageToken'];
$batchId = $import['batchId'];

$submitted = $_POST['questions'] ?? [];
$importedCount = 0;
$hiddenCount = 0;
$errors = [];

try {
    Db::run('START TRANSACTION');

    foreach ($submitted as $idx => $qData) {
        if (!empty($qData['skip'])) {
            continue;
        }

        $sessionQ = $import['questions'][$idx] ?? [];
        if (!$sessionQ) {
            continue;
        }

        // Merge submitted data with session data (session holds the image paths)
        $q = array_merge($sessionQ, $qData);
        $q['chapter_id'] = $chapterId;
        $q['is_active'] = 1;
        
        $q['options_in_figure'] = !empty($q['options_in_figure']) ? 1 : 0;
        
        if (isset($q['correct_options']) && is_array($q['correct_options'])) {
            $q['correct_options'] = implode(',', $q['correct_options']);
        }

        // Check if figure is unusable/missing
        $figureUnusable = false;
        foreach (['image', 'solution_image'] as $imgField) {
            if (!empty($q[$imgField])) {
                $path = APP_ROOT . '/' . $q[$imgField];
                if (!is_file($path) || @getimagesize($path) === false) {
                    $figureUnusable = true;
                    break;
                }
            }
        }
        
        // Also check options images if they exist
        for ($i = 1; $i <= 6; $i++) {
            if (!empty($q["option{$i}_image"])) {
                $path = APP_ROOT . '/' . $q["option{$i}_image"];
                if (!is_file($path) || @getimagesize($path) === false) {
                    $figureUnusable = true;
                    break;
                }
            }
        }

        if ($figureUnusable) {
            $q['is_active'] = 0;
            $hiddenCount++;
        }

        $existingMock = [
            'image' => $q['image'] ?? null,
            'solution_image' => $q['solution_image'] ?? null,
        ];
        for ($i = 1; $i <= 6; $i++) {
            $existingMock["option{$i}_image"] = $q["option{$i}_image"] ?? null;
        }

        $errs = Question::validate($q, [], $existingMock);
        if (!empty($errs)) {
            $errors[] = "Question #{$q['position']} failed validation: " . implode(', ', $errs);
            continue;
        }

        $id = Question::save($q, [], null);

        // Promote images
        $updates = [];
        $params = [];
        
        if (!empty($q['image'])) {
            $promoted = ImageExtractor::promote($q['image'], 'questions');
            if ($promoted) {
                $updates[] = 'image = ?';
                $params[] = $promoted;
            }
        }
        
        if (!empty($q['solution_image'])) {
            $promoted = ImageExtractor::promote($q['solution_image'], 'solutions');
            if ($promoted) {
                $updates[] = 'solution_image = ?';
                $params[] = $promoted;
            }
        }

        for ($i = 1; $i <= 6; $i++) {
            if (!empty($q["option{$i}_image"])) {
                $promoted = ImageExtractor::promote($q["option{$i}_image"], 'options');
                if ($promoted) {
                    $updates[] = "option{$i}_image = ?";
                    $params[] = $promoted;
                }
            }
        }

        if (!empty($updates)) {
            $params[] = $id;
            Db::run("UPDATE questions SET " . implode(', ', $updates) . " WHERE id = ?", $params);
        }

        $importedCount++;
    }

    Db::run('UPDATE import_batches SET imported_count = ?, notes = ? WHERE id = ?', [
        $importedCount,
        'Import completed' . (!empty($errors) ? ' with ' . count($errors) . ' errors' : ''),
        $batchId
    ]);

    Db::run('COMMIT');

    // Clean up
    ImageExtractor::discard($stageToken);
    unset($_SESSION['bulk_import']);

    if (!empty($errors)) {
        flash("Imported $importedCount questions. Some questions failed: " . implode('; ', $errors), 'warning');
    } else {
        $msg = "Imported $importedCount questions successfully.";
        if ($hiddenCount > 0) {
            $msg .= " $hiddenCount were hidden because their figures could not be converted. Check the inactive filter to review them.";
        }
        flash($msg, 'success');
    }

    redirect('qbank/questions.php?chapter_id=' . $chapterId);

} catch (Exception $e) {
    Db::run('ROLLBACK');
    flash('Commit failed: ' . $e->getMessage(), 'error');
    redirect('qbank/bulk_preview.php');
}
