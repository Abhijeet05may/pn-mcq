<?php
// The blog (migration 031, lib/Blog.php, blog/, admin/blog*.php): the
// renderer escapes everything and allows only its own tags and safe
// links; addresses are unique and never a reserved word; drafts and
// future posts are hidden except to staff previewing; published posts
// appear in the list, the sitemap, the feed and llms.txt with their
// structured data; the admin pages save, and deleting removes the files.
//     php tools/test_blog.php
require __DIR__ . '/../config/config.php';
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
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, $f); }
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

$tag = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6);
$made = [];
$tidy = static function () use (&$made): void { foreach ($made as $id) { Blog::delete($id); } Db::run("DELETE FROM blog_posts WHERE slug LIKE 'zz-%'"); };

// ---- the renderer ----------------------------------------------------------------
$h = Blog::render("## Why <b>units</b>\nText <script>alert(1)</script> [x](javascript:alert(1)) [ok](https://ncert.nic.in) [here](exams)\n![p](https://evil.example/x.png)\n![q](uploads/blog/a.png)\n- a\n- b\n\n1. c\n\n> **tip** \$v=u+at\$");
check('no raw tags pass', !str_contains($h, '<script') && !str_contains($h, '<b>units'));
check('javascript link dropped', !str_contains($h, 'javascript:'));
check('http link kept, opens apart', str_contains($h, 'href="https://ncert.nic.in" rel="noopener" target="_blank"'));
check('site link through url()', str_contains($h, 'href="' . url('exams') . '"'));
check('outside picture dropped, ours kept', !str_contains($h, 'evil.example') && str_contains($h, 'uploads/blog/a.png'));
check('heading with an anchor', str_contains($h, '<h2 id="why-b-units-b">'));
check('lists and quote', str_contains($h, '<ul><li>a</li><li>b</li></ul>') && str_contains($h, '<ol><li>c</li></ol>') && str_contains($h, '<blockquote><p><strong>tip</strong> $v=u+at$</p></blockquote>'));
check('toc from ## headings', Blog::toc("## One\n### Sub\n## Two **bold**") === [['one', 'One'], ['two-bold', 'Two bold']]);

// ---- saving --------------------------------------------------------------------------
$body = "A first paragraph that answers the question straight away, in two sentences.\n\n## What to do\n- One\n- Two\n\nMore text for the reader to follow.";
$id = Blog::save(['title' => "ZZ How to test $tag", 'slug' => "zz-$tag", 'summary' => 'A summary for search.', 'body' => $body, 'category' => 'ZZ Cat', 'author_name' => 'ZZ Teacher', 'status' => 'published'], [], 'Test');
$made[] = $id;
$p = Blog::find($id);
check('published post saved with a date', $p['status'] === 'published' && $p['published_at'] !== null && $p['slug'] === "zz-$tag");
try {
    Blog::save(['title' => 'ZZ Another title', 'slug' => "zz-$tag", 'summary' => 's', 'body' => $body, 'status' => 'draft'], [], 'Test');
    check('duplicate address refused', false);
} catch (RuntimeException $e) {
    check('duplicate address refused', str_contains($e->getMessage(), 'already uses'));
}
try {
    Blog::save(['title' => 'ZZ Another title', 'slug' => 'feed', 'summary' => 's', 'body' => $body, 'status' => 'draft'], [], 'Test');
    check('reserved address refused', false);
} catch (RuntimeException $e) {
    check('reserved address refused', str_contains($e->getMessage(), 'different web address'));
}
try {
    Blog::save(['title' => 'ZZ No summary', 'slug' => "zz-ns-$tag", 'summary' => '', 'body' => $body, 'status' => 'published'], [], 'Test');
    check('published needs a summary', false);
} catch (RuntimeException $e) {
    check('published needs a summary', str_contains($e->getMessage(), 'needs a summary'));
}
$draft = Blog::save(['title' => "ZZ Draft $tag", 'slug' => "zz-draft-$tag", 'summary' => '', 'body' => $body, 'status' => 'draft'], [], 'Test');
$made[] = $draft;
$future = Blog::save(['title' => "ZZ Future $tag", 'slug' => "zz-future-$tag", 'summary' => 'Later.', 'body' => $body, 'status' => 'published', 'published_at' => date('Y-m-d H:i', time() + 86400 * 3)], [], 'Test');
$made[] = $future;

// A cover, from a real picture.
$img = imagecreatetruecolor(800, 450);
$tmp = tempnam(sys_get_temp_dir(), 'cov') . '.png';
imagepng($img, $tmp);
Blog::save(Blog::find($id) + ['remove_cover' => ''], ['cover' => ['name' => 'evil.php', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)]], 'Test', $id);
$cover = (string)Blog::find($id)['cover_image'];
check('cover stored under our name, type from content', (bool)preg_match('#^uploads/blog/\d{8}_[0-9a-f]{16}\.png$#', $cover) && is_file(UPLOAD_DIR . '/blog/' . basename($cover)));

// ---- public pages ----------------------------------------------------------------
$b = new Browser();
$list = $b->get('blog/');
check('list 200 and clean', $b->status === 200 && clean($list));
check('list shows the published post', str_contains($list, "ZZ How to test $tag"));
check('list hides draft and future', !str_contains($list, "ZZ Draft $tag") && !str_contains($list, "ZZ Future $tag"));
$post = $b->get("blog/zz-$tag");
check('post 200 and clean', $b->status === 200 && clean($post));
check('post open to search engines', stripos($b->headers, 'X-Robots-Tag') === false && str_contains($post, 'content="index, follow'));
check('post has BlogPosting data', str_contains($post, '"BlogPosting"') && str_contains($post, '"ZZ Teacher"'));
check('post canonical is its own address', str_contains($post, '<link rel="canonical" href="' . public_url("blog/zz-$tag") . '">') || str_contains($post, "blog/zz-$tag\">"));
$b->get("blog/zz-draft-$tag");
check('draft is 404 to the public', $b->status === 404);
$b->get("blog/zz-future-$tag");
check('future post is 404 until its day', $b->status === 404);
$b->get('blog/<script>');
check('a bad address is 404', $b->status === 404 || $b->status === 403);
$h = $b->get('blog/?c=' . rawurlencode('ZZ Cat'));
check('category page lists it', str_contains($h, "ZZ How to test $tag") && str_contains($h, 'aria-current="page">ZZ Cat'));
$h = $b->get('blog/?q=' . rawurlencode('<script>'));
check('search is noindex and escaped', str_contains($h, 'noindex, follow') && !str_contains($h, '“<script>'));
$feed = $b->get('blog/feed');
check('feed lists the post', $b->status === 200 && str_contains($feed, "blog/zz-$tag</link>") && !str_contains($feed, "zz-draft-$tag"));
check('sitemap lists the post', str_contains($b->get('sitemap.xml'), "blog/zz-$tag</loc>"));
check('llms.txt lists the post', str_contains($b->get('llms.txt'), "ZZ How to test $tag"));
check('homepage shows the newest posts', str_contains($b->get(''), "ZZ How to test $tag") || Blog::latest(3)[0]['id'] !== $id);

// ---- staff ---------------------------------------------------------------------------
$user = 'zz_blog_' . $tag;
$staffId = Db::insert('admin_users', ['username' => $user, 'password_hash' => password_hash('secret123', PASSWORD_DEFAULT), 'display_name' => 'ZZ Blog', 'role' => 'admin']);
$s = new Browser();
$s->post('login.php', ['_csrf' => Browser::csrf($s->get('login.php')), 'username' => $user, 'password' => 'secret123']);
$h = $s->get("blog/zz-draft-$tag?preview=1");
check('staff preview of a draft', $s->status === 200 && str_contains($h, 'Preview of a draft') && str_contains($h, 'noindex, nofollow'));
$h = $s->get('admin/blog.php');
check('admin list', $s->status === 200 && clean($h) && str_contains($h, "ZZ Draft $tag"));
$h = $s->get('admin/blog_edit.php');
check('editor opens', $s->status === 200 && clean($h) && str_contains($h, 'How to format the article'));
$s->post('admin/blog_edit.php', ['_csrf' => Browser::csrf($h), 'title' => "ZZ Staff post $tag", 'slug' => '', 'summary' => 'Written in the editor.', 'body' => $body, 'category' => '', 'author_name' => 'ZZ', 'status' => 'draft', 'published_at' => '']);
$newId = (int)Db::value('SELECT id FROM blog_posts WHERE title = ?', ["ZZ Staff post $tag"]);
check('editor saves a draft with a made address', $newId > 0 && Blog::find($newId)['slug'] === "zz-staff-post-$tag");
$made[] = $newId;
$up = $s->post('admin/blog_upload.php', ['_csrf' => Browser::csrf($h), 'picture' => new CURLFile($tmp, 'image/png', 'x.php')]);
$j = json_decode($up, true);
check('editor picture upload', ($j['ok'] ?? false) && preg_match('#^uploads/blog/\d{8}_[0-9a-f]{16}\.png$#', (string)$j['path']));
$bad = tempnam(sys_get_temp_dir(), 'bad');
file_put_contents($bad, '<?php echo 1;');
$j2 = json_decode($s->post('admin/blog_upload.php', ['_csrf' => Browser::csrf($h), 'picture' => new CURLFile($bad, 'image/png', 'x.png')]), true);
check('a non-picture refused', ($j2['ok'] ?? true) === false);
@unlink(UPLOAD_DIR . '/blog/' . basename((string)($j['path'] ?? 'none')));
$pv = json_decode($s->post('admin/blog_preview.php', ['_csrf' => Browser::csrf($h), 'body' => "## A heading\n\nText <script>alert(1)</script> and **bold**."]), true);
check('preview draws the article through Blog::render', ($pv['ok'] ?? false) && str_contains((string)$pv['html'], '<h2')
    && str_contains((string)$pv['html'], '<strong>bold</strong>') && !str_contains((string)$pv['html'], '<script>'));
$noToken = $s->post('admin/blog_preview.php', ['body' => 'x']);
check('preview needs the token', $s->status !== 200 || !str_contains($noToken, '"ok":true'));
$e = new Browser();
$e->get('admin/blog.php');
check('signed out cannot reach the editor', $e->status !== 200 || str_contains($e->location, 'login'));

// ---- deleting ----------------------------------------------------------------------
Blog::delete($id);
check('delete removes the post and its cover', Blog::find($id) === null && !is_file(UPLOAD_DIR . '/blog/' . basename($cover)));

$tidy();
Db::run('DELETE FROM admin_users WHERE id = ?', [$staffId]);
@unlink($tmp);
@unlink($bad);
echo "cleaned up\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
