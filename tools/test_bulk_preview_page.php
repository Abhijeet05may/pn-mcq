<?php
// The import preview (1.101.0): a summary band, one sticky bar with the tabs
// and "Save N questions", and a card per question with its status, a Skip
// switch, the letters that mark the answer and compact figure boxes. Every
// field keeps its name, so bulk_commit.php reads the page as before.
// Uploads the Word fixtures, reads the preview, then cancels. Cleans up.
//     php tools/test_bulk_preview_page.php
require __DIR__ . '/../config/config.php';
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
/** Each card's own markup, in page order. */
function cards(string $html): array
{
    $parts = preg_split('/(?=<article class="panel bp-card js-preview-q)/', $html);
    array_shift($parts);
    return array_map(static fn(string $p): string => substr($p, 0, (int)strpos($p, '</article>')), $parts);
}

// --- the stylesheet keeps to the tokens ---------------------------------
$css = (string)file_get_contents(APP_ROOT . '/assets/css/admin.css');
$at = strpos($css, '/* -- bulk preview');
$bpCss = $at === false ? '' : substr($css, $at);
check('the preview has its own styles', $bpCss !== '' && str_contains($bpCss, '.bp-sticky') && str_contains($bpCss, '.bp-foot'));
check('the styles use tokens, no colour written in', $bpCss !== '' && !preg_match('/#[0-9a-f]{3,8}\b|rgba?\(|hsla?\(/i', $bpCss));
$page = (string)file_get_contents(APP_ROOT . '/qbank/bulk_preview.php');
check('no style block or inline colour left in the page', !str_contains($page, '<style') && !preg_match('/style="[^"]*(color|background|border)/', $page));
$help = Help::forPage('qbank/bulk_preview.php');
$helpText = $help ? json_encode($help) : '';
check('the help says Save, Skip, Next to check and the letters', $helpText !== '' && !str_contains($helpText, 'commit') && str_contains($helpText, 'Save N questions')
    && str_contains($helpText, 'Next to check') && str_contains($helpText, 'letter of an option') && str_contains($helpText, 'Cancel import'));

$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => 'ZZ preview page test', 'category' => $cat, 'is_visible' => 0]);
$tag = bin2hex(random_bytes(3));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staffId = Db::insert('admin_users', ['username' => "zz_bp_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
$jar = tempnam(sys_get_temp_dir(), 'j');
$stage = null;

try {
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_bp_$tag", 'password' => $pw]);
    $h = http($jar, 'qbank/bulk_upload.php')['body'];
    $r = http($jar, 'qbank/bulk_upload.php', [
        '_csrf' => csrf($h), 'chapter_id' => $chapterId, 'difficulty' => 'easy', 'numerical_tolerance' => '0.01',
        'paper' => new CURLFile(__DIR__ . '/fixtures/paper.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'paper.docx'),
        'key' => new CURLFile(__DIR__ . '/fixtures/key.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'key.docx'),
    ], true);
    check('upload goes to the preview', str_contains($r['loc'], 'bulk_preview.php'), $r['loc']);

    $p = http($jar, 'qbank/bulk_preview.php');
    $html = $p['body'];
    if (preg_match('#uploads/temp/([a-f0-9]{16})/#', $html, $m)) $stage = $m[1];
    check('the preview opens clean', $p['code'] === 200 && clean($html));
    $cards = cards($html);
    $n = count($cards);
    $bad = count(array_filter($cards, static fn(string $c): bool => str_contains(substr($c, 0, 80), 'is-problem')));
    check('a card for every question read', $n > 0 && $n === (int)Db::value('SELECT parsed_count FROM import_batches WHERE chapter_id = ? ORDER BY id DESC LIMIT 1', [$chapterId]), "$n cards");

    // The band.
    check('the band names the chapter and both files', str_contains($html, 'Going into') && str_contains($html, 'ZZ preview page test')
        && str_contains($html, '>paper.docx<') && str_contains($html, '+ key.docx<') && str_contains($html, '>Word</span>'));
    check('ready and needs a look add up to the cards', str_contains($html, '<strong class="bp-ok">' . ($n - $bad) . '</strong> ready to save')
        && preg_match('#<strong class="(bp-bad)?">' . $bad . '</strong> needs? a look#', $html) && str_contains($html, 'of ' . $n . ' read from the file'), "$n / $bad");
    check('the bar under the numbers says the same', str_contains($html, 'aria-label="' . ($n - $bad) . ' of ' . $n . ' ready to save"'));
    check('six figures, the first "Read from the file"', substr_count($html, '<div class="bp-tile') === 6 && str_contains($html, '<dt>Read from the file</dt><dd>' . $n . '</dd>'));
    check('the kinds of question as chips', substr_count($html, '<span class="bp-type') === 4 && str_contains($html, 'Single <b>'));
    check('the figure hint is said once in the band', str_contains($html, '<p class="bp-head-note">' . e('Figures drawn inside Word have no image file and cannot be extracted. Attach a PNG here.') . '</p>'));
    check('Cancel import sits in the band and asks first', (bool)preg_match('#<form action="bulk_upload_cancel.php" method="post" class="bp-cancel" onsubmit="return confirm\(#', $html)
        && str_contains($html, '>Cancel import</button>'));
    check('the old words are gone', !str_contains($html, 'Commit to Database') && !str_contains($html, 'Skip this question')
        && !str_contains($html, 'Detected type mix') && !str_contains($html, '>Parsed<') && !str_contains($html, 'Cancel Import'));

    // The bar.
    check('seven tabs, "All" open', substr_count($html, 'class="bp-tab js-preview-tab') === 7
        && str_contains($html, 'data-filter="all" class="bp-tab js-preview-tab is-on"') && substr_count($html, ' is-on"') === 1);
    check('a tab with nothing in it is muted', str_contains($html, 'data-filter="duplicates" class="bp-tab js-preview-tab is-zero"'));
    check('tabs still read "Label (N)"', str_contains($html, '>All (' . $n . ')</a>') && str_contains($html, '>Needs a look (' . $bad . ')</a>'));
    check('Save N questions, twice, both for the form', substr_count($html, 'type="submit" form="bulk-form"') === 2
        && substr_count($html, '>Save ' . $n . ' question' . ($n === 1 ? '' : 's') . '</button>') === 2 && substr_count($html, 'js-save">') === 2);
    check('Next to check shows only when something needs a look', str_contains($html, 'id="bp-next"' . ($bad ? '' : ' hidden')));
    check('More holds Skip all shown and Un-skip all shown', (bool)preg_match('#<details class="bp-more">.*id="skip-shown".*id="unskip-shown".*</details>#s', $html));
    check('the AI check is in More when the fixer is on', !str_contains($html, 'id="aifix-batch"')
        || (bool)preg_match('#<div class="bp-menu">(?:(?!</div>).)*id="aifix-batch"#s', $html));
    check('the phone save bar is there', str_contains($html, '<div class="bp-foot">') && str_contains($html, 'id="bp-foot-skip"'));
    check('the bar sits outside the form, the form keeps its parts', strpos($html, 'id="bp-sticky"') < strpos($html, 'id="bulk-form"')
        && str_contains($html, 'id="edits-json"') && str_contains($html, 'id="file-count"') && str_contains($html, 'id="skip-count"'));
    check('form_complete is still the last field', (bool)preg_match('#name="form_complete" value="1">\s*</form>#', $html));

    // Each card.
    $ok = ['head' => true, 'skip' => true, 'type' => true, 'level' => true, 'infig' => true, 'q' => true, 's' => true, 'figs' => true, 'keys' => true, 'opts' => true, 'num' => true, 'sol' => true];
    foreach ($cards as $i => $c) {
        $ok['head'] = $ok['head'] && str_contains($c, 'id="bp-q-' . $i . '"') && preg_match('#data-title="Question \#\d+"#', $c)
            && preg_match('#<span class="bp-status is-(ok|bad)" data-text="(Ready|Needs a look)">#', $c);
        $ok['skip'] = $ok['skip'] && preg_match('#<label class="bp-skip"[^>]*>\s*<input type="checkbox" name="questions\[' . $i . '\]\[skip\]" value="1">#', $c);
        $ok['type'] = $ok['type'] && str_contains($c, 'name="questions[' . $i . '][question_type]" id="bp-type-' . $i . '" class="form-control type-selector" data-idx="' . $i . '"');
        $ok['level'] = $ok['level'] && str_contains($c, 'name="questions[' . $i . '][difficulty]"');
        $ok['infig'] = $ok['infig'] && substr_count($c, 'name="questions[' . $i . '][options_in_figure]"') === 2;
        $ok['q'] = $ok['q'] && preg_match('#<textarea name="questions\[' . $i . '\]\[question\]"[^>]*class="form-control katex-editor rich-editor"[^>]*data-target="import">#', $c);
        $ok['s'] = $ok['s'] && str_contains($c, 'name="questions[' . $i . '][solution]"');
        $ok['figs'] = $ok['figs'] && substr_count($c, 'class="file-replacer visually-hidden"') === 2 && substr_count($c, 'figure-remover"') === 2
            && str_contains($c, 'data-type="image" data-what="question"') && str_contains($c, 'data-type="solution_image" data-what="solution"');
        $rows = substr_count($c, '<div class="bp-opt">');
        $ok['keys'] = $ok['keys'] && $rows >= 4 && preg_match_all('#<label class="bp-key"[^>]*>\s*<input type="checkbox" name="questions\[' . $i . '\]\[correct_options\]\[\]" value="\d"\s+(checked\s+)?class="correct-tick visually-hidden" data-idx="' . $i . '">\s*<span>[a-f]</span>#', $c) === $rows;
        $ok['opts'] = $ok['opts'] && substr_count($c, 'class="opt-file visually-hidden"') === $rows && substr_count($c, 'class="form-control katex-editor opt-text"') === $rows;
        $ok['num'] = $ok['num'] && str_contains($c, 'id="num-sec-' . $i . '"') && str_contains($c, 'id="opt-sec-' . $i . '"')
            && str_contains($c, 'name="questions[' . $i . '][numerical_answer]"') && str_contains($c, 'name="questions[' . $i . '][numerical_tolerance]"');
        // Open when there is a solution, folded when there is none.
        $hasSol = preg_match('#name="questions\[' . $i . '\]\[solution\]"[^>]*>(.*?)</textarea>#s', $c, $sm) && trim(html_entity_decode($sm[1])) !== '';
        $ok['sol'] = $ok['sol'] && (!$hasSol || str_contains($c, '<details class="bp-sol" open>'));
    }
    foreach ([
        'head' => 'each card has its number, title for the AI and a status chip',
        'skip' => 'each card has a Skip switch with the old field name',
        'type' => 'each card keeps its type box for the script',
        'level' => 'each card keeps its level box',
        'infig' => 'each card sends 0 or 1 for "Choices inside the figure"',
        'q' => 'each question box keeps the editor and the import target',
        's' => 'each card keeps its solution box',
        'figs' => 'each card has a figure box for the question and the solution',
        'keys' => 'each option has a letter that marks it as the answer',
        'opts' => 'each option keeps its text box and its picture input',
        'num' => 'each card keeps the numerical answer and tolerance',
        'sol' => 'a solution with something in it is shown open',
    ] as $k => $label) {
        check($label, (bool)$ok[$k]);
    }
    check('an answer from the key is marked', str_contains($html, 'checked class="correct-tick visually-hidden"'));

    // Labels point at boxes, ids are not repeated.
    preg_match_all('/\bid="([^"]+)"/', $html, $ids);
    $dupes = array_keys(array_filter(array_count_values($ids[1]), static fn(int $k): bool => $k > 1));
    check('no id is used twice', $dupes === [], implode(', ', array_slice($dupes, 0, 5)));
    preg_match_all('/<label[^>]*\bfor="([^"]+)"/', $html, $fors);
    $lost = array_diff(array_unique($fors[1]), $ids[1]);
    check('every label names a box that is there', $fors[1] !== [] && $lost === [], implode(', ', $lost));
    // qbank.js finds a box's preview by its id with "f-" made "preview-",
    // and falls back to the next element only when no such id exists: a box
    // id without "f-" names the box itself and its preview stays empty.
    preg_match_all('/<textarea[^>]*\bid="([^"]+)"[^>]*class="[^"]*katex-editor/', $html, $eds);
    $blind = array_filter($eds[1], static function (string $id) use ($html): bool {
        $pid = preg_replace('/f-/', 'preview-', $id, 1);
        return $pid === $id || !preg_match('/<div class="katex-preview[^"]*" id="' . preg_quote($pid, '/') . '"/', $html);
    });
    check('every maths box finds its own preview', count($eds[1]) >= $n * 6 && $blind === [], implode(', ', array_slice($blind, 0, 5)));

    // A tab from the address: the cards it does not list arrive hidden.
    $f = http($jar, 'qbank/bulk_preview.php?filter=needs_look')['body'];
    $fc = cards($f);
    $wrong = array_filter($fc, static fn(string $c): bool => str_contains(substr($c, 0, 80), 'is-problem') === (bool)preg_match('#data-duplicate="\d"\s+hidden>#', $c));
    check('"Needs a look" from the address shows only those', count($fc) === $n && $wrong === [] && str_contains($f, 'data-filter="needs_look" class="bp-tab js-preview-tab is-on'));

    // Cancel: the import is gone.
    http($jar, 'qbank/bulk_upload_cancel.php', ['_csrf' => csrf($html)]);
    $after = http($jar, 'qbank/bulk_preview.php');
    check('after Cancel import the preview has nothing to show', str_contains($after['loc'], 'bulk_upload.php'), $after['loc']);
    check('and nothing reached the bank', (int)Db::value('SELECT COUNT(*) FROM questions WHERE chapter_id = ?', [$chapterId]) === 0);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($stage !== null) ImageExtractor::discard($stage);
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM import_batches WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    Db::run('DELETE FROM staff_logins WHERE admin_user_id = ? OR username_tried = ?', [$staffId, "zz_bp_$tag"]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$staffId]);
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_bp_$tag"]);
    @unlink($jar);
    echo "\ncleaned up\n";
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
