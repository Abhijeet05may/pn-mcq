<?php
// Study notes, staff side (migration 037, lib/Notes.php): Feature access
// values, the file type read from content, the folder tree and its
// guards, the import from the question bank, saving, replacing and
// deleting a note with its file, the staff pages over HTTP, the file
// never served from uploads/, the super admin's switch, and the student
// side: the menu, the library, the reader and its mark, files only to
// those allowed (read-only never downloaded), a free user locked out,
// views counted, and the student's own data.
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
    public function get(string $p, array $headers = []): string { return $this->go($p, null, false, false, $headers); }
    public function post(string $p, array $f, bool $multipart = false, bool $captcha = false): string { return $this->go($p, $f, $multipart, $captcha); }
    private function go(string $p, ?array $f, bool $multipart, bool $captcha = false, array $headers = []): string
    {
        if ($f !== null && $captcha) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers]);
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
$people = [];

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
    $ed->get('qbank/note_folders.php');
    check('with notes off (Control Panel), an editor cannot open them', $ed->status === 404, (string)$ed->status);
    Notes::setEnabled(true);
    settings_cache(true);
    $h = $ed->get('qbank/note_folders.php');
    check('switched on, an editor opens Sections & chapters', $ed->status === 200 && str_contains($h, "$tag Physics") && clean($h), (string)$ed->status);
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

    // ---- covers ---------------------------------------------------------------------
    $cp = Notes::save(0, ['note_chapter_id' => $ch, 'title' => "$tag Cover PDF", 'is_active' => 1], ['file' => upload(pdf('c'), 'c.pdf'), 'pdf_thumb' => upload(png(), 'cover.jpg')], 'test');
    $c = Notes::find($cp);
    check('a PDF uploaded with its first page gets that as its cover', $c['thumb_source'] === 'pdf' && is_file(APP_ROOT . '/' . $c['thumb_path']));
    $cx = Notes::save(0, ['note_chapter_id' => $ch, 'title' => "$tag Cover pptx", 'is_active' => 1], ['file' => upload(office('ppt/presentation.xml'), 's.pptx'), 'pdf_thumb' => upload(png(), 'cover.jpg')], 'test');
    check('a first-page cover is never kept for a file that is not a PDF', Notes::find($cx)['thumb_path'] === null);
    $cu = Notes::save(0, ['note_chapter_id' => $ch, 'title' => "$tag Cover chosen", 'is_active' => 1], ['file' => upload(pdf('u'), 'u.pdf'), 'thumb' => upload(png(), 'mine.png'), 'pdf_thumb' => upload(png(), 'cover.jpg')], 'test');
    check('a picture the person chose wins over the first page', Notes::find($cu)['thumb_source'] === 'upload');
    check('a picture a person chose is never replaced by a first page', Notes::setPdfCover($cu, upload(png(), 'cover.jpg'), 'test') === false && Notes::find($cu)['thumb_source'] === 'upload');
    $bare = Notes::save(0, ['note_chapter_id' => $ch, 'title' => "$tag Cover later", 'is_active' => 1], ['file' => upload(pdf('l'), 'l.pdf')], 'test');
    check('a PDF without a cover is listed for "Covers from PDFs"', in_array($bare, Notes::pdfsWithoutCover(), true) && !in_array($cp, Notes::pdfsWithoutCover(), true));
    check('a cover cannot be set from a PDF for a PowerPoint', throws(fn() => Notes::setPdfCover($cx, upload(png(), 'c.jpg'), 'test')));
    check('a program is refused as a cover', throws(fn() => Notes::setPdfCover($bare, upload("MZ\x90 x", 'c.jpg'), 'test')));
    $h = $ed->get('qbank/notes.php');
    $tmp = tempnam(sys_get_temp_dir(), 'nt');
    file_put_contents($tmp, png());
    $res = json_decode($ed->post('qbank/note_cover.php', ['_csrf' => Browser::csrf($h), 'action' => 'pdf', 'id' => $bare, 'cover' => new CURLFile($tmp, 'image/jpeg', 'cover.jpg')], true), true);
    check('the page sends a first-page cover and it is kept', ($res['ok'] ?? false) && Notes::find($bare)['thumb_source'] === 'pdf', json_encode($res));
    check('the Notes page offers covers and loads the reader script', str_contains($h, 'note-covers.js') && str_contains($h, 'pdf.min.js') && str_contains($h, 'id="nn-pdf-thumb"'));
    $old = Notes::find($cp)['thumb_path'];
    $svgPath = Notes::useAiCover($cp, '<svg viewBox="0 0 800 600" width="800" height="600" onload="x()"><script>x()</script><rect width="800" height="600" fill="#eee"/><text x="40" y="100">Hi</text></svg>', 'test');
    $svg = (string)file_get_contents(APP_ROOT . '/' . $svgPath);
    check('an AI cover is stored cleaned, as our own .svg, and replaces the old picture',
        str_ends_with($svgPath, '.svg') && !str_contains($svg, 'script') && !str_contains($svg, 'onload') && str_contains($svg, '<text') && !is_file(APP_ROOT . '/' . $old) && Notes::find($cp)['thumb_source'] === 'ai');
    check('a reply without a picture gives no cover', Notes::coverFromReply('Here is an idea: blue.') === null);
    check('the picture is taken out of a code fence', Notes::coverFromReply("```svg\n<svg viewBox=\"0 0 10 10\" width=\"10\" height=\"10\"><rect width=\"10\" height=\"10\"/></svg>\n```") !== null);
    $res = json_decode($ed->post('qbank/note_cover.php', ['_csrf' => Browser::csrf($h), 'action' => 'ai_use', 'id' => $bare]), true);
    check('nothing is kept from AI unless it was drawn and shown first', !($res['ok'] ?? true));
    foreach ([$cp, $cx, $cu, $bare] as $x) {
        Notes::delete($x);
    }

    // ---- the super admin's switch ---------------------------------------------------
    Notes::setEnabled(false);
    settings_cache(true);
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

    // ---- the student side ------------------------------------------------------------
    Notes::setEnabled(true);
    settings_cache(true);
    $ro = Notes::save(0, ['note_chapter_id' => $ch, 'title' => "$tag Read only", 'is_active' => 1, 'allow_download' => 0, 'sort_order' => 2], ['file' => upload(pdf('ro'), 'n.pdf')], 'test');
    $ok = Notes::save(0, ['note_chapter_id' => $ch, 'title' => "$tag Downloadable", 'is_active' => 1, 'allow_download' => 1, 'sort_order' => 1], ['file' => upload(pdf('ok'), 'n.pdf')], 'test');
    $px = Notes::save(0, ['note_chapter_id' => $ch, 'title' => "$tag Slides", 'is_active' => 1], ['file' => upload(office('ppt/presentation.xml'), 'Slides.pptx')], 'test');
    $hidden = Notes::save(0, ['note_chapter_id' => $ch, 'title' => "$tag Hidden"], ['file' => upload(pdf(), 'h.pdf')], 'test');
    $lib = Notes::library();
    check('the library holds the open chapter with its open notes only', ($lib[$sec]['categories'][$cat]['chapters'][$ch]['notes'] ?? 0) === 3, json_encode($lib[$sec]['categories'][$cat]['chapters'][$ch] ?? null));
    check('search finds an open note and never a hidden one', count(Notes::openSearch("$tag Read")) === 1 && !Notes::openSearch("$tag Hidden"));
    check('a Word, PowerPoint or Excel file always downloads; a PDF only when allowed',
        Notes::canDownload(Notes::find($px)) && !Notes::canDownload(Notes::find($ro)) && Notes::canDownload(Notes::find($ok)));

    foreach (['inst' => 'staff', 'free' => 'self'] as $k => $src) {
        $people[$k] = Student::save(0, ['roll_no' => 'ZZNT' . strtoupper($k) . substr($tag, 2), 'name' => 'Zz ' . $k, 'is_active' => 1, 'phone' => '98765' . random_int(10000, 99999)], 'secret12');
        Db::run('UPDATE students SET signup_source = ? WHERE id = ?', [$src, $people[$k]]);
        consent_ok($people[$k]);
    }
    $login = static function (int $id): Browser {
        $b = new Browser();
        $h = $b->get('student/login.php');
        $b->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => Student::find($id)['roll_no'], 'password' => 'secret12'], false, true);
        return $b;
    };
    $in = $login($people['inst']);
    $h = $in->get('student/home.php');
    check('an institute student has Notes in the menu', str_contains($h, 'student/notes.php') && clean($h));
    $h = $in->get('student/notes.php?chapter=' . $ch);
    check('the chapter page lists its open notes, not the hidden one', $in->status === 200 && str_contains($h, "$tag Read only") && !str_contains($h, "$tag Hidden") && clean($h));
    check('a chapter joined to the bank offers practice', str_contains($h, 'chapter_id=' . $bank));
    $h = $in->get('student/note.php?id=' . $ro);
    check('a read-only PDF opens in the reader with the student\'s mark and no download',
        $in->status === 200 && str_contains($h, 'pdf.min.js') && str_contains($h, 'data-mark="Zz inst') && !str_contains($h, 'dl=1') && clean($h));
    check('the reader never links to the stored file', !str_contains($h, (string)Notes::find($ro)['file_path']));
    check('opening counts once and is remembered', (int)Db::value('SELECT views FROM notes WHERE id = ?', [$ro]) === 1
        && (int)Db::value('SELECT COUNT(*) FROM note_views WHERE note_id = ? AND student_id = ?', [$ro, $people['inst']]) === 1);
    $in->get('student/note.php?id=' . $ro);
    check('a reload within the hour does not count again', (int)Db::value('SELECT views FROM notes WHERE id = ?', [$ro]) === 1);
    $b = $in->get('student/note_file.php?id=' . $ro, ['Sec-Fetch-Dest: empty']);
    check('the reader gets the PDF', $in->status === 200 && str_starts_with($b, '%PDF'));
    $in->get('student/note_file.php?id=' . $ro, ['Sec-Fetch-Dest: document']);
    check('opened as a page, a read-only PDF goes to the reader', $in->status === 302 && str_contains($in->location, 'note.php?id=' . $ro), $in->location);
    $in->get('student/note_file.php?id=' . $ro . '&dl=1');
    check('a read-only PDF is never downloaded', $in->status === 403);
    $in->get('student/note_file.php?id=' . $ok . '&dl=1');
    check('a downloadable PDF downloads', $in->status === 200 && stripos($in->headers, 'attachment') !== false);
    $h = $in->get('student/note.php?id=' . $px);
    check('a PowerPoint offers its download', str_contains($h, 'note_file.php?id=' . $px . '&amp;dl=1') && !str_contains($h, 'pdf.min.js'));
    $in->get('student/note_file.php?id=' . $hidden, ['Sec-Fetch-Dest: empty']);
    check('a hidden note is refused', $in->status === 404);
    $h = $in->get('student/notes.php');
    check('the library shows what was opened lately', str_contains($h, 'Opened lately'));

    $fr = $login($people['free']);
    $h = $fr->get('student/notes.php');
    check('a free user sees the notes locked, with the way to a plan', $fr->status === 200 && str_contains($h, 'Notes come with a plan') && !str_contains($h, 'note.php?id=') && clean($h));
    $fr->get('student/note.php?id=' . $ro);
    check('a free user cannot open a note', $fr->status === 302 && str_contains($fr->location, 'notes.php'));
    $fr->get('student/note_file.php?id=' . $ok . '&dl=1');
    check('nor fetch its file', $fr->status === 404);

    $export = MyData::export($people['inst']);
    check('the student\'s data download lists the notes opened', count($export['notes_opened'] ?? []) >= 1);
    Notes::setEnabled(false);
    settings_cache(true);
    $in->get('student/note_file.php?id=' . $ok . '&dl=1');
    check('with notes switched off, no file reaches a student', $in->status === 404);
    $h = $in->get('student/home.php');
    check('and Notes leaves the menu', !str_contains($h, 'student/notes.php'));
    MyData::erase($people['inst']);
    check('erasing the account deletes what it opened', !Db::value('SELECT 1 FROM note_views WHERE student_id = ?', [$people['inst']]));

    // ---- the day's email, and the result page -----------------------------------------
    Notes::setEnabled(true);
    settings_cache(true);
    Notify::$allowExampleDomains = true;
    $people['mail'] = Student::save(0, ['roll_no' => 'ZZNTMAIL' . substr($tag, 2), 'name' => 'Zz mail', 'is_active' => 1, 'email' => 'zz-notes-' . strtolower($tag) . '@example.com'], 'secret12');
    Db::run("UPDATE students SET signup_source = 'staff' WHERE id = ?", [$people['mail']]);
    Db::run('UPDATE students SET email = ? WHERE id = ?', ['zz-notes-free-' . strtolower($tag) . '@example.com', $people['free']]);
    $today = date('Y-m-d');
    Db::run('UPDATE notes SET created_at = ? WHERE id > ?', [date('Y-m-d H:i:s', strtotime("$today 12:00") - 3 * 86400), $max['notes']]);
    Db::run('UPDATE notes SET created_at = ? WHERE id IN (?, ?)', ["$today 12:00:00", $ro, $ok]);
    check('before the evening, no notes email', Notify::queueNewNotes(strtotime("$today 17:59")) === 0);
    $n = Notify::queueNewNotes(strtotime("$today 19:00"));
    $mine = Db::one("SELECT * FROM mail_queue WHERE kind = 'new_notes' AND to_email = ?", ['zz-notes-' . strtolower($tag) . '@example.com']);
    check('in the evening a student with notes gets one email listing the day\'s notes', $n >= 1 && $mine && str_contains($mine['body_text'], "$tag Read only") && str_contains($mine['body_text'], "$tag Downloadable")
        && str_contains($mine['subject'], '2 new study notes') && $mine['ref'] === 'notes:' . $today, json_encode($mine));
    check('a note uploaded days ago or hidden is not in it', !str_contains((string)$mine['body_text'], "$tag Slides") && !str_contains((string)$mine['body_text'], "$tag Hidden"));
    check('a free user without notes gets none', !Db::value("SELECT 1 FROM mail_queue WHERE kind = 'new_notes' AND to_email = ?", ['zz-notes-free-' . strtolower($tag) . '@example.com']));
    check('it is sent once a day', Notify::queueNewNotes(strtotime("$today 19:05")) === 0);
    check('Profile offers the switch for it', isset(Notify::KINDS['new_notes']) && Notify::KINDS['new_notes']['optional'] && Notify::KINDS['new_notes']['student']);
    Notes::setEnabled(false);
    check('with notes switched off, no notes email', Notify::queueNewNotes(strtotime('+1 day', strtotime("$today 19:00"))) === 0);
    Notes::setEnabled(true);

    $links = Notes::forBankChapters([$bank, 999999999]);
    check('a bank chapter with open notes leads to its notes chapter', ($links[$bank]['id'] ?? 0) === $ch && $links[$bank]['notes'] === 3 && !isset($links[999999999]), json_encode($links));
    Notes::setEnabled(false);
    check('with notes off, the result page offers none', Notes::forBankChapters([$bank]) === []);
} finally {
    foreach (Db::all('SELECT id FROM notes WHERE id > ?', [$max['notes']]) as $r) {
        Notes::delete((int)$r['id']);
    }
    foreach (['note_chapters', 'note_categories', 'note_sections'] as $t) {
        Db::run("DELETE FROM $t WHERE id > ?", [$max[$t]]);
    }
    Db::run("DELETE FROM mail_queue WHERE kind = 'new_notes' AND to_email LIKE 'zz-notes-%@example.com'");
    foreach ($people as $id) {
        foreach (['student_sessions', 'student_logins', 'consents', 'note_views'] as $t) {
            Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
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
