<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_QBANK);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['error' => 'Method not allowed']));
}

csrf_check();

$action = $_POST['action'] ?? '';
$chapterId = (int)($_POST['chapter_id'] ?? 0);
$chapter = Chapter::find($chapterId);
if (!$chapter) {
    http_response_code(404);
    exit(json_encode(['error' => 'Chapter not found']));
}

// Ids differ between this database and the live one; names do not.
$subjectName = (string)Db::value('SELECT name FROM subjects WHERE id = ?', [(int)($chapter['subject_id'] ?? Subject::DEFAULT_ID)]);

if (empty(SYNC_URL) || empty(SYNC_SECRET)) {
    http_response_code(500);
    exit(json_encode(['error' => 'Publishing is not set up on this machine. Add sync_url and '
        . 'sync_secret to config/credentials.local.php.']));
}

function api_request(string $endpoint, array $payload, array $files = []): array
{
    $url = SYNC_URL . $endpoint;

    // Makes every request different even when two carry the same data
    // in the same second. The live side refuses a signature it has
    // already seen, so without this an honest repeat looks like a replay.
    $payload['nonce'] = bin2hex(random_bytes(8));

    $ch = curl_init($url);
    $timestamp = (string)time();
    $payloadJson = json_encode($payload);
    $signature = hash_hmac('sha256', $timestamp . "\n" . $payloadJson, SYNC_SECRET);
    
    $headers = [
        'Accept: application/json',
    ];
    
    $postData = [
        'payload' => $payloadJson,
        'ts' => $timestamp,
        'sig' => $signature,
    ];

    if ($files !== []) {
        foreach ($files as $k => $f) {
            $postData[$k] = new CURLFile(realpath($f), mime_content_type($f), basename($f));
        }
    }
    
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    
    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    
    if ($err !== '') {
        throw new RuntimeException("cURL Error: $err");
    }
    
    $data = json_decode((string)$response, true);
    if ($status >= 400 || !is_array($data)) {
        $msg = $data['error'] ?? "HTTP $status: " . substr((string)$response, 0, 100);
        throw new RuntimeException("Server error: $msg");
    }
    
    return $data;
}

/**
 * Ask live what it holds of this chapter (PublishSync): each question new,
 * changed, same or a duplicate, and how many it would hide. A live site on
 * older code would add copies instead of updating, so it is refused.
 *
 * @return array{0:array<int,string>,1:array} status by local id, the full reply
 */
function live_status(array $chapter, string $subjectName, array $questions): array
{
    $items = PublishSync::describeAll($questions);
    $live = api_request('preflight.php', [
        'chapter_name' => $chapter['name'],
        'category' => $chapter['category'],
        'subject' => $subjectName,
        'fingerprints' => array_column($items, 'fp'),
        'items' => $items,
    ]);
    if ((int)($live['protocol'] ?? 1) < PublishSync::PROTOCOL) {
        throw new RuntimeException('The live site runs older code, which would add copies instead of updating questions. '
            . 'Upload the new version there and run its database update first.');
    }
    $status = [];
    foreach ((array)($live['status'] ?? []) as $id => $s) {
        $status[(int)$id] = (string)$s;
    }
    return [$status, $live];
}

/**
 * Changed questions whose answer key differs from the key they had when
 * the chapter was last published, read from their History. A key change
 * re-marks nothing already submitted, but it is worth publishing knowingly.
 *
 * @return int[]
 */
function key_changes(int $chapterId, array $questions, array $status): array
{
    $since = Db::value('SELECT MAX(published_at) FROM publish_log WHERE chapter_id = ?', [$chapterId]);
    if (!$since) {
        return [];
    }
    $key = static fn(array $r): string => ($r['question_type'] ?? '') === 'numerical'
        ? (string)(float)($r['numerical_answer'] ?? 0) : implode(',', parse_options((string)($r['correct_options'] ?? '')));
    $out = [];
    foreach ($questions as $q) {
        if (($status[(int)$q['id']] ?? '') !== 'changed') {
            continue;
        }
        $first = Db::value('SELECT snapshot FROM question_revisions WHERE question_id = ? AND created_at >= ? ORDER BY id LIMIT 1', [(int)$q['id'], $since]);
        $then = $first ? json_decode((string)$first, true) : null;
        if (is_array($then) && $key($then) !== $key($q)) {
            $out[] = (int)$q['id'];
        }
    }
    return $out;
}

if ($action === 'checks') {
    // 1. Load all questions
    $questions = Db::all('SELECT * FROM questions WHERE chapter_id = ? AND ' . Question::bankSql() . ' ORDER BY id', [$chapterId]);
    $errors = [];
    $hiddenCount = 0;
    $missingFigureCount = 0;
    
    $totalImagesCount = 0;
    $totalImagesSize = 0;
    
    foreach ($questions as $q) {
        if (!$q['is_active']) {
            $hiddenCount++;
        }
        if (!empty($q['options_in_figure']) && empty($q['image'])) {
            $missingFigureCount++;
        }


        // Checks
        if (!$q['fingerprint']) {
            $errors[] = "Question {$q['id']} is missing a fingerprint.";
        }

        foreach (array_merge(RichText::problems($q['question']), RichText::problems($q['solution'])) as $problem) {
            $errors[] = "Question {$q['id']}: $problem";
        }
        foreach (array_merge(RichText::images($q['question']), RichText::images($q['solution'])) as $m) {
            if (RichText::pathOk($m['path'])) {
                $totalImagesCount++;
                $totalImagesSize += filesize(APP_ROOT . '/' . $m['path']);
            }
        }

        $imgFields = ['image', 'solution_image', 'option1_image', 'option2_image', 'option3_image', 'option4_image', 'option5_image', 'option6_image'];
        foreach ($imgFields as $f) {
            if (!empty($q[$f])) {
                $path = APP_ROOT . '/' . ltrim($q[$f], '/');
                if (!is_file($path)) {
                    $errors[] = "Question {$q['id']}: missing file $path";
                } else {
                    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                    if (in_array($ext, ['emf', 'wmf'], true)) {
                        $errors[] = "Question {$q['id']}: unsupported format $ext";
                    } else {
                        // An SVG has no size getimagesize() can read; it is
                        // checked by cleaning it, as the receiver will.
                        $info = $ext === 'svg'
                            ? SvgSanitizer::clean((string)file_get_contents($path)) !== null
                            : @getimagesize($path);
                        if (!$info) {
                            $errors[] = "Question {$q['id']}: unreadable image $path";
                        } else {
                            $totalImagesCount++;
                            $totalImagesSize += filesize($path);
                        }
                    }
                }
            }
        }
    }
    
    $status = [];
    try {
        [$status, $liveData] = live_status($chapter, $subjectName, $questions);
    } catch (Throwable $e) {
        $errors[] = "Live server check failed: " . error_text($e);
        $liveData = ['chapter_exists' => false, 'post_max_size' => 8388608, 'max_file_uploads' => 20, 'to_hide' => 0];
    }
    $counts = array_count_values($status) + ['new' => 0, 'changed' => 0, 'same' => 0, 'duplicate' => 0];

    echo json_encode([
        'errors' => $errors,
        'warnings' => [
            'hidden' => $hiddenCount,
            'missing_figure' => $missingFigureCount,
            'key_changed' => key_changes($chapterId, $questions, $status),
        ],
        'total' => count($questions),
        'new' => $counts['new'],
        'changed' => $counts['changed'],
        'same' => $counts['same'],
        'duplicate' => $counts['duplicate'],
        'to_hide' => (int)($liveData['to_hide'] ?? 0),
        // Kept for a page from before updates existed.
        'skipped' => $counts['same'] + $counts['duplicate'],
        'create_chapter' => empty($liveData['chapter_exists']),
        'images_count' => $totalImagesCount,
        'images_size' => $totalImagesSize,
        'post_max_size' => $liveData['post_max_size'] ?? 8388608,
        'max_file_uploads' => $liveData['max_file_uploads'] ?? 20,
    ]);
    exit;
}

if ($action === 'publish_batch') {
    $batchIds = $_POST['ids'] ?? '';
    $ids = array_filter(array_map('intval', explode(',', $batchIds)));
    
    if (!$ids) {
        echo json_encode(['success_count' => 0, 'skipped_count' => 0, 'errors' => []]);
        exit;
    }
    
    $inClause = implode(',', array_fill(0, count($ids), '?'));
    $questions = Db::all("SELECT * FROM questions WHERE id IN ($inClause)", $ids);

    $imgFields = ['image', 'solution_image', 'option1_image', 'option2_image', 'option3_image', 'option4_image', 'option5_image', 'option6_image'];

    // A chunk of questions here can carry far more picture files than the
    // live server's own max_file_uploads allows in one request; PHP there
    // drops whatever is past that count with no error of its own, and a
    // marker whose file never arrived fails flatly with "A picture inside
    // the text did not arrive." So the actual file count, not the question
    // count, decides where one request to receive.php ends and the next
    // begins. A small margin below the live limit, not the limit itself,
    // since a nonce/timestamp/signature ride along too.
    $maxFiles = max(5, (int)($_POST['max_files'] ?? 20) - 2);

    $out = ['saved' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => []];

    $payloadQs = [];
    $files = [];
    $fileCount = 0;

    $flush = static function () use (&$payloadQs, &$files, &$fileCount, &$out, $chapter, $subjectName): void {
        if ($payloadQs === []) {
            return;
        }
        try {
            $res = api_request('receive.php', [
                'chapter_name' => $chapter['name'],
                'category' => $chapter['category'],
                'subject' => $subjectName,
                'questions' => $payloadQs,
            ], $files);

            $out['saved'] += $res['saved'] ?? $res['success_count'] ?? 0;
            $out['updated'] += $res['updated'] ?? 0;
            $out['skipped'] += $res['skipped'] ?? $res['skipped_count'] ?? 0;

            // The screen prints "Question #position: reason". An older
            // receiver sends a plain list of messages keyed by where the
            // question sat in this request; give those the same shape.
            if (isset($res['failed'])) {
                foreach ((array)$res['failed'] as $f) {
                    $out['failed'][] = $f;
                }
            } else {
                foreach ((array)($res['errors'] ?? []) as $at => $reason) {
                    $out['failed'][] = [
                        'position' => (int)($payloadQs[$at]['id'] ?? 0),
                        'reason'   => (string)$reason,
                    ];
                }
            }
        } catch (Throwable $e) {
            $out['failed'][] = ['position' => 0, 'reason' => error_text($e)];
        }
        $payloadQs = [];
        $files = [];
        $fileCount = 0;
    };

    foreach ($questions as $q) {
        // Its topic by name: live finds or makes its own (migration 061).
        $q['topic_name'] = PublishSync::topicName($q);
        unset($q['topic_id']);
        // Its origin, so live updates the row it was published as.
        $q['publish_hash'] = PublishSync::hash($q);
        $q['past_fingerprints'] = PublishSync::pastFingerprints((int)$q['id'], (string)$q['fingerprint']);

        $qFiles = [];
        foreach ($imgFields as $f) {
            if (!empty($q[$f])) {
                $path = APP_ROOT . '/' . ltrim($q[$f], '/');
                if (is_file($path)) {
                    $qFiles[$f] = $path;
                }
            }
        }
        // Pictures inside the question and solution text, in marker order
        // (question first, then solution); the receiver stores each one
        // and rewrites its marker.
        $n = 0;
        $qMarkers = [];
        foreach (array_merge(RichText::images($q['question']), RichText::images($q['solution'])) as $m) {
            if (RichText::pathOk($m['path'])) {
                $qMarkers['m' . $n] = APP_ROOT . '/' . $m['path'];
            }
            $n++;
        }

        // Adding this question would push the request over the file
        // ceiling: send what is queued first, then start again with
        // this one — unless nothing is queued yet, in which case this
        // one question alone carries more pictures than fit, and goes
        // by itself rather than never being sent at all.
        if ($payloadQs !== [] && $fileCount + count($qFiles) + count($qMarkers) > $maxFiles) {
            $flush();
        }

        $idx = count($payloadQs);
        $payloadQs[$idx] = $q;
        foreach ($qFiles as $f => $path) {
            $files["q_{$idx}_{$f}"] = $path;
        }
        foreach ($qMarkers as $m => $path) {
            $files["q_{$idx}_{$m}"] = $path;
        }
        $fileCount += count($qFiles) + count($qMarkers);
    }
    $flush();

    echo json_encode($out);
    exit;
}

if ($action === 'verify') {
    try {
        $res = api_request('verify.php', [
            'chapter_name' => $chapter['name'],
            'category' => $chapter['category'],
            'subject' => $subjectName,
        ]);
        
        $localRows = Db::all('SELECT * FROM questions WHERE chapter_id = ? AND ' . Question::bankSql() . ' ORDER BY id', [$chapterId]);
        $liveCount = (int)($res['count'] ?? $res['question_count'] ?? 0);

        // Live keeps one question per fingerprint in a chapter, so a
        // question typed twice here arrives once. Comparing plain row
        // counts therefore called every chapter with a duplicate in it
        // a failed publish. What has to match is the set of distinct
        // questions; the duplicates are reported as what they are.
        $liveKnown = isset($res['fingerprints']) && is_array($res['fingerprints'])
            ? array_flip(array_filter($res['fingerprints'], 'is_string'))
            : null;

        // Live sends each published question's hash by its origin: a
        // question here is missing there, or there as an older version.
        $origins = isset($res['origins']) ? array_map('strval', (array)$res['origins']) : null;

        $seen         = [];
        $duplicateIds = [];
        $missingIds   = [];
        $staleIds     = [];
        foreach ($localRows as $r) {
            $fp = (string)$r['fingerprint'];
            if (isset($seen[$fp])) {
                $duplicateIds[] = (int)$r['id'];
                continue;
            }
            $seen[$fp] = true;
            if ($origins !== null) {
                $liveHash = $origins[(string)$r['id']] ?? null;
                if ($liveHash === null) {
                    $missingIds[] = (int)$r['id'];
                } elseif ($liveHash !== PublishSync::hash($r)) {
                    $staleIds[] = (int)$r['id'];
                }
            } elseif ($liveKnown !== null && !isset($liveKnown[$fp])) {
                $missingIds[] = (int)$r['id'];
            }
        }
        $localCount = count($seen);

        // An older receiver sends a count and no fingerprints; fall
        // back to counting, against distinct questions.
        $missing = ($origins !== null || $liveKnown !== null) ? count($missingIds) : max(0, $localCount - $liveCount);
        $ok = $missing === 0 && $staleIds === [];
        
        if ($ok) {
            Db::insert('publish_log', [
                'chapter_id' => $chapterId,
                'status' => 'sent',
                'message' => "Published $localCount questions",
            ]);
        } else {
            Db::insert('publish_log', [
                'chapter_id' => $chapterId,
                'status' => 'failed',
                'message' => "Mismatch: Local $localCount, Live $liveCount, missing $missing, out of date " . count($staleIds),
            ]);
        }

        echo json_encode([
            'ok' => $ok,
            'live_count' => $liveCount,
            'local_count' => $localCount,
            'missing' => $missing,
            'missing_ids' => $missingIds,
            'stale' => count($staleIds),
            'stale_ids' => $staleIds,
            'unlinked' => (int)($res['unlinked'] ?? 0),
            'duplicates' => count($duplicateIds),
            'duplicate_ids' => $duplicateIds,
            'missing_figures' => $res['missing_figures'] ?? 0,
            'is_visible' => (bool)($res['is_visible'] ?? true)
        ]);
    } catch (Throwable $e) {
        echo json_encode(['error' => error_text($e)]);
    }
    exit;
}

if ($action === 'question_ids') {
    // Only what live does not have as it stands here: new and changed.
    // Sending the rest would upload every picture again for nothing.
    $questions = Db::all('SELECT * FROM questions WHERE chapter_id = ? AND ' . Question::bankSql() . ' ORDER BY id', [$chapterId]);
    try {
        [$status] = live_status($chapter, $subjectName, $questions);
    } catch (Throwable $e) {
        echo json_encode(['error' => error_text($e)]);
        exit;
    }
    $send = array_values(array_filter(array_map('intval', array_column($questions, 'id')),
        static fn(int $id): bool => in_array($status[$id] ?? 'new', ['new', 'changed'], true)));
    echo json_encode(['ids' => $send, 'total' => count($questions)]);
    exit;
}

if ($action === 'hide') {
    // The last step: live hides the published questions this chapter no
    // longer has (deleted or moved here). Never deleted there.
    try {
        $res = api_request('receive.php', [
            'chapter_name' => $chapter['name'],
            'category' => $chapter['category'],
            'subject' => $subjectName,
            'questions' => [],
            'present' => array_map('intval', array_column(Db::all('SELECT id FROM questions WHERE chapter_id = ? AND ' . Question::bankSql(), [$chapterId]), 'id')),
        ]);
        echo json_encode(['hidden' => (int)($res['hidden'] ?? 0)]);
    } catch (Throwable $e) {
        echo json_encode(['error' => error_text($e)]);
    }
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Invalid action']);
