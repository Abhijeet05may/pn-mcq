<?php
// The bulk upload page (1.100.0): the three kinds of file as cards, the form
// in numbered steps, and the drop boxes (includes/drop_field.php,
// assets/js/dropzone.js). The boxes keep each file input's name and id, so a
// Word paper and key still reach the preview as before. Cleans up after itself.
//     php tools/test_bulk_upload_page.php
require __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/drop_field.php';
const BASE = 'http://localhost/pn-mcq/';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
function http(string $jar, string $path, ?array $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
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
/** The <input> tag with this id, or ''. */
function input_tag(string $html, string $id): string { return preg_match('/<input[^>]*\bid="' . preg_quote($id, '/') . '"[^>]*>/', $html, $m) ? $m[0] : ''; }
/** The drop box around an input: its opening tag. */
function drop_tag(string $html, string $id): string
{
    $at = strpos($html, 'id="' . $id . '"');
    if ($at === false) {
        return '';
    }
    $open = strrpos(substr($html, 0, $at), '<div class="drop"');
    return $open === false ? '' : substr($html, $open, strpos($html, '>', $open) - $open + 1);
}

// ---- the helpers, without the server --------------------------------------------------------------
check('sizes are named as a person reads them', drop_size(20971520) === '20 MB' && drop_size(1572864) === '1.5 MB' && drop_size(524288) === '512 KB' && drop_size(10) === '1 KB',
    drop_size(1572864));
$lim = upload_limits();
check('the server\'s limits are read, the file never above the whole form', $lim['file'] > 0 && $lim['post'] > 0 && $lim['file'] <= $lim['post'], json_encode($lim));
$box = drop_field(['id' => 'zz-f', 'label' => 'A "file"', 'accept' => '.pdf,application/pdf', 'kinds' => 'PDF (.pdf)', 'max' => 0]);
check('a box with no name posts nothing, and no size limit is said', !str_contains($box, ' name=') && str_contains($box, 'data-max="0"') && str_contains($box, '>PDF (.pdf)</p>'));
check('its label is escaped and joined to the input', str_contains($box, '<label class="drop-label" for="zz-f">A &quot;file&quot;</label>') && str_contains($box, 'aria-describedby="zz-f-kinds"'));
$box = drop_field(['id' => 'zz-g', 'name' => 'g', 'required' => true, 'label' => 'G', 'accept' => '.docx', 'kinds' => 'Word', 'max' => 2097152, 'group' => 'w', 'match' => 'key|(^|[^a-z])ans']);
check('a box in a group says its group, its match and its limit', str_contains($box, 'data-drop-group="w"') && str_contains($box, 'data-drop-match="key|(^|[^a-z])ans"')
    && str_contains($box, 'Word, up to 2 MB') && preg_match('/<input[^>]*name="g"[^>]*required/', $box) === 1);
check('the box carries both of its states and a place for a message', str_contains($box, 'class="drop-empty"') && str_contains($box, 'class="drop-chosen" hidden')
    && str_contains($box, 'data-drop-change') && str_contains($box, 'data-drop-clear') && str_contains($box, 'class="drop-note" role="status" hidden'));
check('a phone is not told to drag', str_contains($box, '<span class="drop-drag"><strong>Drag the file here</strong> or </span><span class="drop-pick">choose a file</span>'));

$js = (string)file_get_contents(APP_ROOT . '/assets/js/dropzone.js');
check('the script puts a dropped file into the input and tells other scripts', str_contains($js, 'new DataTransfer()') && str_contains($js, "new Event('change', { bubbles: true })"));
check('the script stops a file let go outside a box opening in the browser', str_contains($js, "window.addEventListener('drop'") && str_contains($js, "closest('.drop-zone')"));
check('the script checks the whole form against what the server takes', str_contains($js, 'form[data-post-max]'));
$css = (string)file_get_contents(APP_ROOT . '/assets/css/admin.css');
$part = substr($css, (int)strpos($css, '/* -- bulk upload: the kind of file'));
check('the page and the box are styled in admin.css with tokens only', str_contains($part, '.drop.is-ready .drop-zone') && str_contains($part, '.bu-kind.is-on')
    && preg_match('/#[0-9a-f]{3,8}\b/i', $part) === 0);

// ---- the page --------------------------------------------------------------------------------------
$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$tag = bin2hex(random_bytes(3));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => "ZZ bulk page $tag", 'category' => $cat, 'is_visible' => 0]);
$staffId = Db::insert('admin_users', ['username' => "zz_bu_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ bu', 'role' => 'editor']);
$jar = tempnam(sys_get_temp_dir(), 'bu');

try {
    set_setting('staff_2step', '0');
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_bu_$tag", 'password' => $pw]);

    // Word
    $r = http($jar, 'qbank/bulk_upload.php?chapter_id=' . $chapterId);
    $w = $r['body'];
    check('Word: the page opens clean', $r['code'] === 200 && clean($w), (string)$r['code']);
    check('three cards for the kind of file, each keeping the chapter', substr_count($w, '<a class="bu-kind') === 3
        && str_contains($w, 'mode=excel&amp;chapter_id=' . $chapterId) && str_contains($w, 'mode=pdf&amp;chapter_id=' . $chapterId));
    check('Word\'s card is the chosen one', preg_match('#<a class="bu-kind is-on" href="[^"]*mode=word[^"]*" aria-current="page">#', $w) === 1
        && str_contains($w, '<strong>Word: paper and key</strong>') && str_contains($w, '<strong>Single file (Excel or CSV)</strong>') && str_contains($w, '<strong>PDF (read by AI)</strong>'));
    check('the form is in numbered steps', str_contains($w, '<span class="bu-step">1</span> Where they go') && str_contains($w, '<span class="bu-step">2</span> The two files')
        && !str_contains($w, '<span class="bu-step">3</span>'));
    check('the form posts files, with the server\'s limit for the whole', preg_match('#<form method="post" action="" enctype="multipart/form-data" class="bu-form" id="bu-form" data-post-max="(\d+)">#', $w, $m) === 1 && (int)$m[1] > 0);
    check('the fields keep their names', str_contains($w, 'name="mode" value="word"') && preg_match('#<select name="chapter_id" id="f-chap" class="form-control" required>#', $w) === 1
        && str_contains($w, 'name="difficulty" id="f-diff"') && str_contains($w, 'name="numerical_tolerance" id="f-tol"'));
    check('the chapter asked for is chosen', preg_match('#<option value="' . $chapterId . '"[^>]* selected#', $w) === 1);
    check('the tolerance says it is for numerical answers', str_contains($w, 'Only for numerical answers.'));
    $paper = input_tag($w, 'f-paper');
    $key = input_tag($w, 'f-key');
    check('the paper box is the paper\'s own file input', str_contains($paper, 'type="file"') && str_contains($paper, 'name="paper"') && str_contains($paper, 'accept=".docx"') && str_contains($paper, ' required'), $paper);
    check('the key box is the key\'s own file input', str_contains($key, 'name="key"') && str_contains($key, 'accept=".docx"') && str_contains($key, ' required'), $key);
    $pd = drop_tag($w, 'f-paper');
    $kd = drop_tag($w, 'f-key');
    check('both boxes are one group, the key\'s matching a key\'s name', str_contains($pd, 'data-drop-group="word"') && !str_contains($pd, 'data-drop-match')
        && str_contains($kd, 'data-drop-group="word"') && str_contains($kd, 'data-drop-match="key|answer|solution'), $kd);
    check('each box names the kind and the size it takes', preg_match('#Word \(\.docx\), up to \d+(\.\d)? [MK]B#', $w) === 1);
    check('Swap waits until both files are in', str_contains($w, '<button type="button" class="btn btn-sm" data-drop-swap="word" hidden>Swap the two files</button>'));
    check('no Excel parts on the Word form', !str_contains($w, 'name="sheet"') && !str_contains($w, 'name="from_ai"') && !str_contains($w, 'id="ai-format"'));
    check('one button reads the files, and says nothing is saved yet', str_contains($w, 'id="bu-read">Read the files</button>') && str_contains($w, 'Nothing is saved yet'));
    check('tips beside the form, for Word', str_contains($w, '<h2>What the files need</h2>') && str_contains($w, 'Word&#039;s own numbering'));
    check('the drop script is on the page', preg_match('#<script src="[^"]*assets/js/dropzone\.js[^"]*"></script>#', $w) === 1);
    check('the help box tells of dropping files', str_contains($w, 'Drag') || str_contains($w, 'drag'));

    // Excel
    $r = http($jar, 'qbank/bulk_upload.php?mode=excel');
    $x = $r['body'];
    check('Excel: the page opens clean, its card chosen', $r['code'] === 200 && clean($x) && preg_match('#<a class="bu-kind is-on" href="[^"]*mode=excel[^"]*" aria-current="page">#', $x) === 1);
    $sheet = input_tag($x, 'f-sheet');
    check('one box, the sheet\'s own input', str_contains($sheet, 'name="sheet"') && str_contains($sheet, 'accept=".xlsx,.csv"') && str_contains($sheet, ' required')
        && substr_count($x, ' data-drop ') === 1 && !str_contains($x, 'data-drop-group'), $sheet);
    check('three steps, the ticks in the third and both on', str_contains($x, '<span class="bu-step">2</span> The file') && str_contains($x, '<span class="bu-step">3</span> Before saving')
        && str_contains($x, 'name="from_ai" value="1" checked') && str_contains($x, 'name="hidden" value="1" checked'));
    check('the format for the AI is still there', str_contains($x, '<summary class="panel-head" style="cursor: pointer;">The format for the AI</summary>') && str_contains($x, 'id="ai-format"'));
    check('the button and tips for one file', str_contains($x, 'id="bu-read">Read the file</button>') && str_contains($x, '<h2>What the file needs</h2>') && !str_contains($x, 'data-drop-swap'));

    // PDF: off, then on
    set_setting('aifix_enabled', '0');
    $r = http($jar, 'qbank/bulk_upload.php?mode=pdf');
    $p = $r['body'];
    check('PDF: off, it says why and draws no reader', $r['code'] === 200 && clean($p) && str_contains($p, 'needs the AI checker switched on') && !str_contains($p, 'id="pdf-import"')
        && preg_match('#<a class="bu-kind is-on" href="[^"]*mode=pdf#', $p) === 1);
    foreach (['ai_key_gemini' => Ai::encrypt('test-key-gemini'), 'aifix_enabled' => '1', 'aifix_provider' => 'gemini', 'aifix_model' => 'gemini-3.8-flash'] as $k => $v) {
        set_setting($k, $v);
    }
    $r = http($jar, 'qbank/bulk_upload.php?mode=pdf');
    $p = $r['body'];
    check('PDF: on, the reader in the same steps', $r['code'] === 200 && clean($p) && str_contains($p, 'id="pdf-import" class="bu-form"')
        && str_contains($p, '<span class="bu-step">2</span> The PDF and its pages') && str_contains($p, '<span class="bu-step">3</span> Before saving'));
    $pf = input_tag($p, 'pdf-file');
    check('the PDF box is the reader\'s input, posting nothing, with no size limit', str_contains($pf, 'accept=".pdf,application/pdf"') && !str_contains($pf, ' name=')
        && str_contains(drop_tag($p, 'pdf-file'), 'data-max="0"'), $pf);
    $ids = ['pdf-chap', 'pdf-diff', 'pdf-tol', 'pdf-ai', 'pdf-hidden', 'pdf-pages', 'pdf-summary', 'pdf-grid', 'pdf-start', 'pdf-cancel', 'pdf-progress'];
    $missing = array_filter($ids, static fn($i) => !str_contains($p, 'id="' . $i . '"'));
    check('every part the PDF script finds is there', $missing === [] && str_contains($p, 'data-pdf-all="1"') && str_contains($p, 'id="pdf-ai" checked'), implode(',', $missing));
    check('the drop script comes after the PDF script', ($a = strpos($p, 'assets/js/pdf_import.js')) !== false && ($b = strpos($p, 'assets/js/dropzone.js')) !== false && $a < $b);
    check('no form is posted from the PDF tab', !str_contains($p, 'id="bu-form"') && !str_contains($p, 'enctype="multipart/form-data"'));
    check('tips for the PDF', str_contains($p, '<h2>What the PDF needs</h2>') && str_contains($p, 'never given a key'));

    // The upload itself is unchanged: two files reach the preview, one alone is refused.
    $h = http($jar, 'qbank/bulk_upload.php')['body'];
    $r = http($jar, 'qbank/bulk_upload.php', ['_csrf' => csrf($h), 'mode' => 'word', 'chapter_id' => $chapterId, 'difficulty' => 'medium',
        'paper' => new CURLFile(__DIR__ . '/fixtures/paper.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'paper.docx')], true);
    check('a paper with no key is refused, back to the form', str_contains($r['loc'], 'bulk_upload.php') && !str_contains($r['loc'], 'bulk_preview'), $r['loc']);
    check('and the reason is shown', str_contains(http($jar, 'qbank/bulk_upload.php')['body'], 'Upload both the question paper and the answer key.'));
    $h = http($jar, 'qbank/bulk_upload.php')['body'];
    $r = http($jar, 'qbank/bulk_upload.php', ['_csrf' => csrf($h), 'mode' => 'word', 'chapter_id' => $chapterId, 'difficulty' => 'medium', 'numerical_tolerance' => '0.01',
        'paper' => new CURLFile(__DIR__ . '/fixtures/paper.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'paper.docx'),
        'key' => new CURLFile(__DIR__ . '/fixtures/key.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'key.docx')], true);
    check('a paper and its key reach the preview, as before', str_contains($r['loc'], 'bulk_preview.php'), $r['loc']);
    $pv = http($jar, 'qbank/bulk_preview.php');
    check('the preview opens with the questions read', $pv['code'] === 200 && clean($pv['body']) && (int)Db::value('SELECT parsed_count FROM import_batches WHERE chapter_id = ? ORDER BY id DESC LIMIT 1', [$chapterId]) > 0);
    http($jar, 'qbank/bulk_upload_cancel.php', ['_csrf' => csrf($pv['body'])]);
    check('cancelled: nothing went into the bank', (int)Db::value('SELECT COUNT(*) FROM questions WHERE chapter_id = ?', [$chapterId]) === 0);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM import_batches WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    Db::run('DELETE FROM staff_logins WHERE admin_user_id = ? OR username_tried = ?', [$staffId, "zz_bu_$tag"]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$staffId]);
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_bu_$tag"]);
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s) {
        Db::insert('app_settings', $s);
    }
    @unlink($jar);
    echo "\ncleaned up\n";
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
