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

$LIVE_URL = 'https://physicsnavigator.com/sync/';

function api_request(string $endpoint, array $payload, array $files = []): array
{
    global $LIVE_URL;
    $url = $LIVE_URL . $endpoint;
    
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
                        $info = @getimagesize($path);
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
    }
    
    try {
        $res = api_request('receive.php', [
            'chapter_name' => $chapter['name'],
            'category' => $chapter['category'],
            'questions' => $payloadQs,
        ], $files);
        
        $res['saved'] = $res['saved'] ?? $res['success_count'] ?? 0;
        $res['skipped'] = $res['skipped'] ?? $res['skipped_count'] ?? 0;
        $res['failed'] = $res['failed'] ?? $res['errors'] ?? [];
        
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
        ]);
        
        $localRows = Db::all('SELECT fingerprint, id FROM questions WHERE chapter_id = ?', [$chapterId]);
        $localCount = count($localRows);
        $liveCount = $res['count'] ?? 0;
        
        $fpCounts = [];
        $extraIds = [];
        foreach ($localRows as $r) {
            $fp = $r['fingerprint'];
            if (!isset($fpCounts[$fp])) {
                $fpCounts[$fp] = 0;
            }
            $fpCounts[$fp]++;
            
            // If we have seen this fingerprint before in the local DB, this ID is a duplicate
            if ($fpCounts[$fp] > 1) {
                $extraIds[] = $r['id'];
            }
        }
        
        // Compute missing (pure count difference)
        $missing = max(0, $localCount - $liveCount);
        $ok = ($localCount === $liveCount);
        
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
            'missing_ids' => $extraIds,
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
