<?php
/**
 * Note covers, for the staff Notes page (JSON, POST with the token).
 *
 *   action=pdf      a cover the browser drew from a PDF's first page
 *                   (file "cover"); never replaces an uploaded or AI one
 *   action=ai       ask the AI for a cover; the cleaned SVG waits in the
 *                   session and comes back to be looked at, nothing saved
 *   action=ai_use   keep the cover just shown (from the session, never
 *                   from the browser)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('notes');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only.']);
    exit;
}
csrf_check();

$me = Auth::user();
$by = (string)($me['name'] ?? 'Staff');
$id = (int)($_POST['id'] ?? 0);
$action = (string)($_POST['action'] ?? '');

try {
    if ($action === 'pdf') {
        $done = Notes::setPdfCover($id, $_FILES['cover'] ?? [], $by);
        echo json_encode(['ok' => true, 'kept' => $done]);
        exit;
    }

    if ($action === 'ai') {
        if (!Ai::enabled()) {
            throw new RuntimeException('The AI helper is switched off. The super admin switches it on in AI helpers.');
        }
        $note = Notes::find($id);
        if (!$note) {
            throw new RuntimeException('That note no longer exists.');
        }
        @set_time_limit(120);
        // A model sometimes leaves something the cleaner must refuse; one more try.
        $svg = null;
        for ($i = 0; $i < 2 && $svg === null; $i++) {
            $svg = Notes::coverFromReply(Ai::noteCover((int)($me['id'] ?? 0), $note, Notes::hue((string)$note['colour'])));
        }
        if ($svg === null) {
            throw new RuntimeException('The AI did not draw a picture that could be used. Try again.');
        }
        $_SESSION['note_ai_cover'] = ['id' => $id, 'svg' => $svg];
        echo json_encode(['ok' => true, 'src' => 'data:image/svg+xml;base64,' . base64_encode($svg)]);
        exit;
    }

    if ($action === 'ai_use') {
        $wait = $_SESSION['note_ai_cover'] ?? null;
        if (!is_array($wait) || (int)$wait['id'] !== $id) {
            throw new RuntimeException('Make the picture again; it was not kept.');
        }
        unset($_SESSION['note_ai_cover']);
        $path = Notes::useAiCover($id, (string)$wait['svg'], $by);
        echo json_encode(['ok' => true, 'url' => image_url($path)]);
        exit;
    }

    throw new RuntimeException('Unknown request.');
} catch (RuntimeException $e) {
    echo json_encode(['ok' => false, 'error' => error_text($e)]);
}
