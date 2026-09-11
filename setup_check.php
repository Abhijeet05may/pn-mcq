<?php
/**
 * First-run check page for Hostinger deployment.
 * Delete this file immediately after ensuring all checks pass.
 */

declare(strict_types=1);

function check_status(bool $condition, string $msg_ok, string $msg_fail): string {
    if ($condition) {
        return '<span style="color: green;">✓ ' . htmlspecialchars($msg_ok) . '</span>';
    } else {
        return '<span style="color: red;">✗ ' . htmlspecialchars($msg_fail) . '</span>';
    }
}

$checks = [];

// 1. PHP Version
$php_ok = version_compare(PHP_VERSION, '8.0.0', '>=');
$checks['PHP Version'] = check_status($php_ok, 'PHP ' . PHP_VERSION, 'PHP ' . PHP_VERSION . ' (Needs 8.0+)');

// 2. Extensions
$exts = ['zip', 'dom', 'mbstring', 'gd', 'pdo_mysql'];
foreach ($exts as $ext) {
    $loaded = extension_loaded($ext);
    $checks["Extension: $ext"] = check_status($loaded, 'Loaded', 'Missing');
}

// 2.5 Imagick & Vector Formats
// Imagick with EMF/WMF is what turns a Word drawing into something a
// browser can show. The extension loading is not the question — a
// Windows build can load and still have no EMF coder, in which case
// every drawing imports flagged and nobody knows why.
$imagick = extension_loaded('imagick');
$checks['Extension: imagick'] = check_status($imagick, 'Loaded', 'Missing (Vector drawings will not import)');

$formats = $imagick ? (new Imagick())->queryFormats() : [];
$checks['Imagick Coder: EMF'] = check_status(in_array('EMF', $formats) || in_array('emf', $formats), 'Supported', 'Missing (Word drawings will fail to import)');
$checks['Imagick Coder: WMF'] = check_status(in_array('WMF', $formats) || in_array('wmf', $formats), 'Supported', 'Missing (Word drawings will fail to import)');

// 3. Writable folders
$folders = ['uploads', 'uploads/questions', 'uploads/solutions', 'uploads/options', 'uploads/passages', 'uploads/temp'];
foreach ($folders as $f) {
    $path = __DIR__ . '/' . $f;
    $writable = is_dir($path) && is_writable($path);
    $checks["Directory: $f"] = check_status($writable, 'Writable', 'Not Writable or Missing');
}

// 4. Config & Database
$cred_file = __DIR__ . '/config/credentials.php';
$cred_readable = is_readable($cred_file);
$checks['config/credentials.php'] = check_status($cred_readable, 'Readable', 'Missing or unreadable (Did you copy credentials.sample.php?)');

$db_msg_ok = 'Connected';
$db_msg_fail = 'Failed';
$db_ok = false;
if ($cred_readable) {
    $cred = require $cred_file;
    if (isset($cred['db'])) {
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $cred['db']['host'], $cred['db']['name'], $cred['db']['charset'] ?? 'utf8mb4');
        try {
            $pdo = new PDO($dsn, $cred['db']['user'], $cred['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $db_ok = true;
            
            // 7. Seeded admin check
            $stmt = $pdo->query("SELECT password_hash FROM admin_users WHERE username = 'admin' LIMIT 1");
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $is_changeme = password_verify('changeme', $row['password_hash']);
                $checks['Admin Password'] = check_status(!$is_changeme, 'Changed from default', 'WARNING: Admin password is still "changeme"!');
            } else {
                $checks['Admin Password'] = check_status(false, '', 'Admin user not found. Did you run the schema migration?');
            }

        } catch (PDOException $e) {
            $db_msg_fail = 'Connection failed: ' . $e->getMessage();
        }
    }
}
$checks['Database Connection'] = check_status($db_ok, $db_msg_ok, $db_msg_fail);

// 5. KaTeX
$katex = __DIR__ . '/assets/vendor/katex/katex.min.js';
$checks['KaTeX Library'] = check_status(file_exists($katex), 'Found', 'Missing (Did you upload assets/vendor/katex?)');

// 6. INI limits
$limits = ['upload_max_filesize', 'post_max_size', 'max_execution_time', 'memory_limit'];
$limit_html = '<ul>';
foreach ($limits as $l) {
    $val = ini_get($l);
    $limit_html .= '<li>' . htmlspecialchars($l) . ': <strong>' . htmlspecialchars($val !== false ? $val : 'unknown') . '</strong></li>';
}
$limit_html .= '</ul>';

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Setup Check</title>
<style>
    body { font-family: system-ui, sans-serif; max-width: 800px; margin: 40px auto; line-height: 1.6; color: #333; }
    h1 { border-bottom: 2px solid #eee; padding-bottom: 10px; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
    th, td { padding: 10px; border: 1px solid #ddd; text-align: left; }
    th { background: #f9f9f9; width: 40%; }
</style>
</head>
<body>

<h1>Deployment Setup Check</h1>

<p>Delete this file (<code>setup_check.php</code>) immediately after you have verified these checks.</p>

<table>
    <tbody>
        <?php foreach ($checks as $name => $result): ?>
        <tr>
            <th><?= htmlspecialchars($name) ?></th>
            <td><?= $result ?></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<h2>PHP Configuration Limits</h2>
<p>Ensure these are high enough for large imports (e.g. <code>post_max_size</code> &gt; <code>upload_max_filesize</code>, memory limit at least 128M, execution time 60s+).</p>
<?= $limit_html ?>

</body>
</html>
