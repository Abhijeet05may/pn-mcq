<?php
// install.php over HTTP, start to finish, on a copy of the files it needs
// in htdocs/pn-install-test with a database and user of its own: the
// login step (wrong password, a database in use refused, credentials
// written), the owner step (proof asked of another browser, checks,
// migrations, the seed account taken over, settings saved), then
// "already installed" for everyone and the delete button. Removes the
// copy, database and user at the end.
//
//     php tools/test_install_http.php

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

const COPY = 'pn-install-test';
$base = 'http://localhost/' . COPY . '/';
$dir = dirname(APP_ROOT) . '/' . COPY;
$db = 'pn_install_test';
$dbUser = 'pn_install_t';
$dbPass = 'Tp-' . bin2hex(random_bytes(6));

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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'loc' => trim($m[1] ?? ''), 'body' => substr($r, $hs), 'head' => substr($r, 0, $hs)];
}
function token(string $html): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
    return $m[1] ?? '';
}
function copy_tree(string $from, string $to): void
{
    if (is_file($from)) {
        @mkdir(dirname($to), 0755, true);
        copy($from, $to);
        return;
    }
    @mkdir($to, 0755, true);
    foreach (scandir($from) ?: [] as $f) {
        if ($f !== '.' && $f !== '..') {
            copy_tree("$from/$f", "$to/$f");
        }
    }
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

$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$root = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);

remove_tree($dir);
foreach (['install.php', 'lib/Migrator.php', 'migrations', 'config/version.php', 'config/.htaccess', 'config/credentials.sample.php',
          'assets/css/tokens.css', 'assets/vendor/katex/katex.min.js', 'logs/.htaccess', 'logs/index.html', 'uploads/.htaccess'] as $rel) {
    copy_tree(APP_ROOT . '/' . $rel, "$dir/$rel");
}
$root->exec("DROP DATABASE IF EXISTS `$db`");
$root->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$root->exec("DROP USER IF EXISTS '$dbUser'@'localhost'");
$root->exec("CREATE USER '$dbUser'@'localhost' IDENTIFIED BY " . $root->quote($dbPass));
$root->exec("GRANT ALL PRIVILEGES ON `$db`.* TO '$dbUser'@'localhost'");

try {
    $a = tempnam(sys_get_temp_dir(), 'ia');
    $p = http($a, $base . 'install.php');
    check('installer opens on a bare copy', $p['code'] === 200 && str_contains($p['body'], '1. Database login'), (string)$p['code']);
    check('not for search engines, never cached', stripos($p['head'], 'X-Robots-Tag: noindex') !== false && stripos($p['head'], 'no-store') !== false);
    check('server check shown and passing', str_contains($p['body'], 'Server check') && !str_contains($p['body'], 'Needs fixing</td>'));
    check('missing upload folders were made', is_dir("$dir/uploads/questions") && is_dir("$dir/uploads/blog"));
    $t = token($p['body']);

    $r = http($a, $base . 'install.php', ['_csrf' => 'wrong', 'action' => 'credentials', 'db_host' => DB_HOST, 'db_name' => $db, 'db_user' => $dbUser, 'db_pass' => $dbPass]);
    check('a bad CSRF token is refused', str_contains($r['body'], 'had expired') && !is_file("$dir/config/credentials.php"));

    $r = http($a, $base . 'install.php', ['_csrf' => $t, 'action' => 'credentials', 'db_host' => DB_HOST, 'db_name' => $db, 'db_user' => $dbUser, 'db_pass' => 'nope']);
    check('a wrong database password is refused', str_contains($r['body'], 'Could not connect') && !is_file("$dir/config/credentials.php"));

    $r = http($a, $base . 'install.php', ['_csrf' => $t, 'action' => 'credentials', 'db_host' => DB_HOST, 'db_name' => DB_NAME, 'db_user' => DB_USER, 'db_pass' => DB_PASS]);
    check('a database in use is refused', str_contains($r['body'], 'already has tables') && !is_file("$dir/config/credentials.php"));

    $r = http($a, $base . 'install.php', ['_csrf' => $t, 'action' => 'credentials', 'db_host' => DB_HOST, 'db_name' => $db, 'db_user' => $dbUser, 'db_pass' => $dbPass]);
    check('the login is saved and the page moves on', $r['code'] === 302 && is_file("$dir/config/credentials.php"), $r['code'] . ' ' . substr(strip_tags($r['body']), 0, 200));
    $cred = is_file("$dir/config/credentials.php") ? require "$dir/config/credentials.php" : [];
    check('credentials.php holds the login and a random app key',
        ($cred['db']['name'] ?? '') === $db && ($cred['db']['pass'] ?? '') === $dbPass && preg_match('/^[0-9a-f]{64}$/', (string)($cred['app_key'] ?? '')) === 1);

    $p = http($a, $base . 'install.php');
    check('step 2 is next', str_contains($p['body'], '2. Institute and owner'));
    check('the browser that wrote the login is not asked to prove it', !str_contains($p['body'], 'Prove you own this server'));

    $b = tempnam(sys_get_temp_dir(), 'ib');
    $pb = http($b, $base . 'install.php');
    check('another browser is asked for the database password', str_contains($pb['body'], 'Prove you own this server'));
    $setup = ['action' => 'setup', 'institute' => 'Test Academy', 'short' => 'TA', 'email' => 'owner@example.com',
              'username' => 'owner_t', 'display' => 'The Owner', 'password' => 'Owner-pass-1', 'password_again' => 'Owner-pass-1'];
    $r = http($b, $base . 'install.php', ['_csrf' => token($pb['body']), 'db_pass' => 'guess'] + $setup);
    $tables = (int)$root->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$db'")->fetchColumn();
    check('a stranger without the password cannot install', str_contains($r['body'], 'database password is not right') && $tables === 0);

    $t = token($p['body']);
    $r = http($a, $base . 'install.php', ['_csrf' => $t, 'password_again' => 'Other-pass-2'] + $setup);
    check('mismatched passwords are refused', str_contains($r['body'], 'not the same'));
    $r = http($a, $base . 'install.php', ['_csrf' => $t, 'username' => 'a b'] + $setup);
    check('a bad username is refused', str_contains($r['body'], 'for the username'));

    $r = http($a, $base . 'install.php', ['_csrf' => $t] + $setup);
    check('install runs', $r['code'] === 302, $r['code'] . ' ' . substr(strip_tags($r['body']), 0, 300));

    $pdo = new PDO('mysql:host=' . DB_HOST . ";dbname=$db;charset=utf8mb4", DB_USER, DB_PASS, $opts);
    check('every migration ran', Migrator::pending($pdo) === []);
    $staff = $pdo->query('SELECT username, display_name, role, is_active, password_hash FROM admin_users')->fetchAll();
    check('one account: the owner, as super admin', count($staff) === 1 && $staff[0]['username'] === 'owner_t' && $staff[0]['role'] === 'superadmin'
        && (int)$staff[0]['is_active'] === 1 && $staff[0]['display_name'] === 'The Owner');
    check('the owner\'s password works and the public seed one does not',
        password_verify('Owner-pass-1', $staff[0]['password_hash']) && !password_verify('123456', $staff[0]['password_hash']));
    $set = $pdo->query('SELECT setting_key, setting_value FROM app_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    check('institute name, short name and email saved', ($set['institute_name'] ?? '') === 'Test Academy' && ($set['brand_short'] ?? '') === 'TA' && ($set['contact_email'] ?? '') === 'owner@example.com');
    check('site address is this copy\'s address', ($set['site_address'] ?? '') === rtrim($base, '/'), (string)($set['site_address'] ?? ''));
    check('install time and version recorded', !empty($set['installed_at']) && ($set['installed_version'] ?? '') === APP_VERSION);

    $p = http($a, $base . 'install.php');
    check('the owner sees what to do next', $p['code'] === 200 && str_contains($p['body'], 'The site is installed') && str_contains($p['body'], 'cron/backup.php'));

    $p = http($b, $base . 'install.php');
    check('anyone else is told it is installed', $p['code'] === 403 && str_contains($p['body'], 'already installed') && !str_contains($p['body'], 'Database login'));
    $r = http($b, $base . 'install.php', ['_csrf' => token($p['body'])] + $setup);
    check('a second install changes nothing', (int)$pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn() === 1);

    $p = http($a, $base . 'install.php');
    $r = http($a, $base . 'install.php', ['_csrf' => token($p['body']), 'action' => 'delete']);
    check('the delete button removes install.php', !is_file("$dir/install.php") && str_contains($r['body'], 'has been deleted'));
} finally {
    $pdo = null;
    $root->exec("DROP DATABASE IF EXISTS `$db`");
    $root->exec("DROP USER IF EXISTS '$dbUser'@'localhost'");
    remove_tree($dir);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
