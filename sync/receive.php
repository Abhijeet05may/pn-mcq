<?php

/**
 * Take one batch of questions from the publishing machine.
 *
 * Every question goes through Question::validate() and
 * Question::save(), the same door the editor uses. Figures arrive as
 * uploaded files and are named here; a path the sender puts in the
 * payload is never stored.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib_sync.php';

header('Content-Type: application/json');

$payload   = sync_read_request();
$chapter   = sync_chapter($payload);
$questions = (array)($payload['questions'] ?? []);

try {
    Db::pdo()->beginTransaction();

    if ($chapter) {
        $chapterId = (int)$chapter['id'];
        $category  = $chapter['category'];
    } else {
        $category  = trim((string)$payload['category']);
        $chapterId = Db::insert('chapters', [
            'name' => trim((string)$payload['chapter_name']),
            'category' => $category,
            // By name, made here if it is new. An older sender names
            // no subject, and the chapter then files under the first.
            'subject_id' => Subject::idForName((string)($payload['subject'] ?? '')),
            'is_visible' => 0, // Safe default for new chapter published remotely
        ]);
    }

    $successCount = 0;
    $skippedCount = 0;
    $errors = [];
    $failed = [];

    // One line per question that did not go in, in the shape the
    // publish screen prints: "Question #<position>: <reason>". The
    // position is the sender's own question id, which is the number
    // the person publishing can look up.
    $fail = static function (int|string $idx, array $q, string $reason) use (&$errors, &$failed): void {
        $errors[$idx] = $reason;
        $failed[] = ['position' => (int)($q['id'] ?? ((int)$idx + 1)), 'reason' => $reason];
    };

    foreach ($questions as $idx => $q) {
        if (!is_array($q)) {
            $fail($idx, [], 'Not a question.');
            continue;
        }

        $fingerprint = (string)($q['fingerprint'] ?? '');
        if ($fingerprint === '') {
            $fail($idx, $q, 'Missing fingerprint.');
            continue;
        }

        // Check duplicate
        $exists = Db::value('SELECT 1 FROM questions WHERE chapter_id = ? AND fingerprint = ?', [$chapterId, $fingerprint]);
        if ($exists) {
            $skippedCount++;
            continue;
        }

        $q['chapter_id'] = $chapterId;
        $q['category'] = $category;

        // Map files specifically for this question based on its payload metadata
        // Sender needs to name files uniquely like 'q_0_image', 'q_0_option1_image' etc.
        $mappedFiles = [];
        $imgFields = ['image', 'solution_image', 'option1_image', 'option2_image', 'option3_image', 'option4_image', 'option5_image', 'option6_image'];
        foreach ($imgFields as $f) {
            $fileKey = "q_{$idx}_{$f}";
            if (isset($_FILES[$fileKey])) {
                $mappedFiles[$f] = $_FILES[$fileKey];
            }
        }

        try {
            // Pictures inside the text arrive as q_<idx>_m0, m1, … in
            // marker order; each is stored here and its marker rewritten.
            // The paths the sender named are never kept.
            $markerFiles = [];
            foreach ($_FILES as $k => $file) {
                if (preg_match('/^q_' . preg_quote((string)$idx, '/') . '_(m\d+)$/', (string)$k, $mm)) {
                    $markerFiles[$mm[1]] = $file;
                }
            }
            $n = 0;
            $q['question'] = Question::storeMarkerUploads((string)($q['question'] ?? ''), $markerFiles, 'questions', $n);
            $q['solution'] = Question::storeMarkerUploads((string)($q['solution'] ?? ''), $markerFiles, 'solutions', $n);
        } catch (RuntimeException $e) {
            $fail($idx, $q, $e->getMessage());
            continue;
        }

        $valErrors = Question::validate($q, $mappedFiles);
        if ($valErrors !== []) {
            $fail($idx, $q, implode(' ', $valErrors));
            continue;
        }

        try {
            Question::save($q, $mappedFiles);
            $successCount++;
        } catch (PDOException $e) {
            // PDOException is a RuntimeException too, and a database
            // fault is not one question's problem. Out to the rollback.
            throw $e;
        } catch (RuntimeException $e) {
            // A figure that is too large or not a picture. That question
            // is left out and named; the rest of the batch still goes in.
            $fail($idx, $q, $e->getMessage());
        }
    }

    Db::pdo()->commit();
    echo json_encode([
        'saved'   => $successCount,
        'skipped' => $skippedCount,
        'failed'  => $failed,

        // The earlier names, kept so an older sender still reads this.
        'success_count' => $successCount,
        'skipped_count' => $skippedCount,
        'errors'        => $errors,
    ]);

} catch (Throwable $e) {
    if (Db::pdo()->inTransaction()) {
        Db::pdo()->rollBack();
    }
    error_log((string)$e);
    http_response_code(500);
    echo json_encode(['error' => 'The batch could not be saved. Nothing from it was kept.']);
}
