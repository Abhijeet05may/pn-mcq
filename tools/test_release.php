<?php
// tools/build_release.php, then a real install from its zip: the zip
// holds the app and nothing private; extracted into htdocs/pn-release-test
// with an empty database, install.php sets it up, the owner signs in at
// super/login.php and sees the version and name, and the homepage and
// a student entry page open without warnings. Removes the copy, the
// database, its user and the zip at the end.
//
//     php tools/test_release.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function http(string $jar, string $url, ?array $post = null): array
{
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(.+)$/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'loc' => trim($m[1] ?? ''), 'body' => substr($r, $hs)];
}
function token(string $html): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
    return $m[1] ?? '';
}
function remove_tree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                remove_tree("$path/$f");
            }
        }
        @rmdir($path);
    } elseif (file_exists($path)) {
        @unlink($path);
    }
}
function clean(string $html): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /', $html);
}

const COPY = 'pn-release-test';
$base = 'http://localhost/' . COPY . '/';
$dir = dirname(APP_ROOT) . '/' . COPY;
$zipPath = sys_get_temp_dir() . '/pn-release-test-' . bin2hex(random_bytes(3)) . '.zip';
$db = 'pn_release_test';
$dbUser = 'pn_release_t';
$dbPass = 'Rp-' . bin2hex(random_bytes(6));
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$root = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);

try {
    $php = PHP_BINARY;
    $outText = [];
    exec('"' . $php . '" ' . escapeshellarg(APP_ROOT . '/tools/build_release.php') . ' --out=' . escapeshellarg($zipPath), $outText, $code);
    check('the release builds', $code === 0 && is_file($zipPath), implode(' / ', $outText));
    echo '     ' . ($outText[0] ?? '') . "\n";
    if ($code !== 0) {
        throw new RuntimeException('No zip to test.');
    }

    $zip = new ZipArchive();
    $zip->open($zipPath);
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    $has = static fn(string $n): bool => in_array($n, $names, true);
    $any = static fn(string $re): array => array_values(preg_grep($re, $names));

    foreach (['install.php', 'index.php', 'lib/Migrator.php', 'config/config.php', 'config/version.php', 'config/.htaccess',
              'config/credentials.sample.php', 'migrations/031_contact_and_blog.sql', 'assets/vendor/katex/katex.min.js',
              'uploads/.htaccess', 'logs/.htaccess', 'cron/backup.php', 'super/index.php', '.htaccess', 'CHANGELOG.md', 'RELEASE.md'] as $must) {
        check("zip has $must", $has($must));
    }
    check('zip has every upload folder', $has('uploads/blog/') || $any('#^uploads/blog/#') !== []);
    $leaks = array_merge(
        $any('#(^|/)credentials(\.local)?\.php$#'),
        $any('#^(tools|\.git|\.kilo|docs)/#'),
        $any('#^pn_|^setup_check\.php$|^AGENTS\.md$|^BACKLOG\.md$#'),
        $any('#\.(docx|zip|log)$#i'),
        $any('#^(?!migrations/).*\.sql$#i'),
        $any('#^uploads/[a-z]+/(?!index\.html$|\.htaccess$).+#'),
        $any('#^logs/(?!index\.html$|\.htaccess$)#')
    );
    check('zip holds nothing private', $leaks === [], implode(', ', array_slice($leaks, 0, 10)));

    remove_tree($dir);
    @mkdir($dir, 0755, true);
    check('zip extracts', $zip->extractTo($dir));
    $zip->close();

    $root->exec("DROP DATABASE IF EXISTS `$db`");
    $root->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $root->exec("DROP USER IF EXISTS '$dbUser'@'localhost'");
    $root->exec("CREATE USER '$dbUser'@'localhost' IDENTIFIED BY " . $root->quote($dbPass));
    $root->exec("GRANT ALL PRIVILEGES ON `$db`.* TO '$dbUser'@'localhost'");

    $j = tempnam(sys_get_temp_dir(), 'rt');
    $p = http($j, $base);
    check('before install the site does not run', $p['code'] === 500);
    $p = http($j, $base . 'install.php');
    check('installer opens from the zip, every check passing', $p['code'] === 200 && !str_contains($p['body'], 'Needs fixing</td>'));
    $r = http($j, $base . 'install.php', ['_csrf' => token($p['body']), 'action' => 'credentials', 'db_host' => DB_HOST, 'db_name' => $db, 'db_user' => $dbUser, 'db_pass' => $dbPass]);
    check('login saved', $r['code'] === 302, substr(strip_tags($r['body']), 0, 200));
    $p = http($j, $base . 'install.php');
    $r = http($j, $base . 'install.php', ['_csrf' => token($p['body']), 'action' => 'setup', 'institute' => 'Release Academy', 'short' => 'RA',
        'email' => '', 'username' => 'rel_owner', 'display' => '', 'password' => 'Release-pass-1', 'password_again' => 'Release-pass-1']);
    check('installed', $r['code'] === 302, substr(strip_tags($r['body']), 0, 300));

    $s = tempnam(sys_get_temp_dir(), 'rs');
    $h = http($s, $base . 'super/login.php');
    check('super admin sign-in page opens', $h['code'] === 200 && clean($h['body']));
    $r = http($s, $base . 'super/login.php', ['_csrf' => token($h['body']), 'username' => 'rel_owner', 'password' => 'Release-pass-1']);
    check('the owner signs in', $r['code'] === 302 && !str_contains($r['loc'], 'login'), $r['loc']);
    $d = http($s, $base . 'super/index.php');
    check('dashboard shows the version and install', $d['code'] === 200 && str_contains($d['body'], 'App version') && str_contains($d['body'], 'version ' . APP_VERSION) && clean($d['body']));
    check('dashboard carries the institute\'s name', str_contains($d['body'], 'Release Academy'));
    $a = http($s, $base . 'super/admins.php');
    check('Admins page opens', $a['code'] === 200 && clean($a['body']));

    $g = tempnam(sys_get_temp_dir(), 'rg');
    $home = http($g, $base);
    check('homepage opens on the new copy', $home['code'] === 200 && clean($home['body']) && str_contains($home['body'], 'Release Academy'), (string)$home['code']);
    $info = http($g, $base . 'student/info.php');
    check('the guest form opens', $info['code'] === 200 && clean($info['body']), (string)$info['code']);
    $old = http($g, $base . 'login.php');
    $r = http($g, $base . 'login.php', ['_csrf' => token($old['body']), 'username' => 'admin', 'password' => '123456']);
    check('the public seed login does not work', !($r['code'] === 302 && !str_contains($r['loc'], 'login')));
    foreach (['CHANGELOG.md', 'INSTALL.md', 'RELEASE.md', 'config/credentials.php', 'config/version.php', 'logs/'] as $private) {
        check("$private is not served", http($g, $base . $private)['code'] === 403);
    }
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$db`");
    $root->exec("DROP USER IF EXISTS '$dbUser'@'localhost'");
    remove_tree($dir);
    @unlink($zipPath);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
