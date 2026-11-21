<?php
// Posters for the students' carousel (migration 028, lib/Posters.php):
// links, pictures (type from content, size, width), who sees what and
// when, order, delete removing the files, the admin page and the carousel
// on a student's dashboard.
//     php tools/test_posters.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
function throws(callable $f): bool { try { $f(); return false; } catch (RuntimeException $e) { return true; } }
final class Browser
{
    private string $jar;
    public string $location = '';
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null, false); }
    public function post(string $p, array $f, bool $multipart = false): string { return $this->go($p, $f, $multipart); }
    private function go(string $p, ?array $f, bool $multipart): string
    {
        if ($f !== null && !$multipart) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $f : http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        curl_close($c);
        preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
/** A picture of the given size and type in a temp file, as $_FILES would hold it. */
function pic(int $w, int $h, string $type = 'png', string $name = 'p.png'): array
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 20, 110, 140));
    $tmp = tempnam(sys_get_temp_dir(), 'pst');
    $type === 'jpg' ? imagejpeg($im, $tmp) : imagepng($im, $tmp);
    imagedestroy($im);
    return ['name' => $name, 'type' => 'image/' . $type, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
}

$_SESSION = [];
$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$made = []; $uid = 0; $eid = 0; $user = 0;
$all = ['student', 'user', 'guest'];
$logFile = APP_ROOT . '/logs/app-error.log';
clearstatcache();
$logAt = is_file($logFile) ? filesize($logFile) : 0;

try {
    // ---- links ----------------------------------------------------------------------
    check('an empty link is none', Posters::cleanLink('  ') === '');
    check('a page of this site is kept as a path', Posters::cleanLink('/student/plans.php') === 'student/plans.php');
    check('a full https address is kept', Posters::cleanLink('https://example.org/offer?a=1') === 'https://example.org/offer?a=1');
    check('javascript: is refused', throws(fn() => Posters::cleanLink('javascript:alert(1)')));
    check('another host without a scheme (//) is refused', throws(fn() => Posters::cleanLink('//evil.example/x')));
    check('a path climbing out (..) is refused', throws(fn() => Posters::cleanLink('student/../config/x')));
    check('a site page becomes a full address here, another site opens apart',
        Posters::href('student/plans.php') === [url('student/plans.php'), false] && Posters::href('https://example.org/')[1] === true && Posters::href('') === null);

    // ---- saving -----------------------------------------------------------------------
    $base = ['title' => "ZZ Poster $tag", 'audience' => $all, 'is_active' => '1', 'link_url' => 'student/plans.php'];
    check('a title is needed', throws(fn() => Posters::save(0, ['title' => 'x'] + $base, ['image' => pic(1600, 400)], 'test')));
    check('at least one group is needed', throws(fn() => Posters::save(0, ['audience' => []] + $base, ['image' => pic(1600, 400)], 'test')));
    check('a last day before the first is refused', throws(fn() => Posters::save(0, ['starts' => '2026-12-10', 'ends' => '2026-12-01'] + $base, ['image' => pic(1600, 400)], 'test')));
    check('a new poster needs its wide picture', throws(fn() => Posters::save(0, $base, [], 'test')));
    check('a picture too narrow to look sharp is refused', throws(fn() => Posters::save(0, $base, ['image' => pic(500, 125)], 'test')));
    $txt = tempnam(sys_get_temp_dir(), 'pst'); file_put_contents($txt, 'not a picture');
    check('a file that is not a picture is refused, whatever its name', throws(fn() => Posters::save(0, $base, ['image' => ['name' => 'a.jpg', 'tmp_name' => $txt, 'error' => 0, 'size' => 13]], 'test')));
    check('nothing was stored by the refusals', !Db::value('SELECT 1 FROM posters WHERE title = ?', ["ZZ Poster $tag"]));

    $a = Posters::save(0, $base, ['image' => pic(1600, 400, 'png', 'claims.jpg'), 'image_mobile' => pic(800, 400, 'jpg')], 'test');
    $made[] = $a;
    $pa = Posters::find($a);
    check('a poster is saved with both pictures', $pa && str_starts_with($pa['image'], 'uploads/posters/') && $pa['image_mobile'] !== null && is_file(APP_ROOT . '/' . $pa['image']));
    check('the stored name is ours and its type comes from the content (a PNG sent as .jpg is .png)', str_ends_with($pa['image'], '.png') && !str_contains($pa['image'], 'claims') && str_ends_with((string)$pa['image_mobile'], '.jpg'));

    $b = Posters::save(0, ['title' => "ZZ Students only $tag", 'audience' => ['student']] + $base, ['image' => pic(1600, 400)], 'test');
    $c = Posters::save(0, ['title' => "ZZ Later $tag", 'starts' => date('Y-m-d', time() + 3 * 86400)] + $base, ['image' => pic(1600, 400)], 'test');
    $d = Posters::save(0, ['title' => "ZZ Ended $tag", 'starts' => '2026-01-01', 'ends' => date('Y-m-d', time() - 86400)] + $base, ['image' => pic(1600, 400)], 'test');
    $o = Posters::save(0, ['title' => "ZZ Off $tag", 'is_active' => ''] + $base, ['image' => pic(1600, 400)], 'test');
    array_push($made, $b, $c, $d, $o);
    check('the later poster says when it starts, the ended and off ones say so',
        str_starts_with(Posters::status(Posters::find($c))[0], 'Starts') && Posters::status(Posters::find($d))[0] === 'Ended' && Posters::status(Posters::find($o))[0] === 'Off');

    // ---- who sees what ----------------------------------------------------------------
    $titles = static fn(): array => array_column(Posters::forViewer(), 'title');
    $_SESSION = [];
    $g = $titles();
    check('a guest sees the poster for everyone, not the students-only one', in_array("ZZ Poster $tag", $g, true) && !in_array("ZZ Students only $tag", $g, true));
    check('nobody sees a poster before its first day, after its last, or switched off',
        !array_intersect(["ZZ Later $tag", "ZZ Ended $tag", "ZZ Off $tag"], $g));
    $_SESSION['student'] = ['id' => 999999, 'type' => Student::TYPE_STUDENT];
    check('an institute student sees the students-only one', in_array("ZZ Students only $tag", $titles(), true));
    $_SESSION['student']['type'] = Student::TYPE_USER;
    check('a user does not', !in_array("ZZ Students only $tag", $titles(), true) && in_array("ZZ Poster $tag", $titles(), true));
    $_SESSION = [];

    // ---- changing, order, delete ------------------------------------------------------
    $oldWide = $pa['image']; $oldPhone = $pa['image_mobile'];
    Posters::save($a, ['title' => "ZZ Poster $tag", 'remove_mobile' => '1'] + $base, ['image' => pic(1600, 400, 'jpg')], 'test');
    $pa2 = Posters::find($a);
    check('replacing the wide picture deletes the old file; "remove" drops the phone one',
        $pa2['image'] !== $oldWide && !is_file(APP_ROOT . '/' . $oldWide) && $pa2['image_mobile'] === null && !is_file(APP_ROOT . '/' . $oldPhone));
    Posters::save($a, ['title' => "ZZ Poster renamed $tag"] + $base, [], 'test');
    check('saving without a picture keeps the picture', Posters::find($a)['image'] === $pa2['image'] && Posters::find($a)['title'] === "ZZ Poster renamed $tag");
    $order = static fn(): array => array_values(array_intersect(array_map('intval', array_column(Posters::all(), 'id')), [$a, $b]));
    $before = $order();
    Posters::move($b, -1);
    check('moving a poster up puts it before the one above', $order() === [$b, $a] && $before === [$a, $b]);
    $file = APP_ROOT . '/' . Posters::find($o)['image'];
    Posters::delete($o);
    $made = array_diff($made, [$o]);
    check('deleting a poster removes its row and its picture', !Posters::find($o) && !is_file($file));

    // ---- the admin page ---------------------------------------------------------------
    $pw = 'zzPost#' . $tag;
    $uid = Db::insert('admin_users', ['username' => 'zz_posters', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
    $s = new Browser();
    $h = $s->get('login.php');
    $s->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_posters', 'password' => $pw]);
    $h = $s->get('admin/posters.php');
    check('the Posters page lists them, with the help box', str_contains($h, e("ZZ Poster renamed $tag")) && str_contains($h, '1600 × 400') && clean($h));
    $up = pic(1600, 400);
    $s->post('admin/posters.php', ['_csrf' => Browser::csrf($h), 'action' => 'save', 'id' => '0', 'title' => "ZZ Web $tag", 'link_url' => 'https://example.org/',
        'audience[0]' => 'user', 'is_active' => '1', 'image' => new CURLFile($up['tmp_name'], 'image/png', 'web.png')], true);
    $web = (int)Db::value('SELECT id FROM posters WHERE title = ?', ["ZZ Web $tag"]);
    if ($web) $made[] = $web;
    check('a poster added on the page is stored, for users only', $web > 0 && Posters::find($web)['audience'] === 'user' && str_contains($s->location, 'admin/posters.php'));
    $h = $s->get('admin/posters.php');
    $s->post('admin/posters.php', ['_csrf' => Browser::csrf($h), 'action' => 'save', 'id' => '0', 'title' => "ZZ Bad $tag", 'link_url' => 'javascript:x', 'audience[0]' => 'user', 'is_active' => '1',
        'image' => new CURLFile($up['tmp_name'], 'image/png', 'web.png')], true);
    check('a bad link is refused on the page, nothing stored', !Db::value('SELECT 1 FROM posters WHERE title = ?', ["ZZ Bad $tag"]));
    $h = $s->get('admin/posters.php');
    $s->post('admin/posters.php', ['_csrf' => Browser::csrf($h), 'action' => 'toggle', 'poster' => $web]);
    check('Switch off works', (int)Posters::find($web)['is_active'] === 0);
    $s->post('admin/posters.php', ['action' => 'delete', 'poster' => $web]);
    check('a delete without the CSRF token does nothing', (bool)Posters::find($web));
    $epw = 'zzEd#' . $tag;
    $eid = Db::insert('admin_users', ['username' => 'zz_posters_ed', 'password_hash' => password_hash($epw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
    $ed = new Browser();
    $h = $ed->get('login.php');
    $ed->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_posters_ed', 'password' => $epw]);
    $h = $ed->get('admin/posters.php');
    check('an editor cannot open the Posters page', !str_contains($h, 'Add a poster'));

    // ---- the carousel on a student's page ----------------------------------------------
    Db::run('UPDATE posters SET is_active = 1 WHERE id = ?', [$web]);
    $user = Student::createSelf('ZZ Poster User', "zz.poster.$tag@example.com", null, 'secret12');
    consent_ok($user);
    access_open();
    $u = new Browser();
    $h = $u->get('student/login.php');
    $u->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => Student::find($user)['roll_no'], 'password' => 'secret12']);
    $h = $u->get('student/home.php');
    check('a user\'s dashboard shows the carousel with their posters, the picture titled', str_contains($h, 'data-carousel') && str_contains($h, 'alt="' . e("ZZ Web $tag") . '"') && str_contains($h, 'carousel.js') && clean($h));
    check('another site opens apart, a site page in place', str_contains($h, 'href="https://example.org/" target="_blank" rel="noopener"') && preg_match('#<a href="/[^"]*(student|user|guest)/plans\.php"><picture>#', $h) === 1);
    check('the students-only poster is not on a user\'s page', !str_contains($h, e("ZZ Students only $tag")));
    $h = $u->get('student/select.php?mode=practice');
    check('the Practice page shows it too', str_contains($h, 'alt="' . e("ZZ Web $tag") . '"') && clean($h));
    check('the sidebar is on the page, with the current item marked', str_contains($h, 'class="s-sidebar"') && preg_match('/href="[^"]*select\.php\?mode=practice" aria-current="page"/', $h) === 1);
    // A refused save draws the form again from what was sent: no PHP warning for a field it lacked.
    clearstatcache();
    $logged = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logAt) : '';
    check('the posters page logged no PHP warning', !str_contains($logged, 'admin' . DIRECTORY_SEPARATOR . 'posters.php') && !str_contains($logged, 'admin/posters.php'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($made as $id) Posters::delete((int)$id);
    foreach (Db::all('SELECT id FROM posters WHERE title LIKE ?', ["ZZ % $tag"]) as $r) Posters::delete((int)$r['id']);
    if ($user) {
        foreach (['student_sessions', 'student_logins', 'consents'] as $t) Db::run("DELETE FROM $t WHERE student_id = ?", [$user]);
        Db::run('DELETE FROM students WHERE id = ?', [$user]);
    }
    foreach ([$uid, $eid] as $id) if ($id) Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
