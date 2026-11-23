<?php
// Questions read from a PDF by the AI (lib/PdfImport.php, qbank/bulk_pdf.php,
// 1.56.0), against tools/ai_mock.php: the steps, the page and figure
// pictures, the key page, the joins, the limits, then the same preview and
// commit as Word and Excel. Run through the mock:
//     php tools/scratch/run_with_mock.php tools/test_pdf_import.php
require __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/ImageExtractor.php';
const BASE = 'http://localhost/pn-mcq/';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
function http(string $jar, string $path, ?array $post = null): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 180]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        $multipart = (bool)array_filter($post, static fn($v) => $v instanceof CURLFile);
        curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['code' => $code, 'loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
function csrf(string $html): string { preg_match('/name="_csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
function clean(string $html): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $html); }

$made = [];
/** A picture file, as the browser would send it. */
function picture(string $type, int $w = 120, int $h = 160): string
{
    global $made;
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    imageline($im, 5, 5, $w - 5, $h - 5, imagecolorallocate($im, 0, 0, 0));
    $f = tempnam(sys_get_temp_dir(), 'pdfimg');
    $type === 'png' ? imagepng($im, $f) : imagejpeg($im, $f, 85);
    imagedestroy($im);
    return $made[] = $f;
}

$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all("SELECT * FROM ai_usage WHERE day = CURDATE() AND who LIKE 'pdf%'");
$tag = bin2hex(random_bytes(3));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => "ZZ pdf import $tag", 'category' => $cat, 'is_visible' => 0]);
$editorId = Db::insert('admin_users', ['username' => "zz_pdf_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ pdf', 'role' => 'editor']);
$jar = tempnam(sys_get_temp_dir(), 'pdf');
$tokens = [];

try {
    foreach (['ai_key_gemini' => Ai::encrypt('test-key-gemini'), 'aifix_enabled' => '0', 'aifix_provider' => 'gemini', 'aifix_model' => 'gemini-3.8-flash',
              'staff_2step' => '0', 'pdf_daily_pages' => '100'] as $k => $v) {
        set_setting($k, $v);
    }
    Db::run("DELETE FROM ai_usage WHERE day = CURDATE() AND who LIKE 'pdf%'");
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_pdf_$tag", 'password' => $pw]);

    $off = http($jar, 'qbank/bulk_upload.php?mode=pdf')['body'];
    check('the PDF tab, and why it waits with the AI checker off', clean($off) && str_contains($off, 'PDF (read by AI)') && str_contains($off, 'needs the AI checker switched on') && !str_contains($off, 'id="pdf-import"'));
    set_setting('aifix_enabled', '1');
    $tab = http($jar, 'qbank/bulk_upload.php?mode=pdf')['body'];
    check('the PDF tab: the reader, both ticks on, today\'s pages', str_contains($tab, 'id="pdf-import"') && str_contains($tab, 'assets/vendor/pdfjs/pdf.min.js')
        && str_contains($tab, 'id="pdf-ai" checked') && str_contains($tab, 'id="pdf-hidden" checked') && str_contains($tab, '100 of 100 pages left'));
    $t = csrf($tab) ?: (preg_match('/data-csrf="([^"]+)"/', $tab, $m) ? $m[1] : '');
    $step = static function (array $post) use ($jar, $t): array {
        $r = http($jar, 'qbank/bulk_pdf.php', $post + ['_csrf' => $t]);
        return ['code' => $r['code'], 'json' => json_decode($r['body'], true) ?: ['raw' => substr($r['body'], 0, 300)]];
    };
    $bad = http($jar, 'qbank/bulk_pdf.php', ['_csrf' => 'wrong', 'action' => 'cancel']);
    check('the token is needed', $bad['code'] === 403 && str_contains($bad['body'], 'expired'), $bad['code'] . ' ' . substr($bad['body'], 0, 200));
    check('a chapter is needed', ($r = $step(['action' => 'start', 'chapter_id' => 0, 'pages' => 2]))['code'] === 422 && str_contains($r['json']['error'], 'chapter'));
    check('no page before starting', ($r = $step(['action' => 'page', 'page' => 1, 'kind' => 'questions', 'image' => new CURLFile(picture('jpg'), 'image/jpeg', 'p.jpg')]))['code'] === 422 && str_contains($r['json']['error'], 'Start again'));
    set_setting('pdf_daily_pages', '2');
    check('the day\'s pages are a limit', ($r = $step(['action' => 'start', 'chapter_id' => $chapterId, 'pages' => 3]))['code'] === 422 && str_contains($r['json']['error'], 'Only 2 more'));
    set_setting('pdf_daily_pages', '100');
    $r = $step(['action' => 'start', 'chapter_id' => $chapterId, 'pages' => 4, 'difficulty' => 'hard', 'numerical_tolerance' => '0.1', 'from_ai' => '1', 'hidden' => '1', 'filename' => 'DPP 7.pdf']);
    check('started', $r['code'] === 200 && $r['json']['ok'] && $r['json']['left'] === 100, json_encode($r));

    check('a page must be a picture', ($r = $step(['action' => 'page', 'page' => 1, 'kind' => 'questions', 'image' => new CURLFile(__FILE__, 'image/jpeg', 'p.jpg')]))['code'] === 422 && str_contains($r['json']['error'], 'PNG or JPEG'));
    $p1 = $step(['action' => 'page', 'page' => 1, 'kind' => 'questions', 'image' => new CURLFile(picture('jpg'), 'image/jpeg', 'p1.jpg')]);
    check('page 1: two questions, a figure placed', $p1['code'] === 200 && count($p1['json']['added']) === 2 && $p1['json']['added'][0]['figure']['w'] === 0.5 && $p1['json']['added'][1]['figure'] === null, json_encode($p1));
    check('a page is one AI call against the day', $p1['json']['left'] === 99);
    check('a figure cut from the page is kept', $step(['action' => 'figure', 'index' => 0, 'field' => 'image', 'image' => new CURLFile(picture('png', 60, 40), 'image/png', 'f.png')])['json']['ok'] === true);
    check('only a question of this PDF', $step(['action' => 'figure', 'index' => 99, 'field' => 'image', 'image' => new CURLFile(picture('png'), 'image/png', 'f.png')])['code'] === 422);
    check('only a question or solution figure', $step(['action' => 'figure', 'index' => 0, 'field' => 'option1_image', 'image' => new CURLFile(picture('png'), 'image/png', 'f.png')])['code'] === 422);
    $p2 = $step(['action' => 'page', 'page' => 2, 'kind' => 'questions', 'image' => new CURLFile(picture('jpg'), 'image/jpeg', 'p2.jpg')]);
    check('page 2: two more, and the end of the question before', count($p2['json']['added']) === 2 && $p2['json']['joined'] === true);
    $p3 = $step(['action' => 'page', 'page' => 3, 'kind' => 'key', 'image' => new CURLFile(picture('jpg'), 'image/jpeg', 'p3.jpg')]);
    check('page 3: an answer key', $p3['json']['ok'] && $p3['json']['key'] === 2 && !$p3['json']['added']);
    $p9 = $step(['action' => 'page', 'page' => 9, 'kind' => 'questions', 'image' => new CURLFile(picture('jpg'), 'image/jpeg', 'p9.jpg')]);
    check('a page the AI cannot read says so, and is counted', $p9['code'] === 422 && str_contains($p9['json']['error'], 'did not read page 9') && $p9['json']['left'] === 96);

    $fin = $step(['action' => 'finish']);
    check('finish opens the preview', $fin['json']['ok'] && $fin['json']['questions'] === 4 && str_contains($fin['json']['next'], 'bulk_preview.php'), json_encode($fin));
    $html = http($jar, 'qbank/bulk_preview.php')['body'];
    if (preg_match('#uploads/temp/([a-f0-9]{16})/#', $html, $m)) $tokens[] = $m[1];
    check('the preview: every question, its page and number', clean($html) && str_contains($html, 'All (4)') && str_contains($html, 'PDF page 1, Q 1') && str_contains($html, 'PDF page 2, Q 4'));
    check('each card shows its page to compare', substr_count($html, 'of the PDF, to compare') === 4 && preg_match('#<img src="[^"]*uploads/temp/[a-f0-9]{16}/[a-f0-9]{16}\.jpg"#', $html) === 1);
    check('the ticks are stated, and where the questions came from', str_contains($html, 'stay hidden from students') && str_contains($html, 'They get the AI label') && str_contains($html, 'Read by the AI from 3 pages'));
    check('a marker from the AI is not a picture', str_contains($html, '[ [img:uploads/x.png] ]') && !str_contains($html, 'uploads/x.png"'));
    check('the join is noted', str_contains($html, 'Joined across pages 1 and 2'));
    check('no printed answer: flagged, never supplied', str_contains($html, 'No answer found in the PDF for question 3'));
    check('the page and the key disagree: flagged', str_contains($html, 'The page next to the question gives a but the answer key gives b'));
    check('a figure the browser did not cut is flagged', str_contains($html, 'could not be cut from the page'));

    $import = null;
    // A person sets the missing key and leaves out the question whose figure is not there.
    $r = http($jar, 'qbank/bulk_commit.php', ['_csrf' => csrf($html), 'edits' => json_encode([2 => ['correct_options' => '1,3'], 3 => ['skip' => '1']]), 'file_count' => '0', 'form_complete' => '1']);
    $rows = Db::all('SELECT * FROM questions WHERE chapter_id = ? ORDER BY id', [$chapterId]);
    check('committed: the three kept', count($rows) === 3, (string)count($rows));
    $byQ = [];
    foreach ($rows as $row) $byQ[] = $row;
    check('every one hidden, with the AI label', !array_filter($rows, static fn($q) => (int)$q['is_active'] !== 0) && array_unique(array_column($rows, 'source')) === ['ai']);
    check('the key page gave question 1 its key', $byQ[0]['correct_options'] === '3' && $byQ[0]['difficulty'] === 'hard');
    check('the figure cut from the page is the question\'s', preg_match('#^uploads/questions/\d{8}_[a-f0-9]{16}\.png$#', (string)$byQ[0]['image']) === 1 && is_file(APP_ROOT . '/' . $byQ[0]['image']));
    check('a numerical answer printed on the page, with the tolerance chosen', $byQ[1]['question_type'] === 'numerical' && (float)$byQ[1]['numerical_answer'] === 4.5 && (float)$byQ[1]['numerical_tolerance'] === 0.1);
    check('the text of question 2 runs on from page 2', str_contains($byQ[1]['question'], 'measured at the bottom'));
    check('a key set by a person in the preview', $byQ[2]['correct_options'] === '1,3' && $byQ[2]['question_type'] === 'multiple');
    check('the page pictures did not go into the bank', !Db::value("SELECT 1 FROM questions WHERE chapter_id = ? AND (image LIKE '%.jpg' OR solution_image LIKE '%.jpg')", [$chapterId]));
    check('staging is gone', !$tokens || !is_dir(UPLOAD_DIR . '/temp/' . $tokens[0]));
    check('the import is on record', (string)Db::value('SELECT filename FROM import_batches WHERE chapter_id = ?', [$chapterId]) === 'DPP 7.pdf');

    // Stopping throws the pages away.
    $step(['action' => 'start', 'chapter_id' => $chapterId, 'pages' => 1]);
    $step(['action' => 'page', 'page' => 1, 'kind' => 'questions', 'image' => new CURLFile(picture('jpg'), 'image/jpeg', 'p1.jpg')]);
    $dirs = glob(UPLOAD_DIR . '/temp/*', GLOB_ONLYDIR) ?: [];
    $newest = $dirs ? max(array_map('filemtime', $dirs)) : 0;
    $step(['action' => 'cancel']);
    check('stopping keeps nothing', ($r = $step(['action' => 'finish']))['code'] === 422);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $p = http($jar, 'qbank/bulk_preview.php')['body'];
    if (csrf($p) !== '') {
        http($jar, 'qbank/bulk_upload_cancel.php', ['_csrf' => csrf($p)]);
    }
    foreach (Db::all('SELECT id, image, solution_image FROM questions WHERE chapter_id = ?', [$chapterId]) as $row) {
        Db::run('DELETE FROM question_revisions WHERE question_id = ?', [$row['id']]);
        foreach ([$row['image'], $row['solution_image']] as $f) if ($f) @unlink(APP_ROOT . '/' . $f);
    }
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM import_batches WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$editorId]);
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_pdf_$tag"]);
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s) {
        Db::insert('app_settings', $s);
    }
    Db::run("DELETE FROM ai_usage WHERE day = CURDATE() AND who LIKE 'pdf%'");
    foreach ($usageBackup as $u) {
        Db::insert('ai_usage', $u);
    }
    foreach ($tokens as $t) ImageExtractor::discard($t);
    foreach (array_merge($made, [$jar]) as $f) @unlink($f);
    echo "\ncleaned up\n";
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
