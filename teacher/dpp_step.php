<?php
/**
 * One step of a DPP the AI is writing (lib/Dpp.php), called again and again
 * by teacher/dpp_draft.php until the draft is ready. JSON in, JSON out. Each
 * call makes at most one model call, so it stays inside a shared host's time
 * limit.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
header('Content-Type: application/json');

function dpp_reply(array $body): never
{
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!Features::on('dpp')) {
    dpp_reply(['ok' => false, 'error' => 'DPPs are switched off on this site.']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    dpp_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}

$tid = (int)Auth::user()['id'];
$id = (int)($_POST['draft'] ?? 0);
@set_time_limit(120);
session_write_close();

try {
    $d = Dpp::find($tid, $id);
    if (!$d) {
        dpp_reply(['ok' => false, 'error' => 'That draft is not yours.']);
    }
    $p = ((string)($_POST['action'] ?? 'step')) === 'progress' || $d['status'] !== 'writing' ? Dpp::progress($d) : Dpp::step($tid, $id);
    dpp_reply(['ok' => true] + $p);
} catch (InvalidArgumentException $e) {
    dpp_reply(['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('DPP step failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    dpp_reply(['ok' => false, 'error' => 'This step failed. Press Continue to try again.']);
}
