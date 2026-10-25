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

if ($action === 'checks') {
    // 1. Load all questions
    $questions = Db::all('SELECT * FROM questions WHERE chapter_id = ? ORDER BY id', [$chapterId]);
    $errors = [];
    $hiddenCount = 0;
    $missingFigureCount = 0;
    
    $fingerprints = [];
    $totalImagesCount = 0;
    $totalImagesSize = 0;
    
    foreach ($questions as $q) {
        if (!$q['is_active']) {
            $hiddenCount++;
        }
        if (!empty($q['options_in_figure']) && empty($q['image'])) {
            $missingFigureCount++;
        }
        
        $fingerprints[] = $q['fingerprint'];
        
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
    
    try {
        $liveData = api_request('preflight.php', [
            'chapter_name' => $chapter['name'],
            'category' => $chapter['category'],
            'subject' => $subjectName,
            'fingerprints' => $fingerprints,
        ]);
    } catch (Throwable $e) {
        $errors[] = "Live server check failed: " . $e->getMessage();
        $liveData = ['existing' => [], 'chapter_exists' => false, 'post_max_size' => 8388608];
    }
    
    $existing = $liveData['existing'] ?? [];
    $skippedCount = count($existing);
    
    echo json_encode([
        'errors' => $errors,
        'warnings' => [
            'hidden' => $hiddenCount,
            'missing_figure' => $missingFigureCount,
        ],
        'total' => count($questions),
        'skipped' => $skippedCount,
        'create_chapter' => empty($liveData['chapter_exists']),
        'images_count' => $totalImagesCount,
        'images_size' => $totalImagesSize,
        'post_max_size' => $liveData['post_max_size'] ?? 8388608,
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
    
    $payloadQs = [];
    $files = [];
    
    foreach ($questions as $idx => $q) {
        $payloadQs[$idx] = $q;
        $imgFields = ['image', 'solution_image', 'option1_image', 'option2_image', 'option3_image', 'option4_image', 'option5_image', 'option6_image'];
        foreach ($imgFields as $f) {
            if (!empty($q[$f])) {
                $path = APP_ROOT . '/' . ltrim($q[$f], '/');
                if (is_file($path)) {
                    $files["q_{$idx}_{$f}"] = $path;
                }
            }
        }
        // Pictures inside the question and solution text, in marker order
        // (question first, then solution); the receiver stores each one
        // and rewrites its marker.
        $n = 0;
        foreach (array_merge(RichText::images($q['question']), RichText::images($q['solution'])) as $m) {
            if (RichText::pathOk($m['path'])) {
                $files["q_{$idx}_m" . $n] = APP_ROOT . '/' . $m['path'];
            }
            $n++;
        }
    }
    
    try {
        $res = api_request('receive.php', [
            'chapter_name' => $chapter['name'],
            'category' => $chapter['category'],
            'subject' => $subjectName,
            'questions' => $payloadQs,
        ], $files);
        
        $res['saved'] = $res['saved'] ?? $res['success_count'] ?? 0;
        $res['skipped'] = $res['skipped'] ?? $res['skipped_count'] ?? 0;

        // The screen prints "Question #position: reason". An older
        // receiver sends a plain list of messages keyed by where the
        // question sat in the batch; give those the same shape.
        if (!isset($res['failed'])) {
            $res['failed'] = [];
            foreach ((array)($res['errors'] ?? []) as $at => $reason) {
                $res['failed'][] = [
                    'position' => (int)($payloadQs[$at]['id'] ?? 0),
                    'reason'   => (string)$reason,
                ];
            }
        }
        
        echo json_encode($res);
    } catch (Throwable $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'verify') {
    try {
        $res = api_request('verify.php', [
            'chapter_name' => $chapter['name'],
            'category' => $chapter['category'],
            'subject' => $subjectName,
        ]);
        
        $localRows = Db::all('SELECT fingerprint, id FROM questions WHERE chapter_id = ? ORDER BY id', [$chapterId]);
        $liveCount = (int)($res['count'] ?? $res['question_count'] ?? 0);

        // Live keeps one question per fingerprint in a chapter, so a
        // question typed twice here arrives once. Comparing plain row
        // counts therefore called every chapter with a duplicate in it
        // a failed publish. What has to match is the set of distinct
        // questions; the duplicates are reported as what they are.
        $liveKnown = isset($res['fingerprints']) && is_array($res['fingerprints'])
            ? array_flip(array_filter($res['fingerprints'], 'is_string'))
            : null;

        $seen         = [];
        $duplicateIds = [];
        $missingIds   = [];
        foreach ($localRows as $r) {
            $fp = (string)$r['fingerprint'];
            if (isset($seen[$fp])) {
                $duplicateIds[] = (int)$r['id'];
                continue;
            }
            $seen[$fp] = true;
            if ($liveKnown !== null && !isset($liveKnown[$fp])) {
                $missingIds[] = (int)$r['id'];
            }
        }
        $localCount = count($seen);

        // An older receiver sends a count and no fingerprints; fall
        // back to counting, against distinct questions.
        $missing = $liveKnown !== null ? count($missingIds) : max(0, $localCount - $liveCount);
        $ok = $missing === 0;
        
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
                'message' => "Mismatch: Local $localCount, Live $liveCount",
            ]);
        }

        echo json_encode([
            'ok' => $ok,
            'live_count' => $liveCount,
            'local_count' => $localCount,
            'missing' => $missing,
            'missing_ids' => $missingIds,
            'duplicates' => count($duplicateIds),
            'duplicate_ids' => $duplicateIds,
            'missing_figures' => $res['missing_figures'] ?? 0,
            'is_visible' => (bool)($res['is_visible'] ?? true)
        ]);
    } catch (Throwable $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'question_ids') {
    // Return only IDs of questions that need to be sent? Or all? 
    // The JS handles skipping logic gracefully, so returning all is safe.
    $questions = Db::all('SELECT id FROM questions WHERE chapter_id = ? ORDER BY id', [$chapterId]);
    echo json_encode(['ids' => array_column($questions, 'id')]);
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Invalid action']);
