<?php
// The public site (lib/PublicSite.php, includes/public_shell.php): every
// page in PublicSite::PAGES answers 200 with its own title, canonical and
// valid structured data, is open to search engines while staff and
// student pages are not, carries no answer key, and every figure is the
// database's own count rounded down. Then the Contact page: CAPTCHA,
// checks, the limit per connection, storage, the staff and sender emails,
// and clean-up by Retention and account erasure (migration 031).
//     php tools/test_public_pages.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public int $status = 0;
    public string $location = '';
    public string $headers = '';
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        if ($f !== null) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $this->status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        curl_close($c);
        $this->headers = substr($raw, 0, $hs);
        preg_match('/^Location:\s*(.+)$/mi', $this->headers, $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }

// ---- numbers ------------------------------------------------------------------------
check('indian grouping', PublicSite::indian(1234567) === '12,34,567' && PublicSite::indian(999) === '999' && PublicSite::indian(100000) === '1,00,000');
check('approx rounds down, never up', PublicSite::approx(24070) === '24,000+' && PublicSite::approx(109999) === '1,00,000+' && PublicSite::approx(1999) === '1,900+' && PublicSite::approx(57) === '57');
$x = PublicSite::ctx();
$q = (int)Db::value('SELECT COUNT(q.id) FROM chapters c JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1 WHERE c.is_visible = 1');
check('question count is the bank\'s own', $x['questionCount'] === $q, $x['questionCount'] . ' vs ' . $q);
$figs = PublicSite::figures();
check('first figure is the rounded question count', $q === 0 || $figs[0][1] === PublicSite::approx($q));
foreach ($figs as [$value, $shown]) {
    $digits = (int)preg_replace('/\D/', '', $shown);
    check("figure $shown never above the count", $digits <= $value, "$digits > $value");
}

// ---- every public page -----------------------------------------------------------
$b = new Browser();
foreach (PublicSite::PAGES as $key => [$path]) {
    if (!PublicSite::has($key)) {
        echo "skip $key (not offered with these settings)\n";
        continue;
    }
    $h = $b->get($path);
    check("$key: 200", $b->status === 200, (string)$b->status);
    check("$key: clean", clean($h));
    check("$key: open to search engines", stripos($b->headers, 'X-Robots-Tag') === false);
    check("$key: one h1", substr_count($h, '<h1') === 1);
    check("$key: canonical", (bool)preg_match('#<link rel="canonical" href="[^"]+">#', $h));
    check("$key: title and description", (bool)preg_match('#<title>[^<]{10,}</title>#', $h) && (bool)preg_match('#<meta name="description" content="[^"]{50,}"#', $h));
    check("$key: share image", str_contains($h, 'og-default.png'));
    $ld = preg_match('#<script type="application/ld\+json">(.+?)</script>#s', $h, $m) ? json_decode($m[1], true) : null;
    check("$key: structured data parses", is_array($ld) && isset($ld['@graph']));
    check("$key: no answer key", !preg_match('/correct_options|numerical_answer|solution_image/', $h));
    if ($key !== 'home') {
        check("$key: breadcrumb", str_contains($h, 'aria-label="Breadcrumb"') && str_contains(json_encode($ld), 'BreadcrumbList'));
    }
}
$h = $b->get('');
check('home: the way to start', str_contains($h, 'How do you want to start?'));
check('home: FAQ in structured data', str_contains($h, '"FAQPage"'));
$b->get('student/info.php');
check('student page still noindex', stripos($b->headers, 'X-Robots-Tag: noindex') !== false);
$b->get('login.php');
check('staff sign-in still noindex', stripos($b->headers, 'X-Robots-Tag: noindex') !== false);

$map = $b->get('sitemap.xml');
foreach (PublicSite::PAGES as $key => $_) {
    if (PublicSite::has($key)) {
        check("sitemap lists $key", str_contains($map, '<loc>' . htmlspecialchars(public_url(PublicSite::PAGES[$key][0])) . '</loc>')
            || str_contains($map, PublicSite::PAGES[$key][0] === '' ? 'pn-mcq/</loc>' : '/' . PublicSite::PAGES[$key][0] . '</loc>'));
    }
}
$llms = $b->get('llms.txt');
check('llms.txt lists the pages', str_contains($llms, '## Pages') && str_contains($llms, '/features'));

// ---- contact page -------------------------------------------------------------------
$tag = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6);
$name = 'Zz Contact ' . ucfirst($tag);
$cleanup = static function () use ($name): void { Db::run('DELETE FROM contact_messages WHERE name LIKE ?', ['Zz Contact%']); };
$cleanup();

$c = new Browser();
$h = $c->get('contact');
$csrf = Browser::csrf($h);
check('contact: form with CAPTCHA', str_contains($h, 'name="captcha"') && $csrf !== '');
$good = ['_csrf' => $csrf, 'name' => $name, 'email' => '', 'phone' => '9876543210', 'topic' => 'plans', 'message' => 'What does the second plan include? <script>x</script>'];

$h = $c->post('contact', $good + ['captcha' => 'WRONG']);
check('wrong CAPTCHA refused', str_contains($h, 'did not match') && !Db::value('SELECT 1 FROM contact_messages WHERE name = ?', [$name]));

$csrf = Browser::csrf($h);
$h = $c->post('contact', ['phone' => '', 'email' => '', '_csrf' => $csrf] + $good);
check('no way to reply refused', str_contains($h, 'email address or a mobile') && !Db::value('SELECT 1 FROM contact_messages WHERE name = ?', [$name]));

$csrf = Browser::csrf($h);
$h = $c->post('contact', ['message' => 'short', '_csrf' => $csrf] + $good);
check('too short refused', str_contains($h, 'Write a little more'));

$csrf = Browser::csrf($h);
$h = $c->post('contact', ['website' => 'http://spam', '_csrf' => $csrf] + $good);
check('honeypot refused', !Db::value('SELECT 1 FROM contact_messages WHERE name = ?', [$name]));

$csrf = Browser::csrf($c->get('contact'));
$c->post('contact', ['_csrf' => $csrf] + $good);
check('good message redirects', in_array($c->status, [302, 303], true) && str_contains($c->location, 'sent=1'), $c->status . ' ' . $c->location);
$row = Db::one('SELECT * FROM contact_messages WHERE name = ?', [$name]);
check('stored as typed, status new', $row && $row['status'] === 'new' && $row['topic'] === 'plans' && str_contains($row['message'], '<script>'));
$h = $c->get('contact?sent=1');
check('thank-you shown once', str_contains($h, 'Your message has reached us'));
$h = $c->get('contact?sent=1');
check('thank-you not shown again', !str_contains($h, 'Your message has reached us'));

$csrf = Browser::csrf($h);
$c->post('contact', ['_csrf' => 'nope'] + $good);
check('no CSRF token refused', $c->status >= 400);

// The staff inbox: admin only, the message escaped.
$staff = [];
foreach (['editor', 'admin'] as $role) {
    $user = 'zz_' . $role . '_' . $tag;
    $staff[$role] = Db::insert('admin_users', ['username' => $user, 'password_hash' => password_hash('secret123', PASSWORD_DEFAULT), 'display_name' => 'ZZ ' . $role, 'role' => $role]);
    $s = new Browser();
    $s->post('login.php', ['_csrf' => Browser::csrf($s->get('login.php')), 'username' => $user, 'password' => 'secret123']);
    $h = $s->get('admin/messages.php?status=all');
    if ($role === 'editor') {
        check('editor cannot open the inbox', !str_contains($h, $name));
    } else {
        check('admin inbox lists the message', $s->status === 200 && str_contains($h, $name) && clean($h));
        check('message escaped in the inbox', str_contains($h, '&lt;script&gt;x&lt;/script&gt;') && !str_contains($h, '<script>x</script>'));
        $mid = (int)$row['id'];
        $s->post('admin/messages.php?to=replied', ['_csrf' => Browser::csrf($h), 'id' => $mid, 'action' => 'status', 'status_filter' => 'all']);
        check('admin marks it replied', ContactMessage::find($mid)['status'] === 'replied');
        $s->post('admin/messages.php', ['_csrf' => Browser::csrf($h), 'id' => $mid, 'action' => 'delete', 'status_filter' => 'all']);
        check('admin deletes it', ContactMessage::find($mid) === null);
    }
}
Db::run('DELETE FROM admin_users WHERE id IN (?, ?)', [$staff['editor'], $staff['admin']]);

// ---- the rules, called directly ----------------------------------------------------
$keepDriver = get_setting('mail_driver');
set_setting('mail_driver', 'file');
Notify::$allowExampleDomains = true;
$_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(10, 200);
$keepTo = get_setting('staff_digest_to');
set_setting('staff_digest_to', 'zz.staff.' . $tag . '@example.com');
$id = ContactMessage::submit(['name' => $name . ' Two', 'email' => "zz.contact.$tag@example.com", 'phone' => '', 'topic' => 'general', 'message' => 'Is NEET pattern covered here?']);
check('submit returns an id', $id > 0);
check('staff told', (bool)Db::value("SELECT 1 FROM mail_queue WHERE kind = 'contact_staff' AND ref = ?", ['contact:' . $id]));
check('sender gets a copy', (bool)Db::value("SELECT 1 FROM mail_queue WHERE kind = 'contact_receipt' AND ref = ? AND to_email = ?", ['contact:' . $id, "zz.contact.$tag@example.com"]));
for ($i = 0; $i < ContactMessage::PER_HOUR; $i++) {
    Db::insert('contact_messages', ['name' => $name . ' Flood', 'phone' => '9876543210', 'message' => 'flood flood', 'ip_address' => $_SERVER['REMOTE_ADDR']]);
}
try {
    ContactMessage::submit(['name' => $name . ' Three', 'phone' => '9876543210', 'topic' => 'general', 'message' => 'One message too many.']);
    check('limit per connection', false, 'accepted');
} catch (RuntimeException $e) {
    check('limit per connection', str_contains($e->getMessage(), 'Many messages'));
}
try {
    ContactMessage::submit(['name' => $name, 'phone' => '9876543210', 'topic' => 'hack', 'message' => 'A topic not on the list.']);
    check('unknown topic refused', false);
} catch (RuntimeException $e) {
    check('unknown topic refused', str_contains($e->getMessage(), 'Choose what'));
}
ContactMessage::mark($id, 'replied', 'Test');
check('mark replied', ContactMessage::find($id)['status'] === 'replied');
Db::run('UPDATE contact_messages SET created_at = NOW() - INTERVAL ' . (Privacy::CONTACT_MONTHS + 1) . ' MONTH WHERE id = ?', [$id]);
Retention::run();
check('Retention deletes old messages', ContactMessage::find($id) === null);
$sid = (int)Db::value('SELECT id FROM students LIMIT 1');
if ($sid) {
    $mid = Db::insert('contact_messages', ['name' => $name . ' Mine', 'phone' => '9876543210', 'message' => 'from an account', 'student_id' => $sid]);
    ContactMessage::forgetStudent($sid);
    check('erasing an account removes its messages', ContactMessage::find($mid) === null);
}

// ---- tidy --------------------------------------------------------------------------
$cleanup();
Db::run("DELETE FROM mail_queue WHERE to_email LIKE 'zz.%@example.com'");
$keepTo === null ? Db::run("DELETE FROM app_settings WHERE setting_key = 'staff_digest_to'") : set_setting('staff_digest_to', $keepTo);
$keepDriver === null ? Db::run("DELETE FROM app_settings WHERE setting_key = 'mail_driver'") : set_setting('mail_driver', $keepDriver);
echo "cleaned up\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
