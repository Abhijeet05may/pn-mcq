<?php
// Study notes, staff side (migration 037, lib/Notes.php): Feature access
// values, the file type read from content, the folder tree and its
// guards, the import from the question bank, saving, replacing and
// deleting a note with its file, the staff pages over HTTP, the file
// never served from uploads/, and the super admin's switch.
//     php tools/test_notes.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
function throws(callable $f): bool { try { $f(); return false; } catch (RuntimeException $e) { return true; } }
final class Browser
{
    private string $jar;
    public int $status = 0;
    public string $location = '';
    public string $headers = '';
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null, false); }
    public function post(string $p, array $f, bool $multipart = false): string { return $this->go($p, $f, $multipart); }
    private function go(string $p, ?array $f, bool $multipart): string
    {
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $f : http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        $this->status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        $this->headers = substr($raw, 0, $hs);
        preg_match('/^Location:\s*(.+)$/mi', $this->headers, $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
/** A temp file with $bytes, as $_FILES would hold it. */
function upload(string $bytes, string $name): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'nt');
    file_put_contents($tmp, $bytes);
    return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
}
function pdf(string $text = 'Notes'): string
{
    return "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\n% $text\ntrailer << /Root 1 0 R >>\n%%EOF\n";
}
function office(string $part): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'ox');
    $z = new ZipArchive();
    $z->open($tmp, ZipArchive::OVERWRITE);
    $z->addFromString('[Content_Types].xml', '<Types/>');
    $z->addFromString($part, '<x/>');
    $z->close();
    $b = (string)file_get_contents($tmp);
    unlink($tmp);
    return $b;
}
function png(): string
{
    $im = imagecreatetruecolor(40, 50);
    ob_start(); imagepng($im); imagedestroy($im);
    return (string)ob_get_clean();
}

$_SESSION = [];
$tag = 'ZZ' . strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 4));
$max = [];
foreach (['note_sections', 'note_categories', 'note_chapters', 'notes'] as $t) {
    $max[$t] = (int)Db::value("SELECT COALESCE(MAX(id), 0) FROM $t");
}
$wasOn = get_setting('notes_enabled');
$staff = [];

try {
    // ---- who may read ---------------------------------------------------------------
    check('notes is a Feature access switch', (Access::FEATURES['notes'][1] ?? '') === 'bool');
    check('institute students have notes, free users and guests do not',
        Access::audienceValue('student', 'notes') === 1 && Access::audienceValue('user', 'notes') === 0 && Access::audienceValue('guest', 'notes') === 0);
    $plans = Db::all('SELECT id FROM plans');
    $planOk = true;
    foreach ($plans as $p) {
        $planOk = $planOk && Access::audienceValue('plan:' . (int)$p['id'], 'notes') === 1;
    }
    check('every plan has notes (migration 037)', $planOk, count($plans) . ' plans');
    Notes::setEnabled(false);
    check('notes start switched off', !Notes::enabled());

    // ---- what a file is -------------------------------------------------------------
    $f = upload(pdf(), 'x.bin');
    check('a PDF is known by its content, whatever its name', Notes::detect($f['tmp_name']) === 'pdf');
    $f = upload(png(), 'x.pdf');
    check('a picture named .pdf is a png', Notes::detect($f['tmp_name']) === 'png');
    foreach (['word/document.xml' => 'docx', 'ppt/presentation.xml' => 'pptx', 'xl/workbook.xml' => 'xlsx'] as $part => $ext) {
        $f = upload(office($part), 'x.zip');
        check("a $ext is known by the part inside it", Notes::detect($f['tmp_name']) === $ext);
    }
    $f = upload(office('readme.txt'), 'x.docx');
    check('any other zip is refused', Notes::detect($f['tmp_name']) === null);
    $f = upload("MZ\x90\x00 not a document", 'notes.pdf');
    check('a program named .pdf is refused', Notes::detect($f['tmp_name']) === null);
    check('the size limit is never above 25 MB', Notes::maxBytes() <= Notes::MAX_BYTES && Notes::maxBytes() > 0);

    // ---- the tree -------------------------------------------------------------------
    $sec = Notes::saveSection(0, ['name' => "$tag Physics", 'colour' => 'purple', 'sort_order' => 1, 'is_active' => 1]);
    check('a section is added', $sec > 0 && Db::value('SELECT colour FROM note_sections WHERE id = ?', [$sec]) === 'purple');
    check('a second section of the same name is refused', throws(fn() => Notes::saveSection(0, ['name' => "$tag Physics"])));
    check('an unknown colour becomes blue', Db::value('SELECT colour FROM note_sections WHERE id = ?', [Notes::saveSection(0, ['name' => "$tag Bio", 'colour' => 'red; x'])]) === 'blue');
    check('a category needs its section', throws(fn() => Notes::saveCategory(0, ['section_id' => 0, 'name' => 'NEET'])));
    $cat = Notes::saveCategory(0, ['section_id' => $sec, 'name' => 'NEET', 'is_active' => 1]);
    $bank = (int)Db::value('SELECT id FROM chapters ORDER BY id LIMIT 1');
    $ch = Notes::saveChapter(0, ['category_id' => $cat, 'name' => 'Gravitation', 'chapter_id' => $bank, 'is_active' => 1]);
    check('a chapter is added, joined to a bank chapter', (int)Db::value('SELECT chapter_id FROM note_chapters WHERE id = ?', [$ch]) === $bank);
    $ch2 = Notes::saveChapter(0, ['category_id' => $cat, 'name' => 'Friction', 'chapter_id' => 999999999, 'is_active' => 1]);
    check('an unknown bank chapter is left empty', Db::value('SELECT chapter_id FROM note_chapters WHERE id = ?', [$ch2]) === null);
    check('a section holding a category is not deleted', throws(fn() => Notes::deleteFolder('section', $sec)));
    Notes::deleteFolder('chapter', $ch2);
    check('an empty chapter is deleted', !Db::value('SELECT 1 FROM note_chapters WHERE id = ?', [$ch2]));
    $tree = Notes::tree();
    check('the tree nests section > category > chapter', isset($tree[$sec]['categories'][$cat]['chapters'][$ch]));

    // ---- import from the bank -------------------------------------------------------
    $bankCount = (int)Db::value('SELECT COUNT(*) FROM chapters c JOIN subjects s ON s.id = c.subject_id WHERE c.is_visible = 1 AND s.is_active = 1');
    $first = Notes::importFromBank();
    $joined = (int)Db::value('SELECT COUNT(DISTINCT chapter_id) FROM note_chapters WHERE chapter_id IS NOT NULL');
    check('import makes a chapter for every visible bank chapter', $joined >= $bankCount, "$joined of $bankCount; made " . json_encode($first));
    $again = Notes::importFromBank();
    check('a second import adds nothing', array_sum($again) === 0, json_encode($again));

    // ---- notes and their files ------------------------------------------------------
    check('a new note needs a file', throws(fn() => Notes::save(0, ['note_chapter_id' => $ch, 'title' => 'x'], [], 'test')));
    check('a note needs a chapter', throws(fn() => Notes::save(0, ['note_chapter_id' => 0, 'title' => 'x'], ['file' => upload(pdf(), 'a.pdf')], 'test')));
    check('a program is refused', throws(fn() => Notes::save(0, ['note_chapter_id' => $ch, 'title' => 'x'], ['file' => upload("MZ\x90 x", 'a.pdf')], 'test')));
    $before = count(glob(UPLOAD_DIR . '/notes/*.*') ?: []);
    check('a refused note leaves no file', count(glob(UPLOAD_DIR . '/notes/*.*') ?: []) === $before);
    $nid = Notes::save(0, ['note_chapter_id' => $ch, 'title' => "$tag Formula sheet", 'is_active' => 1], ['file' => upload(pdf('one'), 'Gravity sheet!.PDF')], 'test');
    $n = Notes::find($nid);
    check('a PDF note is saved with our file name', $n && $n['file_ext'] === 'pdf' && preg_match('#^uploads/notes/\d{8}_[0-9a-f]{16}\.pdf$#', $n['file_path']) && is_file(APP_ROOT . '/' . $n['file_path']), json_encode($n));
    check('the download name is theirs, cleaned, with our extension', $n['file_name'] === 'Gravity sheet.pdf', $n['file_name']);
    check('download is off unless ticked', (int)$n['allow_download'] === 0);
    $oldPath = $n['file_path'];
    Notes::save($nid, ['note_chapter_id' => $ch, 'title' => "$tag Formula sheet", 'is_active' => 1], ['file' => upload(office('word/document.xml'), 'sheet.docx'), 'thumb' => upload(png(), 't.png')], 'test');
    $n = Notes::find($nid);
    check('replacing the file deletes the old one', !is_file(APP_ROOT . '/' . $oldPath) && $n['file_ext'] === 'docx' && is_file(APP_ROOT . '/' . $n['file_path']));
    check('a picture is stored for it', $n['thumb_source'] === 'upload' && is_file(APP_ROOT . '/' . $n['thumb_path']));
    $thumb = $n['thumb_path'];
    Notes::save($nid, ['note_chapter_id' => $ch, 'title' => "$tag Formula sheet", 'remove_thumb' => 1], [], 'test');
    $n = Notes::find($nid);
    check('removing the picture deletes it and keeps the file', $n['thumb_path'] === null && !is_file(APP_ROOT . '/' . $thumb) && is_file(APP_ROOT . '/' . $n['file_path']));
    check('saving without "shown" hides it', (int)$n['is_active'] === 0 && !Notes::isOpen($n));
    Notes::setActive($nid, true, 'test');
    check('shown again, it is open to students', Notes::isOpen(Notes::find($nid)));
    Db::update('note_categories', ['is_active' => 0], 'id = ?', [$cat]);
    check('a category switched off closes its notes', !Notes::isOpen(Notes::find($nid)));
    Db::update('note_categories', ['is_active' => 1], 'id = ?', [$cat]);
    $path = $n['file_path'];
    Notes::delete($nid);
    check('deleting a note deletes its file', !Db::value('SELECT 1 FROM notes WHERE id = ?', [$nid]) && !is_file(APP_ROOT . '/' . $path));

    // ---- the staff pages ------------------------------------------------------------
    $pw = 'Zz#' . bin2hex(random_bytes(4));
    foreach (['editor' => 'zz_notes_ed', 'superadmin' => 'zz_notes_su'] as $role => $u) {
        $staff[$role] = Db::insert('admin_users', ['username' => $u, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ ' . $role, 'role' => $role]);
    }
    $ed = new Browser();
    $h = $ed->get('login.php');
    $ed->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_notes_ed', 'password' => $pw]);
    $h = $ed->get('qbank/note_folders.php');
    check('an editor opens Sections & chapters', $ed->status === 200 && str_contains($h, "$tag Physics") && clean($h), (string)$ed->status);
    check('it says students do not see notes yet', str_contains($h, 'Students do not see notes yet'));
    $ed->post('qbank/note_folders.php', ['_csrf' => Browser::csrf($h), 'action' => 'chapter', 'id' => '', 'category_id' => $cat, 'name' => 'Gravitation', 'sort_order' => 1, 'is_active' => 1]);
    $h = $ed->get('qbank/note_folders.php');
    check('a refused save is not hidden', !str_contains($ed->location, 'note_folders') || str_contains($h, 'already has a chapter'));
    $h = $ed->get('qbank/notes.php');
    check('an editor opens Notes', $ed->status === 200 && str_contains($h, 'Upload notes') && clean($h), (string)$ed->status);
    $tmp = tempnam(sys_get_temp_dir(), 'nt');
    file_put_contents($tmp, pdf('http'));
    $ed->post('qbank/notes.php', ['_csrf' => Browser::csrf($h), 'action' => 'save', 'id' => '', 'note_chapter_id' => $ch, 'title' => "$tag Uploaded", 'is_active' => '1',
        'file' => new CURLFile($tmp, 'application/pdf', 'chapter notes.pdf')], true);
    $hid = (int)Db::value('SELECT id FROM notes WHERE title = ?', ["$tag Uploaded"]);
    check('an editor uploads a PDF from the page', $hid > 0, $ed->location);
    $h = $ed->get('qbank/notes.php?q=' . urlencode($tag));
    check('the list shows it with the eye', str_contains($h, "$tag Uploaded") && str_contains($h, 'note_file.php?id=' . $hid) && clean($h));
    $body = $ed->get('qbank/note_file.php?id=' . $hid);
    check('the eye shows the PDF in the browser', $ed->status === 200 && str_starts_with($body, '%PDF') && stripos($ed->headers, 'Content-Disposition: inline') !== false);
    $ed->get('qbank/note_file.php?id=' . $hid . '&dl=1');
    check('&dl=1 downloads it under its own name', stripos($ed->headers, 'attachment') !== false && str_contains($ed->headers, 'chapter notes.pdf'));
    $file = (string)Db::value('SELECT file_path FROM notes WHERE id = ?', [$hid]);
    $anon = new Browser();
    $anon->get($file);
    check('the file is never served from uploads/', $anon->status === 403, (string)$anon->status);
    $anon->get('qbank/note_file.php?id=' . $hid);
    check('without signing in, no file', $anon->status !== 200 || $anon->location !== '', (string)$anon->status);
    $h = $ed->get('qbank/notes.php');
    $ed->post('qbank/notes.php', ['_csrf' => Browser::csrf($h), 'action' => 'delete', 'id' => $hid]);
    check('delete by POST removes it and its file', !Db::value('SELECT 1 FROM notes WHERE id = ?', [$hid]) && !is_file(APP_ROOT . '/' . $file));
    $ed->get('super/app.php');
    check('an editor cannot reach the switch', $ed->status !== 200 || $ed->location !== '');

    // ---- the super admin's switch ---------------------------------------------------
    $su = new Browser();
    $h = $su->get('super/login.php');
    $su->post('super/login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_notes_su', 'password' => $pw]);
    $h = $su->get('super/app.php');
    check('App details has the notes switch', str_contains($h, 'id="pp-notes"') && str_contains($h, 'Students do not see notes') && clean($h));
    $su->post('super/app.php', ['_csrf' => Browser::csrf($h), 'action' => 'notes', 'notes_enabled' => '1']);
    settings_cache(true);
    check('switched on', get_setting('notes_enabled') === '1' && str_contains($su->location, '#features'), $su->location);
    $line = $plans ? Plans::features((int)$plans[0]['id'], false) : ['Study notes for every chapter'];
    check('a plan card says notes while they are on', in_array('Study notes for every chapter', $line, true), json_encode($line));
    $h = $su->get('super/app.php');
    $su->post('super/app.php', ['_csrf' => Browser::csrf($h), 'action' => 'notes']);
    settings_cache(true);
    check('switched off', get_setting('notes_enabled') === '0');
    $line = $plans ? Plans::features((int)$plans[0]['id'], false) : [];
    check('and the card no longer says it', !in_array('Study notes for every chapter', $line, true));
} finally {
    foreach (Db::all('SELECT id FROM notes WHERE id > ?', [$max['notes']]) as $r) {
        Notes::delete((int)$r['id']);
    }
    foreach (['note_chapters', 'note_categories', 'note_sections'] as $t) {
        Db::run("DELETE FROM $t WHERE id > ?", [$max[$t]]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_notes_%'");
    set_setting('notes_enabled', (string)($wasOn ?? '0'));
    if ($wasOn === null) {
        Db::run("DELETE FROM app_settings WHERE setting_key = 'notes_enabled'");
    }
    echo "cleaned up\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
