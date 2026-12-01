<?php
/**
 * Sets up a new copy of the app on a client's server.
 *
 * 1. Checks the server (PHP, extensions, folders the app writes to).
 * 2. Takes the database login, tests it, makes the app key and writes
 *    config/credentials.php (or shows its text to paste, when the server
 *    will not let PHP write there).
 * 3. On an empty database: runs every migration (lib/Migrator.php),
 *    saves the institute's name and makes the first super admin.
 *
 * It refuses any database that already has tables, so it can never
 * touch a site in use, and once installed it only says so. Delete it
 * afterwards all the same (the last screen has a button for that).
 *
 * Standalone on purpose: config/config.php stops when credentials are
 * missing and expects a built database, and neither is true yet. Plain
 * PHP 7 syntax, so an old server is told why rather than shown a parse
 * error; lib/Migrator.php is loaded only once PHP 8 is confirmed.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

define('INSTALL_ROOT', __DIR__);
define('MIN_PHP', '8.1.0'); // the code uses 8.1: never return types, array_is_list()
define('MIN_PASSWORD', 8);

if (version_compare(PHP_VERSION, MIN_PHP, '<')) {
    http_response_code(500);
    exit('This server runs PHP ' . htmlspecialchars(PHP_VERSION) . '. The app needs PHP ' . MIN_PHP
        . ' or newer. Change the PHP version in the hosting panel, then open this page again.');
}
date_default_timezone_set('Asia/Kolkata');
@set_time_limit(300);

require INSTALL_ROOT . '/lib/Migrator.php';

session_name('pn_install');
session_set_cookie_params(array('httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])));
session_start();
if (empty($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = bin2hex(random_bytes(16));
}

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function is_local_request()
{
    return in_array((string)($_SERVER['REMOTE_ADDR'] ?? ''), array('127.0.0.1', '::1'), true);
}

/** The address of this copy, folder included: what emails link to. */
function site_address()
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/install.php'))), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

/** Which credentials file the app will read: the local one wins, as in config.php. */
function cred_file()
{
    $local = INSTALL_ROOT . '/config/credentials.local.php';
    return is_readable($local) ? $local : INSTALL_ROOT . '/config/credentials.php';
}

function db_connect(array $db)
{
    return new PDO(
        'mysql:host=' . $db['host'] . ';dbname=' . $db['name'] . ';charset=utf8mb4',
        $db['user'],
        $db['pass'],
        array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 10)
    );
}

/** Ties "this browser wrote the login" to that login, without keeping the password. */
function db_proof(array $db)
{
    return hash('sha256', $db['host'] . "\n" . $db['name'] . "\n" . $db['user'] . "\n" . $db['pass']);
}

function credentials_text(array $db, $appKey)
{
    $v = function ($x) { return var_export((string)$x, true); };
    return "<?php\n\n"
        . "/**\n * Written by install.php on " . date('j M Y, H:i') . ". Never commit or share this file.\n"
        . " * The template, with every optional setting explained, is credentials.sample.php.\n */\n\n"
        . "return [\n"
        . "    'db' => [\n"
        . "        'host'    => " . $v($db['host']) . ",\n"
        . "        'name'    => " . $v($db['name']) . ",\n"
        . "        'user'    => " . $v($db['user']) . ",\n"
        . "        'pass'    => " . $v($db['pass']) . ",\n"
        . "        'charset' => 'utf8mb4',\n"
        . "    ],\n\n"
        . "    // Encrypts stored keys and signs links. Changing it breaks both: set once, keep a copy.\n"
        . "    'app_key' => " . $v($appKey) . ",\n\n"
        . "    'sync_secret' => null,\n"
        . "    'sync_url' => null,\n\n"
        . "    'ai' => [\n"
        . "        'provider' => 'claude',\n"
        . "        'api_key'  => null,\n"
        . "    ],\n"
        . "];\n";
}

/**
 * What the server has. Each row: label, state (ok / warn / fail), note.
 * A fail stops the install; a warn is a feature that will not work.
 */
function server_checks()
{
    $rows = array();
    $rows[] = array('PHP ' . PHP_VERSION, 'ok', 'Needs ' . MIN_PHP . ' or newer.');

    $required = array(
        'pdo_mysql' => 'the database',
        'mbstring'  => 'Hindi and other non-English text',
        'json'      => 'saving answers',
        'openssl'   => 'stored keys (AI, email, payments)',
        'zip'       => 'Word (.docx) import and backups',
        'dom'       => 'Word (.docx) import',
    );
    foreach ($required as $ext => $for) {
        $rows[] = array('Extension ' . $ext, extension_loaded($ext) ? 'ok' : 'fail', 'Needed for ' . $for . '.');
    }
    $rows[] = array('Extension curl', extension_loaded('curl') ? 'ok' : 'warn', 'Needed for the AI helpers, Google sign-in and online payment.');
    $rows[] = array('Extension gd', extension_loaded('gd') ? 'ok' : 'warn', 'Optional. Resizes uploaded pictures.');
    $emf = false;
    if (extension_loaded('imagick')) {
        try {
            $emf = in_array('EMF', (new Imagick())->queryFormats('EMF'), true);
        } catch (Exception $e) {
            $emf = false;
        }
    }
    $rows[] = array('Imagick with EMF', $emf ? 'ok' : 'warn', 'Optional. Without it, most Word drawings are still converted by the app itself.');

    $katex = is_file(INSTALL_ROOT . '/assets/vendor/katex/katex.min.js');
    $rows[] = array('KaTeX (assets/vendor/katex)', $katex ? 'ok' : 'fail', 'Draws the maths. Upload the whole assets folder.');

    foreach (writable_folders() as $rel => $state) {
        $rows[] = array('Folder ' . $rel, $state ? 'ok' : 'fail', $state ? 'Writable.' : 'Missing or not writable. Set it to 755 in File Manager.');
    }

    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    if (!$https && !is_local_request()) {
        $rows[] = array('HTTPS', 'warn', 'This page was opened over http. Switch SSL on in the hosting panel before students sign in.');
    }
    $rows[] = array('Upload limit', 'ok', ini_get('upload_max_filesize') . ' per file, ' . ini_get('post_max_size') . ' per request, memory ' . ini_get('memory_limit') . '.');
    return $rows;
}

/** The folders the app writes to; a missing one is made when the parent allows. */
function writable_folders()
{
    $out = array();
    $list = array('logs', 'uploads', 'uploads/questions', 'uploads/solutions', 'uploads/options', 'uploads/passages',
        'uploads/branding', 'uploads/temp', 'uploads/posters', 'uploads/blog', 'uploads/notes', 'uploads/notes_thumbs');
    foreach ($list as $rel) {
        $path = INSTALL_ROOT . '/' . $rel;
        if (!is_dir($path) && is_writable(dirname($path))) {
            @mkdir($path, 0755);
        }
        $out[$rel] = is_dir($path) && is_writable($path);
    }
    return $out;
}

function blocking(array $checks)
{
    foreach ($checks as $c) {
        if ($c[1] === 'fail') {
            return true;
        }
    }
    return false;
}

function put_setting(PDO $pdo, $key, $value)
{
    $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute(array($key, (string)$value));
}

// ---- where this copy stands ------------------------------------------------
$credPath = cred_file();
$cred = null;
$pdo = null;
$dbError = '';
if (is_readable($credPath)) {
    $cred = require $credPath;
    if (!is_array($cred) || empty($cred['db']['name'])) {
        $dbError = basename($credPath) . ' does not hold a database login.';
        $cred = null;
    } else {
        try {
            $pdo = db_connect($cred['db']);
        } catch (Exception $e) {
            $dbError = 'The login in ' . basename($credPath) . ' does not connect: ' . $e->getMessage();
        }
    }
}

if ($pdo && !Migrator::isEmpty($pdo)) {
    $state = 'installed';
} elseif ($pdo) {
    $state = 'setup';
} elseif ($cred !== null || $dbError !== '') {
    $state = 'broken';
} else {
    $state = 'credentials';
}

$errors = array();
$notice = '';
$pasteText = '';
$form = array(
    'host' => 'localhost', 'name' => '', 'user' => '',
    'institute' => '', 'short' => '', 'email' => '', 'username' => '', 'display' => '',
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['install_csrf'], (string)($_POST['_csrf'] ?? ''))) {
        $errors[] = 'This form had expired. It has been reloaded; please send it again.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'credentials' && $state === 'credentials') {
            $db = array(
                'host' => trim((string)($_POST['db_host'] ?? '')),
                'name' => trim((string)($_POST['db_name'] ?? '')),
                'user' => trim((string)($_POST['db_user'] ?? '')),
                'pass' => (string)($_POST['db_pass'] ?? ''),
            );
            $form['host'] = $db['host'];
            $form['name'] = $db['name'];
            $form['user'] = $db['user'];
            if ($db['host'] === '' || $db['name'] === '' || $db['user'] === '') {
                $errors[] = 'Fill in the host, database name and user.';
            } elseif ($db['pass'] === '' && !is_local_request()) {
                $errors[] = 'The database has no password. Give the database user a password in the hosting panel first.';
            }
            if (!$errors) {
                try {
                    $try = db_connect($db);
                    $problem = Migrator::serverProblem($try);
                    if ($problem !== null) {
                        $errors[] = $problem;
                    } elseif (!Migrator::isEmpty($try)) {
                        $errors[] = 'The database "' . $db['name'] . '" already has tables. The installer only sets up an empty database, so it can never overwrite a site in use. Create a new database, or empty this one in phpMyAdmin if you are sure it holds nothing you need.';
                    }
                } catch (Exception $e) {
                    $errors[] = 'Could not connect with these details: ' . $e->getMessage();
                }
            }
            if (!$errors) {
                $text = credentials_text($db, bin2hex(random_bytes(32)));
                $target = INSTALL_ROOT . '/config/credentials.php';
                $fh = @fopen($target, 'x');
                $_SESSION['install_proof'] = db_proof($db);
                if ($fh !== false && fwrite($fh, $text) === strlen($text) && fclose($fh)) {
                    @chmod($target, 0640);
                    header('Location: install.php');
                    exit;
                }
                if ($fh !== false) {
                    @fclose($fh);
                    @unlink($target);
                }
                $pasteText = $text;
            }
        }

        if ($action === 'setup' && $state === 'setup') {
            foreach (array('institute', 'short', 'email', 'username', 'display') as $k) {
                $form[$k] = trim((string)($_POST[$k] ?? ''));
            }
            $password = (string)($_POST['password'] ?? '');

            // Whoever reaches this step must own the server: the browser
            // that wrote the login, or someone who knows the database password.
            $proved = isset($_SESSION['install_proof']) && hash_equals($_SESSION['install_proof'], db_proof($cred['db']));
            if (!$proved) {
                $typed = (string)($_POST['db_pass'] ?? '');
                $real = (string)$cred['db']['pass'];
                $proved = $real !== '' ? hash_equals($real, $typed) : is_local_request();
            }
            if (!$proved) {
                $errors[] = 'The database password is not right. Use the password from config/credentials.php.';
            }
            $len = function_exists('mb_strlen') ? mb_strlen($form['institute']) : strlen($form['institute']);
            if ($len < 2 || $len > 120) {
                $errors[] = 'Give the institute\'s name, 2 to 120 characters.';
            }
            if ($form['short'] === '' || strlen($form['short']) > 12) {
                $errors[] = 'Give a short name of up to 12 characters, for example its initials.';
            }
            if ($form['email'] !== '' && !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'The contact email does not look right.';
            }
            if (!preg_match('/^[A-Za-z0-9._@\-]{3,60}$/', $form['username'])) {
                $errors[] = 'Use 3 to 60 letters, digits, dots, dashes, underscores or @ for the username.';
            }
            if (strlen($password) < MIN_PASSWORD || strlen($password) > 72) {
                $errors[] = 'The password needs ' . MIN_PASSWORD . ' to 72 characters. This account controls the whole site.';
            } elseif ($password !== (string)($_POST['password_again'] ?? '')) {
                $errors[] = 'The two passwords are not the same.';
            }
            if (blocking(server_checks())) {
                $errors[] = 'Fix the server checks marked "Needs fixing" first.';
            }

            if (!$errors) {
                try {
                    Migrator::run($pdo, Migrator::files());

                    // 001 seeds a known "admin" account and 004 makes it the
                    // super admin; it becomes the owner's account here, so the
                    // public seed password never works on a client's site.
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $st = $pdo->prepare("UPDATE admin_users SET username = ?, display_name = ?, password_hash = ?, role = 'superadmin', is_active = 1 WHERE username = 'admin'");
                    $st->execute(array($form['username'], $form['display'] !== '' ? $form['display'] : null, $hash));
                    if ($st->rowCount() !== 1) {
                        $pdo->prepare("INSERT INTO admin_users (username, display_name, password_hash, role, is_active) VALUES (?, ?, ?, 'superadmin', 1)")
                            ->execute(array($form['username'], $form['display'] !== '' ? $form['display'] : null, $hash));
                    }

                    put_setting($pdo, 'institute_name', $form['institute']);
                    put_setting($pdo, 'brand_short', $form['short']);
                    put_setting($pdo, 'contact_email', $form['email']);
                    put_setting($pdo, 'site_address', site_address());
                    put_setting($pdo, 'installed_at', date('Y-m-d H:i:s'));
                    put_setting($pdo, 'installed_version', (string)require INSTALL_ROOT . '/config/version.php');

                    $_SESSION['install_done'] = $form['username'];
                    unset($_SESSION['install_proof']);
                    header('Location: install.php');
                    exit;
                } catch (Exception $e) {
                    $errors[] = 'Setting up the database stopped: ' . $e->getMessage()
                        . ' Empty the database in phpMyAdmin (select every table, Drop), fix the cause, and open this page again.';
                }
            }
        }

        if ($action === 'delete' && $state === 'installed') {
            if (@unlink(__FILE__)) {
                unset($_SESSION['install_done']);
                exit('<!doctype html><meta charset="utf-8"><title>Installer deleted</title><p style="font-family:system-ui,sans-serif;margin:40px">install.php has been deleted. <a href="super/login.php">Go to the super admin sign-in</a>.</p>');
            }
            $errors[] = 'The server would not let the page delete itself. Delete install.php in File Manager.';
        }
    }
}

$checks = server_checks();
$blocked = blocking($checks);
$needsProof = $state === 'setup'
    && !(isset($_SESSION['install_proof']) && hash_equals($_SESSION['install_proof'], db_proof($cred['db'])));
$version = (string)require INSTALL_ROOT . '/config/version.php';
$done = $state === 'installed' && !empty($_SESSION['install_done']);
if ($state === 'installed' && !$done) {
    http_response_code(403);
}
$token = $_SESSION['install_csrf'];
$phpBin = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Install the app</title>
<link rel="stylesheet" href="assets/css/tokens.css">
<style>
    body { margin: 0; background: var(--surface-page); color: var(--text-primary); font: 15px/1.55 system-ui, -apple-system, "Segoe UI", sans-serif; }
    .wrap { max-width: 760px; margin: 0 auto; padding: 32px 16px 64px; }
    h1 { font-size: 1.6rem; margin: 0 0 4px; }
    h2 { font-size: 1.1rem; margin: 0 0 12px; }
    .sub { color: var(--text-secondary); margin: 0 0 24px; }
    .card { background: var(--surface-raised); border: 1px solid var(--border); border-radius: 10px; padding: 20px; margin-bottom: 20px; }
    .steps { display: flex; gap: 8px; flex-wrap: wrap; margin: 0 0 20px; padding: 0; list-style: none; font-size: 0.85rem; }
    .steps li { padding: 4px 10px; border-radius: 999px; background: var(--surface-sunken); color: var(--text-muted); }
    .steps li.on { background: var(--accent-soft); color: var(--accent); font-weight: 600; }
    .steps li.done { color: var(--state-success); }
    table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
    td { padding: 7px 6px; border-top: 1px solid var(--border); vertical-align: top; }
    td.state { width: 108px; font-weight: 600; white-space: nowrap; }
    .ok { color: var(--state-success); } .warn { color: var(--state-warning); } .fail { color: var(--state-danger); }
    .note { color: var(--text-secondary); }
    label { display: block; font-weight: 600; margin: 14px 0 4px; font-size: 0.9rem; }
    input[type=text], input[type=password], input[type=email], textarea { width: 100%; box-sizing: border-box; padding: 9px 10px; border: 1px solid var(--border); border-radius: 8px; background: var(--surface-raised); color: var(--text-primary); font: inherit; }
    input:focus, textarea:focus { outline: 2px solid var(--focus-ring); outline-offset: 1px; }
    textarea { font-family: ui-monospace, Consolas, monospace; font-size: 0.8rem; min-height: 300px; }
    .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0 16px; }
    .grid > * { min-width: 0; }
    @media (max-width: 600px) { .grid { grid-template-columns: 1fr; } }
    .hint { color: var(--text-muted); font-size: 0.82rem; margin: 4px 0 0; }
    .btn { display: inline-block; margin-top: 18px; padding: 10px 18px; border: 0; border-radius: 8px; background: var(--accent); color: var(--text-on-accent); font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; }
    .btn:hover { background: var(--accent-hover); }
    .btn[disabled] { opacity: 0.5; cursor: not-allowed; }
    .btn-quiet { background: var(--surface-sunken); color: var(--text-primary); }
    .btn-quiet:hover { background: var(--border); }
    .msg { padding: 12px 14px; border-radius: 8px; margin-bottom: 16px; }
    .msg-error { background: var(--state-danger-soft); color: var(--state-danger); }
    .msg-ok { background: var(--state-success-soft); color: var(--state-success); }
    .msg-warn { background: var(--state-warning-soft); color: var(--state-warning); }
    code { background: var(--surface-sunken); padding: 1px 5px; border-radius: 4px; font-size: 0.85em; word-break: break-all; }
    ol.todo li { margin-bottom: 10px; }
    fieldset { border: 0; padding: 0; margin: 0 0 8px; }
    legend { font-weight: 700; padding: 0; margin: 10px 0 0; }
</style>
</head>
<body>
<div class="wrap">
    <h1>Install the app</h1>
    <p class="sub">Version <?= h($version) ?>. This page sets up a new copy on an empty database.</p>

    <?php if ($state !== 'installed'): ?>
        <ol class="steps" aria-label="Steps">
            <li class="<?= $state === 'credentials' || $state === 'broken' ? 'on' : 'done' ?>">1. Database login</li>
            <li class="<?= $state === 'setup' ? 'on' : '' ?>">2. Institute and owner</li>
            <li>3. Done</li>
        </ol>
    <?php endif; ?>

    <?php foreach ($errors as $err): ?>
        <div class="msg msg-error" role="alert"><?= h($err) ?></div>
    <?php endforeach; ?>

    <?php if ($state === 'installed' && $done): ?>
        <div class="card">
            <div class="msg msg-ok">The site is installed. The super admin account <strong><?= h($_SESSION['install_done']) ?></strong> is ready.</div>
            <h2>What to do now</h2>
            <ol class="todo">
                <li><strong>Delete this installer.</strong> The button below does it; if it cannot, delete <code>install.php</code> in File Manager.</li>
                <li>Sign in at <a href="super/login.php">super/login.php</a> (the super admin's own door; admins and editors use <code>login.php</code>).</li>
                <li>In <strong>Site profile</strong>: choose what kind of institute this is (JEE/NEET, school, government exams...). It sets up the subjects and courses.</li>
                <li>In <strong>App details</strong>: logo, phone, WhatsApp, address and the Grievance Officer. In <strong>Sign-in &amp; email</strong>: outgoing email.</li>
                <li>Add the client's admin under <strong>Admins</strong>, and set staff limits if the package has them.</li>
                <li>Add two cron jobs in the hosting panel (Advanced, Cron Jobs):
                    <p class="hint">Every night: <code><?= h($phpBin . ' ' . INSTALL_ROOT . '/cron/backup.php') ?></code></p>
                    <p class="hint">Every five minutes: <code><?= h($phpBin . ' ' . INSTALL_ROOT . '/cron/mail.php') ?></code></p>
                    <p class="hint">If the panel shows a different PHP path, use that one.</p>
                </li>
            </ol>
            <form method="post" action="install.php">
                <input type="hidden" name="_csrf" value="<?= h($token) ?>">
                <input type="hidden" name="action" value="delete">
                <button type="submit" class="btn">Delete install.php now</button>
                <a class="btn btn-quiet" href="super/login.php">Go to sign-in</a>
            </form>
        </div>

    <?php elseif ($state === 'installed'): ?>
        <div class="card">
            <div class="msg msg-warn">This site is already installed, so the installer does nothing. Delete <code>install.php</code> from the server.</div>
            <form method="post" action="install.php">
                <input type="hidden" name="_csrf" value="<?= h($token) ?>">
                <input type="hidden" name="action" value="delete">
                <button type="submit" class="btn btn-quiet">Delete install.php</button>
            </form>
        </div>

    <?php else: ?>
        <div class="card">
            <h2>Server check</h2>
            <?php if ($blocked): ?>
                <div class="msg msg-error">Something marked "Needs fixing" must be put right before the site can be installed.</div>
            <?php endif; ?>
            <table>
                <?php foreach ($checks as $c): ?>
                    <tr>
                        <td class="state <?= h($c[1]) ?>"><?= $c[1] === 'ok' ? '&#10003; Fine' : ($c[1] === 'warn' ? '! Optional' : '&#10007; Needs fixing') ?></td>
                        <td><strong><?= h($c[0]) ?></strong><br><span class="note"><?= h($c[2]) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>

        <?php if ($state === 'broken'): ?>
            <div class="card">
                <h2>1. Database login</h2>
                <div class="msg msg-error"><?= h($dbError) ?></div>
                <p>The installer does not overwrite an existing <code><?= h(basename($credPath)) ?></code>. Correct the database details in that file with File Manager, or delete the file and open this page again to enter them here.</p>
            </div>

        <?php elseif ($state === 'credentials' && $pasteText !== ''): ?>
            <div class="card">
                <h2>1. Database login</h2>
                <div class="msg msg-warn">The login works, but the server would not let this page write <code>config/credentials.php</code>.</div>
                <p>In File Manager, create the file <code>config/credentials.php</code>, paste this text into it and save. Then open this page again. Keep a private copy: the app key in it cannot be made again.</p>
                <textarea readonly onclick="this.select()"><?= h($pasteText) ?></textarea>
                <a class="btn" href="install.php">I have saved it, continue</a>
            </div>

        <?php elseif ($state === 'credentials'): ?>
            <div class="card">
                <h2>1. Database login</h2>
                <p class="note">Create an empty MariaDB database and a user for it in the hosting panel (on Hostinger: Databases, Management), then enter them here.</p>
                <form method="post" action="install.php" autocomplete="off">
                    <input type="hidden" name="_csrf" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="credentials">
                    <div class="grid">
                        <div>
                            <label for="db_host">Host</label>
                            <input type="text" id="db_host" name="db_host" value="<?= h($form['host']) ?>" required>
                            <p class="hint">Usually <code>localhost</code>.</p>
                        </div>
                        <div>
                            <label for="db_name">Database name</label>
                            <input type="text" id="db_name" name="db_name" value="<?= h($form['name']) ?>" required>
                        </div>
                        <div>
                            <label for="db_user">Database user</label>
                            <input type="text" id="db_user" name="db_user" value="<?= h($form['user']) ?>" required>
                        </div>
                        <div>
                            <label for="db_pass">Database password</label>
                            <input type="password" id="db_pass" name="db_pass" autocomplete="new-password">
                        </div>
                    </div>
                    <p class="hint">The page tests the login, makes a random app key and writes <code>config/credentials.php</code>.</p>
                    <button type="submit" class="btn" <?= $blocked ? 'disabled' : '' ?>>Test and save</button>
                </form>
            </div>

        <?php else: ?>
            <div class="card">
                <h2>2. Institute and owner</h2>
                <p class="note">The database connects and is empty. This step builds every table and makes the super admin account, which is yours.</p>
                <form method="post" action="install.php" autocomplete="off">
                    <input type="hidden" name="_csrf" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="setup">
                    <fieldset>
                        <legend>The institute</legend>
                        <div class="grid">
                            <div>
                                <label for="institute">Name</label>
                                <input type="text" id="institute" name="institute" value="<?= h($form['institute']) ?>" maxlength="120" required>
                                <p class="hint">Shown on every page and email. Changeable later.</p>
                            </div>
                            <div>
                                <label for="short">Short name</label>
                                <input type="text" id="short" name="short" value="<?= h($form['short']) ?>" maxlength="12" required>
                                <p class="hint">Initials, for small spaces.</p>
                            </div>
                            <div>
                                <label for="email">Contact email</label>
                                <input type="email" id="email" name="email" value="<?= h($form['email']) ?>">
                                <p class="hint">Optional.</p>
                            </div>
                        </div>
                    </fieldset>
                    <fieldset>
                        <legend>Super admin account</legend>
                        <div class="grid">
                            <div>
                                <label for="username">Username</label>
                                <input type="text" id="username" name="username" value="<?= h($form['username']) ?>" required>
                            </div>
                            <div>
                                <label for="display">Display name</label>
                                <input type="text" id="display" name="display" value="<?= h($form['display']) ?>">
                                <p class="hint">Optional.</p>
                            </div>
                            <div>
                                <label for="password">Password</label>
                                <input type="password" id="password" name="password" minlength="<?= MIN_PASSWORD ?>" maxlength="72" autocomplete="new-password" required>
                                <p class="hint">At least <?= MIN_PASSWORD ?> characters.</p>
                            </div>
                            <div>
                                <label for="password_again">Password again</label>
                                <input type="password" id="password_again" name="password_again" maxlength="72" autocomplete="new-password" required>
                            </div>
                        </div>
                    </fieldset>
                    <?php if ($needsProof): ?>
                        <fieldset>
                            <legend>Prove you own this server</legend>
                            <label for="proof">Database password</label>
                            <input type="password" id="proof" name="db_pass" autocomplete="off">
                            <p class="hint">The one in <code><?= h(basename($credPath)) ?></code>. Asked because this browser did not enter the login itself.</p>
                        </fieldset>
                    <?php endif; ?>
                    <button type="submit" class="btn" <?= $blocked ? 'disabled' : '' ?>>Install</button>
                    <p class="hint">Takes a few seconds. The page address becomes the site address for emails: <code><?= h(site_address()) ?></code></p>
                </form>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
</body>
</html>
