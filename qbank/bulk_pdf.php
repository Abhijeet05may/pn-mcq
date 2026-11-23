<?php

/**
 * The steps of reading a PDF with the AI (lib/PdfImport.php), called by
 * assets/js/pdf_import.js from Bulk upload: start, one page, one figure,
 * finish, cancel. One page is one request and one model call. Answers in
 * JSON; the import itself waits in the session.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/ImageExtractor.php';

Auth::require(AREA_QBANK);
header('Content-Type: application/json');

/** @param array<string,mixed> $out */
function pdf_reply(array $out, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    pdf_reply(['ok' => false, 'error' => 'Send the step with POST.'], 405);
}
if (!hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    pdf_reply(['ok' => false, 'error' => 'This page has expired. Reload it and start again.'], 403);
}
@set_time_limit(180);

/** The bytes of an uploaded picture, or ''. */
function pdf_upload(string $name): string
{
    $f = $_FILES[$name] ?? null;
    if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
        return '';
    }
    return (string)file_get_contents((string)$f['tmp_name']);
}

try {
    switch ((string)($_POST['action'] ?? '')) {
        case 'start':
            pdf_reply(['ok' => true] + PdfImport::start($_POST));
        case 'page':
            pdf_reply(['ok' => true] + PdfImport::readPage((int)($_POST['page'] ?? 0), (string)($_POST['kind'] ?? 'questions'), pdf_upload('image')));
        case 'figure':
            PdfImport::addFigure((int)($_POST['index'] ?? -1), (string)($_POST['field'] ?? 'image'), pdf_upload('image'));
            pdf_reply(['ok' => true]);
        case 'finish':
            $n = PdfImport::finish();
            pdf_reply(['ok' => true, 'questions' => $n, 'next' => url('qbank/bulk_preview.php')]);
        case 'cancel':
            PdfImport::cancel();
            pdf_reply(['ok' => true]);
        default:
            pdf_reply(['ok' => false, 'error' => 'Unknown step.'], 400);
    }
} catch (RuntimeException $e) {
    pdf_reply(['ok' => false, 'error' => error_text($e), 'left' => PdfImport::pagesLeft()], 422);
}
