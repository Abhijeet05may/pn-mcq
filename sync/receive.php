<?php

/**
 * Take one batch of questions from the publishing machine.
 *
 * Every question goes through Question::validate() and
 * Question::save(), the same door the editor uses. Figures arrive as
 * uploaded files and are named here; a path the sender puts in the
 * payload is never stored.
 *
 * A question sent with its origin (PublishSync) updates the row it was
 * published as, keeping that row's id, or is added with its origin. A
 * request carrying "present" (the chapter's question ids over there)
 * hides the published questions that are no longer among them.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib_sync.php';

header('Content-Type: application/json');

$payload   = sync_read_request();
$chapter   = sync_chapter($payload);
$questions = (array)($payload['questions'] ?? []);

// Only hiding, in a chapter this site does not have: nothing to do, and
// no empty chapter should be made for it.
if (!$chapter && $questions === []) {
    exit(json_encode(['protocol' => PublishSync::PROTOCOL, 'saved' => 0, 'updated' => 0, 'skipped' => 0, 'hidden' => 0, 'failed' => []]));
}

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
    $updatedCount = 0;
    $skippedCount = 0;
    $hiddenCount  = 0;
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

        // Which row this is. Sent with its origin: by PublishSync::match().
        // From an older sender: added unless its text is already here.
        $liveId = null;
        $origin = isset($q['publish_hash']) ? [
            'id' => (int)($q['id'] ?? 0), 'hash' => (string)$q['publish_hash'], 'fp' => $fingerprint,
            'past' => array_values(array_filter((array)($q['past_fingerprints'] ?? []), 'is_string')),
        ] : null;
        if ($origin !== null && $origin['id'] > 0) {
            [$state, $row] = PublishSync::match($chapterId, $origin);
            if ($state === 'same' || $state === 'duplicate') {
                $skippedCount++;
                continue;
            }
            $liveId = $row ? (int)$row['id'] : null;
        } elseif (Db::value('SELECT 1 FROM questions WHERE chapter_id = ? AND fingerprint = ?', [$chapterId, $fingerprint])) {
            $skippedCount++;
            continue;
        }

        $q['chapter_id'] = $chapterId;
        $q['category'] = $category;
        // A topic id from the publishing machine means nothing here: the topic
        // goes by name (migration 061). An older sender sends no name and
        // leaves this site's topic as it is.
        unset($q['topic_id']);
        if (array_key_exists('topic_name', $q)) {
            $q['topic_id'] = PublishSync::topicFor($chapterId, (string)$q['topic_name']);
        }
        $existing = $liveId ? Question::find($liveId) : null;
        // A picture taken off over there comes off here too; one still
        // there arrives as a file and replaces this one.
        if ($existing) {
            foreach (['image' => 'remove_image', 'solution_image' => 'remove_solution_image'] as $col => $flag) {
                $q[$flag] = empty($q[$col]) && !empty($existing[$col]) ? 1 : 0;
            }
            for ($i = 1; $i <= MAX_OPTIONS; $i++) {
                $q["remove_option{$i}_image"] = empty($q["option{$i}_image"]) && !empty($existing["option{$i}_image"]) ? 1 : 0;
            }
        }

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
            $fail($idx, $q, error_text($e));
            continue;
        }

        $valErrors = Question::validate($q, $mappedFiles, $existing ?? []);
        if ($valErrors !== []) {
            $fail($idx, $q, implode(' ', $valErrors));
            continue;
        }

        try {
            // An update keeps the row's id (save() keeps the old version in
            // its History first), so every paper that used it still does.
            $savedId = Question::save($q, $mappedFiles, $liveId);
            if ($origin !== null && $origin['id'] > 0) {
                Db::update('questions', ['origin_id' => $origin['id'], 'origin_hash' => $origin['hash']], 'id = ?', [$savedId]);
            }
            $liveId ? $updatedCount++ : $successCount++;
        } catch (PDOException $e) {
            // PDOException is a RuntimeException too, and a database
            // fault is not one question's problem. Out to the rollback.
            throw $e;
        } catch (RuntimeException $e) {
            // A figure that is too large or not a picture. That question
            // is left out and named; the rest of the batch still goes in.
            $fail($idx, $q, error_text($e));
        }
    }

    // The last request of a publish names every question the chapter has
    // over there; published ones no longer among them are hidden here.
    if (isset($payload['present']) && is_array($payload['present'])) {
        $hiddenCount = PublishSync::hideMissing($chapterId, array_map('intval', $payload['present']));
    }

    Db::pdo()->commit();
    echo json_encode([
        'protocol' => PublishSync::PROTOCOL,
        'saved'   => $successCount,
        'updated' => $updatedCount,
        'skipped' => $skippedCount,
        'hidden'  => $hiddenCount,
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
