<?php
// Publishing a chapter end to end, against a stand-in for the live site:
// a copy of this code in htdocs/pn-mcq-livetest with its own empty database
// (pn_quiz_livetest, today's schema). This machine's sync_url and
// sync_secret are pointed at it for the run and put back exactly after.
// The real live site is never contacted.
//     php tools/test_publish.php
require __DIR__ . '/../config/config.php';

const BASE = 'http://localhost/pn-mcq/';
const LIVE_DIR = __DIR__ . '/../../pn-mcq-livetest';
const LIVE_DB = 'pn_quiz_livetest';
const MYSQL = 'D:\Program Files\XAMPP\mysql\bin\mysql.exe';
const MYSQLDUMP = 'D:\Program Files\XAMPP\mysql\bin\mysqldump.exe';

$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
function run(array $cmd, ?string $stdinFile = null): string
{
    $spec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    if ($stdinFile !== null) $spec[0] = ['file', $stdinFile, 'r'];
    $p = proc_open($cmd, $spec, $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($p);
    return $out;
}
function copy_tree(string $from, string $to, array $skip): void
{
    @mkdir($to, 0755, true);
    foreach (new DirectoryIterator($from) as $f) {
        if ($f->isDot() || in_array($f->getFilename(), $skip, true)) continue;
        $dest = $to . '/' . $f->getFilename();
        $f->isDir() ? copy_tree($f->getPathname(), $dest, []) : copy($f->getPathname(), $dest);
    }
}
function rm_tree(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}
final class Browser
{
    private string $jar;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 300]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        curl_close($c);
        return $raw;
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
/** A query on the stand-in live database. */
function live(string $sql, array $p = []): array
{
    static $pdo = null;
    $pdo ??= new PDO('mysql:host=localhost;dbname=' . LIVE_DB . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchAll();
}

$cred = __DIR__ . '/../config/credentials.local.php';
$credBackup = file_get_contents($cred);
$credHash = md5($credBackup);
$secret = 'livetest-' . bin2hex(random_bytes(12));
$chapterName = 'ZZ publish test ' . bin2hex(random_bytes(2));
$cat = (string)Db::value('SELECT category FROM chapters WHERE is_visible = 1 ORDER BY id LIMIT 1');
$uid = null;
$ch = null;

try {
    // ---- the stand-in live site ---------------------------------------
    rm_tree(LIVE_DIR);
    copy_tree(__DIR__ . '/..', LIVE_DIR, ['.git', 'uploads', 'logs', 'tools', 'docs', 'node_modules']);
    foreach (['questions', 'solutions', 'options', 'passages', 'branding', 'temp'] as $d) @mkdir(LIVE_DIR . "/uploads/$d", 0755, true);
    @mkdir(LIVE_DIR . '/logs', 0755, true);
    copy(__DIR__ . '/../uploads/.htaccess', LIVE_DIR . '/uploads/.htaccess');
    file_put_contents(LIVE_DIR . '/config/credentials.local.php', "<?php\nreturn ['db' => ['host' => 'localhost', 'name' => '" . LIVE_DB . "', 'user' => 'root', 'pass' => '', 'charset' => 'utf8mb4'],\n"
        . " 'app_key' => '" . bin2hex(random_bytes(16)) . "', 'sync_secret' => '$secret', 'sync_url' => null];\n");
    run([MYSQL, '-u', 'root', '-e', 'DROP DATABASE IF EXISTS ' . LIVE_DB . '; CREATE DATABASE ' . LIVE_DB . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci']);
    $schema = tempnam(sys_get_temp_dir(), 'sch');
    file_put_contents($schema, run([MYSQLDUMP, '-u', 'root', '--no-data', '--skip-comments', 'pn_quiz']));
    $err = run([MYSQL, '-u', 'root', LIVE_DB], $schema);
    // The rows the app needs to start: subjects.
    file_put_contents($schema, run([MYSQLDUMP, '-u', 'root', '--no-create-info', '--skip-comments', 'pn_quiz', 'subjects']));
    $err .= run([MYSQL, '-u', 'root', LIVE_DB], $schema);
    @unlink($schema);
    check('stand-in live site made (code copy, empty database of today\'s schema)', $err === '' && is_file(LIVE_DIR . '/sync/receive.php'), $err);

    // ---- this machine publishes to it -----------------------------------
    $t = preg_replace("/'sync_secret'\s*=>\s*[^,\n]+,/", "'sync_secret' => '$secret',", $credBackup);
    $t = preg_replace("/'sync_url'\s*=>\s*[^,\n]+,/", "'sync_url' => 'http://localhost/pn-mcq-livetest/sync/',", $t);
    file_put_contents($cred, $t);

    // ---- a chapter with every kind of question the recent work touches --
    $ch = Db::insert('chapters', ['name' => $chapterName, 'category' => $cat, 'is_visible' => 1]);
    $png = static function (string $name): string {
        $rel = 'uploads/questions/' . $name . '.png';
        file_put_contents(APP_ROOT . '/' . $rel, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        return $rel;
    };
    $tag = bin2hex(random_bytes(3));
    $inline = $png("zz_pub_inline_$tag");
    $optImgs = [];
    for ($i = 1; $i <= 4; $i++) $optImgs[$i] = $png("zz_pub_opt{$i}_$tag");
    $solImg = $png("zz_pub_sol_$tag");
    $svgRel = 'uploads/questions/zz_pub_fig_' . $tag . '.svg';
    file_put_contents(APP_ROOT . '/' . $svgRel, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 40"><rect x="5" y="5" width="90" height="30" fill="none" stroke="#000"/><text x="20" y="25">R = 4 Ω</text></svg>');

    $base = ['category' => $cat, 'chapter_id' => $ch, 'difficulty' => 'medium', 'is_active' => 1, 'solution' => 'Use $F = ma$.'];
    $ids = [];
    $ids['latex'] = Question::save($base + ['question_type' => 'single', 'question' => 'A mass of $2\,kg$ has $a = \frac{3}{2}\,m/s^2$. Find $F$.',
        'option1' => '$1\,N$', 'option2' => '$3\,N$', 'option3' => '$4\,N$', 'option4' => '$6\,N$', 'correct_options' => '2']);
    $ids['multiple'] = Question::save(array_merge($base, ['question_type' => 'multiple', 'question' => 'Which are vectors (publish test)?', 'difficulty' => 'hard',
        'option1' => 'Force', 'option2' => 'Mass', 'option3' => 'Velocity', 'option4' => 'Time', 'correct_options' => '1,3']));
    $ids['numerical'] = Question::save(array_merge($base, ['question_type' => 'numerical', 'question' => 'A $3\,kg$ mass at $2\,m/s$ has momentum (in kg m/s)', 'difficulty' => 'easy',
        'numerical_answer' => '6', 'numerical_tolerance' => '0.01']));
    $ids['inline'] = Question::save($base + ['question_type' => 'single', 'question' => "Look at the block below.\n[[img:$inline|w=50]]\nFind its weight (publish test).",
        'option1' => '10 N', 'option2' => '20 N', 'option3' => '30 N', 'option4' => '40 N', 'correct_options' => '2'], [], null, true);
    $ids['options'] = Question::save($base + ['question_type' => 'single', 'question' => 'Which graph is right (publish test)?', 'correct_options' => '3',
        'option1_image' => $optImgs[1], 'option2_image' => $optImgs[2], 'option3_image' => $optImgs[3], 'option4_image' => $optImgs[4], 'solution_image' => $solImg], [], null, true);
    Db::update('questions', ['option1_image' => $optImgs[1], 'option2_image' => $optImgs[2], 'option3_image' => $optImgs[3], 'option4_image' => $optImgs[4], 'solution_image' => $solImg], 'id = ?', [$ids['options']]);
    $ids['ai_svg'] = Question::save($base + ['question_type' => 'single', 'question' => 'The circuit has R = 4 Ω (publish test). Find the current for 8 V.',
        'option1' => '1 A', 'option2' => '2 A', 'option3' => '3 A', 'option4' => '4 A', 'correct_options' => '2', 'source' => 'ai']);
    Db::update('questions', ['image' => $svgRel], 'id = ?', [$ids['ai_svg']]);
    $ids['hidden'] = Question::save(array_merge($base, ['question_type' => 'single', 'question' => 'A hidden question (publish test).', 'is_active' => 0,
        'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '1']));

    $pw = 'Pub#' . bin2hex(random_bytes(3));
    $uid = Db::insert('admin_users', ['username' => 'zz_pub', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
    $b = new Browser();
    $h = $b->get('login.php');
    $b->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_pub', 'password' => $pw]);
    $h = $b->get('qbank/publish.php?id=' . $ch);
    $tok = Browser::csrf($h) ?: (preg_match('/const csrf = "([^"]+)"/', $h, $m) ? $m[1] : '');
    check('publish page opens', str_contains($h, 'btn-check') && !preg_match('/<b>(Warning|Fatal|Notice)/', $h));

    // ---- the same calls the publish page makes ---------------------------
    $api = static fn(array $f): array => json_decode($b->post('qbank/publish_api.php', $f + ['_csrf' => $tok, 'chapter_id' => $ch]), true) ?? ['raw' => 'not JSON'];
    // Exactly what the Publish button does: what to send, batches, hide, verify.
    $publish = static function () use ($api): array {
        $ids = $api(['action' => 'question_ids']);
        $sum = ['sent' => count($ids['ids'] ?? []), 'saved' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => [], 'error' => $ids['error'] ?? null];
        foreach (array_chunk($ids['ids'] ?? [], 25) as $chunk) {
            $r = $api(['action' => 'publish_batch', 'ids' => implode(',', $chunk)]);
            foreach (['saved', 'updated', 'skipped'] as $k) $sum[$k] += (int)($r[$k] ?? 0);
            $sum['failed'] = array_merge($sum['failed'], $r['failed'] ?? []);
            $sum['error'] ??= $r['error'] ?? null;
        }
        $sum['hidden'] = (int)($api(['action' => 'hide'])['hidden'] ?? -1);
        $sum['verify'] = $api(['action' => 'verify']);
        return $sum;
    };
    $c = $api(['action' => 'checks']);
    check('Run checks: no errors, chapter to be created, every question new', ($c['errors'] ?? ['x']) === [] && !empty($c['create_chapter']) && $c['total'] === count($ids)
        && $c['new'] === count($ids) && $c['changed'] === 0 && $c['same'] === 0, json_encode($c));
    check('...and it counts the pictures (inline, 4 options, solution, SVG)', ($c['images_count'] ?? 0) === 7, (string)($c['images_count'] ?? ''));
    $p = $publish();
    check('Publish: every question added, none failed', $p['saved'] === count($ids) && $p['updated'] === 0 && $p['failed'] === [] && $p['error'] === null, json_encode($p));
    check('Verify: live matches, nothing missing or out of date', !empty($p['verify']['ok']) && $p['verify']['missing'] === 0 && $p['verify']['stale'] === 0
        && $p['verify']['live_count'] === count($ids), json_encode($p['verify']));

    // ---- what arrived on "live" -------------------------------------------
    $lch = live('SELECT id, is_visible, subject_id FROM chapters WHERE name = ? AND category = ?', [$chapterName, $cat])[0] ?? null;
    check('live: chapter made, hidden until switched on', $lch !== null && (int)$lch['is_visible'] === 0 && $lch['subject_id'] !== null);
    $lq = [];
    foreach (live('SELECT * FROM questions WHERE chapter_id = ?', [(int)($lch['id'] ?? 0)]) as $row) $lq[$row['fingerprint']] = $row;
    $find = static fn(int $localId): ?array => live('SELECT * FROM questions WHERE origin_id = ?', [$localId])[0] ?? null;
    $liveCount = static fn(): int => (int)live('SELECT COUNT(*) n FROM questions WHERE chapter_id = ?', [(int)$lch['id']])[0]['n'];
    check('live: every question carries its origin and hash', count(array_filter($lq, static fn($r) => $r['origin_id'] !== null && strlen((string)$r['origin_hash']) === 40)) === count($ids));
    $fileOk = static fn(?string $rel): bool => $rel !== null && $rel !== '' && is_file(LIVE_DIR . '/' . $rel) && filesize(LIVE_DIR . '/' . $rel) > 0;

    $x = $find($ids['latex']);
    check('live: LaTeX, key and level kept', $x && str_contains($x['question'], '\frac{3}{2}') && $x['correct_options'] === '2' && $x['option2'] === '$3\,N$' && (int)$x['has_latex'] === 1);
    $x = $find($ids['multiple']);
    check('live: multiple-correct key and level', $x && $x['correct_options'] === '1,3' && $x['difficulty'] === 'hard');
    $x = $find($ids['numerical']);
    check('live: numerical answer and tolerance', $x && (float)$x['numerical_answer'] === 6.0 && (float)$x['numerical_tolerance'] === 0.01);
    $x = $find($ids['inline']);
    preg_match('/\[\[img:([^\]|]+)\|w=50\]\]/', (string)($x['question'] ?? ''), $mk);
    check('live: picture inside the text stored under a live name, marker rewritten, width kept', $x && !empty($mk[1]) && $mk[1] !== $inline && $fileOk($mk[1]), (string)($x['question'] ?? ''));
    $x = $find($ids['options']);
    $allOpts = $x && $fileOk($x['option1_image']) && $fileOk($x['option2_image']) && $fileOk($x['option3_image']) && $fileOk($x['option4_image']);
    check('live: four option pictures and the solution picture stored', $allOpts && $fileOk($x['solution_image']) && $x['option3_image'] !== $optImgs[3], json_encode($x ? array_intersect_key($x, array_flip(['option1_image', 'option3_image', 'solution_image'])) : null));
    $x = $find($ids['ai_svg']);
    check('live: AI question keeps source=ai, its SVG figure stored', $x && $x['source'] === 'ai' && str_ends_with((string)$x['image'], '.svg') && $fileOk($x['image']), json_encode($x ? [$x['source'], $x['image']] : null));
    $x = $find($ids['hidden']);
    check('live: a hidden question stays hidden', $x && (int)$x['is_active'] === 0);
    check('live: skeleton fingerprints filled (AI duplicate check works there too)', !array_filter($lq, static fn($r) => empty($r['skeleton_fingerprint'])));

    // ---- publishing again, nothing changed -----------------------------------
    $c = $api(['action' => 'checks']);
    $p = $publish();
    check('publish again unchanged: all "same", nothing sent, nothing doubled', $c['same'] === count($ids) && $c['new'] === 0 && $c['changed'] === 0
        && $p['sent'] === 0 && $liveCount() === count($ids) && !empty($p['verify']['ok']), json_encode([$c, $p['sent']]));

    $edit = static function (int $id, array $changes): void { Question::save(array_merge(Question::find($id), $changes), [], $id); };
    $liveIdBefore = (int)$find($ids['latex'])['id'];

    // ---- a LaTeX-only fix (same fingerprint) ----------------------------------
    $edit($ids['latex'], ['question' => 'A mass of $2\,kg$ has $a = \tfrac{3}{2}\,m/s^2$. Find $F$.']);
    // ---- a wording fix (new fingerprint) --------------------------------------
    $edit($ids['multiple'], ['question' => 'Which of these are vector quantities (publish test)?']);
    // ---- a key change -----------------------------------------------------------
    $edit($ids['options'], ['correct_options' => '4']);
    // ---- a picture replaced under the same name, and a picture taken off ------
    file_put_contents(APP_ROOT . '/' . $optImgs[2], base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAEUlEQVR42mP8z8DwnwEIGBgAD/0B/9Wd0z0AAAAASUVORK5CYII='));
    Db::run('UPDATE questions SET solution_image = NULL, updated_at = NOW() + INTERVAL 1 SECOND WHERE id = ?', [$ids['options']]);
    $c = $api(['action' => 'checks']);
    check('checks: three changed, the rest same, nothing new', $c['changed'] === 3 && $c['new'] === 0 && $c['same'] === count($ids) - 3, json_encode($c));
    check('checks: the key change is pointed out by id', ($c['warnings']['key_changed'] ?? []) === [$ids['options']], json_encode($c['warnings'] ?? null));
    $oldOpt2 = (string)$find($ids['options'])['option2_image'];
    $p = $publish();
    check('publish: three updated, none added, only those three sent', $p['updated'] === 3 && $p['saved'] === 0 && $p['sent'] === 3 && $p['failed'] === [], json_encode($p));
    check('live: no second copies', $liveCount() === count($ids));
    $x = $find($ids['latex']);
    check('live: LaTeX fix arrived on the same row (papers keep their question)', (int)$x['id'] === $liveIdBefore && str_contains($x['question'], '\tfrac{3}{2}'));
    check('live: wording fix arrived, no copy of the old wording', str_contains((string)$find($ids['multiple'])['question'], 'vector quantities')
        && !live('SELECT 1 FROM questions WHERE question LIKE ?', ['Which are vectors (publish test)?']));
    $x = $find($ids['options']);
    check('live: new key, the replaced picture stored anew, the removed one gone', $x['correct_options'] === '4' && $x['option2_image'] !== $oldOpt2
        && $fileOk($x['option2_image']) && md5_file(LIVE_DIR . '/' . $x['option2_image']) === md5_file(APP_ROOT . '/' . $optImgs[2]) && $x['solution_image'] === null,
        json_encode([$x['correct_options'], $x['option2_image'], $x['solution_image']]));
    check('live: the old version kept in the question\'s History there', (int)live('SELECT COUNT(*) n FROM question_revisions WHERE question_id = ?', [$liveIdBefore])[0]['n'] >= 1);
    check('verify: everything up to date', !empty($p['verify']['ok']) && $p['verify']['stale'] === 0, json_encode($p['verify']));

    // ---- deleted here: hidden on live, never deleted -------------------------
    Question::delete($ids['numerical']);
    $c = $api(['action' => 'checks']);
    check('checks: one to hide', $c['to_hide'] === 1, json_encode($c));
    $p = $publish();
    $x = $find($ids['numerical']);
    check('publish: the deleted one is hidden on live, still there', $p['hidden'] === 1 && $x !== null && (int)$x['is_active'] === 0 && $liveCount() === count($ids), json_encode($p));
    // ---- and brought back from the recycle bin here: shown again -------------
    Question::restore($ids['numerical']);
    $p = $publish();
    $x = $find($ids['numerical']);
    check('restored here: sent again and shown again on live', $p['updated'] === 1 && (int)$x['is_active'] === 1, json_encode([$p['updated'], $x['is_active'] ?? null]));

    // ---- changed on live AND here: this machine wins, live's kept in History --
    $lid = (int)$find($ids['inline'])['id'];
    $pdo = new PDO('mysql:host=localhost;dbname=' . LIVE_DB . ';charset=utf8mb4', 'root', '');
    $pdo->prepare("UPDATE questions SET question = CONCAT(question, ' (edited on live)') WHERE id = ?")->execute([$lid]);
    $edit($ids['inline'], ['difficulty' => 'hard']);
    $p = $publish();
    $x = $find($ids['inline']);
    $hist = live('SELECT snapshot FROM question_revisions WHERE question_id = ? ORDER BY id DESC LIMIT 1', [$lid])[0]['snapshot'] ?? '';
    check('changed on both: this machine\'s version on live, live\'s edit kept in its History', !str_contains($x['question'], 'edited on live')
        && $x['difficulty'] === 'hard' && str_contains($hist, 'edited on live'));

    // ---- a chapter published before this update (no origins on live) ---------
    $pdo->prepare('UPDATE questions SET origin_id = NULL, origin_hash = NULL WHERE chapter_id = ?')->execute([(int)$lch['id']]);
    $edit($ids['multiple'], ['question' => 'Which of these quantities are vectors (publish test)?']);
    $c = $api(['action' => 'checks']);
    check('old chapter: every question found again (by fingerprint or an earlier one), none new', $c['new'] === 0 && $c['changed'] === count($ids), json_encode($c));
    $p = $publish();
    check('old chapter: all matched and updated in place, no copies, origins set', $p['saved'] === 0 && $p['updated'] === count($ids) && $liveCount() === count($ids)
        && (int)live('SELECT COUNT(*) n FROM questions WHERE chapter_id = ? AND origin_id IS NOT NULL', [(int)$lch['id']])[0]['n'] === count($ids), json_encode($p));
    check('old chapter: the reworded question found by its earlier wording', str_contains((string)$find($ids['multiple'])['question'], 'quantities are vectors'));

    // ---- more pictures in one batch than fit in a single live request --------
    // A batch sized only by question count can carry more files than
    // max_file_uploads allows; PHP drops the rest with no error, and the
    // dropped marker's file "did not arrive". Forcing a tiny max_files
    // here makes publish_batch split one request into several without
    // losing a single picture.
    $manyIds = [];
    for ($i = 1; $i <= 8; $i++) {
        $img = $png("zz_pub_many{$i}_$tag");
        $manyIds[] = Question::save($base + ['question_type' => 'single',
            'question' => "Picture $i of 8 (publish test).\n[[img:$img|w=40]]\nWhich way does it point?",
            'option1' => 'Up', 'option2' => 'Down', 'option3' => 'Left', 'option4' => 'Right', 'correct_options' => '1'], [], null, true);
    }
    $r = $api(['action' => 'publish_batch', 'ids' => implode(',', $manyIds), 'max_files' => 3]);
    check('tiny max_files still sends every picture: none failed', ($r['failed'] ?? ['x']) === [] && (int)($r['saved'] ?? 0) === count($manyIds), json_encode($r));
    $arrived = 0;
    foreach ($manyIds as $localId) {
        $x = $find($localId);
        if ($x && preg_match('/\[\[img:([^\]|]+)\|w=40\]\]/', (string)$x['question'], $mk) && $fileOk($mk[1])) {
            $arrived++;
        }
    }
    check('every one of the 8 pictures actually arrived on live', $arrived === count($manyIds), (string)$arrived);

    // ---- a live site on the older code ---------------------------------------
    $libLive = LIVE_DIR . '/lib/PublishSync.php';
    $orig = file_get_contents($libLive);
    file_put_contents($libLive, str_replace('PROTOCOL = 2', 'PROTOCOL = 1', $orig));
    $c = $api(['action' => 'checks']);
    $ids2 = $api(['action' => 'question_ids']);
    file_put_contents($libLive, $orig);
    check('older live code: checks and publish refuse, saying to update live first', str_contains(implode(' ', $c['errors'] ?? []), 'older code')
        && str_contains((string)($ids2['error'] ?? ''), 'older code'), json_encode([$c['errors'] ?? null, $ids2]));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    file_put_contents($cred, $credBackup);
    echo md5((string)file_get_contents($cred)) === $credHash ? "credentials restored\n" : "WARNING: credentials differ\n";
    if ($ch) {
        Db::run('DELETE FROM question_revisions WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$ch]);
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$ch]);
        Db::run('DELETE FROM publish_log WHERE chapter_id = ?', [$ch]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$ch]);
    }
    foreach (glob(APP_ROOT . '/uploads/questions/zz_pub_*') ?: [] as $f) @unlink($f);
    if ($uid) { Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]); Db::run("DELETE FROM login_attempts WHERE username = 'zz_pub'"); }
    run([MYSQL, '-u', 'root', '-e', 'DROP DATABASE IF EXISTS ' . LIVE_DB]);
    rm_tree(LIVE_DIR);
    echo is_dir(LIVE_DIR) ? "WARNING: stand-in folder left behind\n" : "stand-in live site removed\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
