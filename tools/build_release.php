<?php
// Builds the zip that goes onto a client's server: the app and nothing
// else. Extract it into the site's folder and open install.php (new
// client) or pn_db_update.php (update; that file is uploaded by hand,
// it is never in the zip). See INSTALL.md.
//
//     php tools/build_release.php [--out=path/to/file.zip]
//
// Default output: ../pn-mcq-releases/pn-mcq-<version>.zip, outside the app
// folder so it is never uploaded with it or committed.
//
// What goes in is an allowlist, so nothing private slips in by being new:
// a top-level folder not named below is left out and reported, and must
// be added here (or to SKIP_DIRS) on purpose. Never in the zip: .git,
// tools/, credentials, the one-off pn_*.php pages, logs, uploaded
// pictures, Word files, dumps, notes.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "The zip extension is not loaded.\n");
    exit(1);
}

const APP_DIRS = ['admin', 'assets', 'blog', 'courses', 'cron', 'demo', 'includes', 'lib', 'migrations', 'pay', 'qbank', 'student', 'super', 'sync', 'teacher', 'parent', 'hooks', 'tutor'];
// Folders the app writes to: only their guard files travel.
const GUARDED_DIRS = ['logs', 'uploads'];
const UPLOAD_SUBDIRS = ['questions', 'solutions', 'options', 'passages', 'branding', 'temp', 'posters', 'blog', 'notes', 'notes_thumbs', 'staff', 'homework', 'answers', 'tutors', 'doubts', 'students', 'documents', 'chat', 'ledger', 'applications', 'tickets', 'class_notes'];
const CONFIG_FILES = ['config.php', 'version.php', '.htaccess', 'credentials.sample.php'];
const ROOT_DOCS = ['CHANGELOG.md', 'INSTALL.md'];
// Known and deliberately left out.
const SKIP_DIRS = ['.git', '.kilo', '.vscode', '.idea', '.claude', 'tools', 'docs', 'node_modules'];
const SKIP_ROOT_PHP = ['pn_db_update.php', 'pn_check.php', 'pn_server_check.php', 'setup_check.php'];
const SKIP_NAMES = '/(\.log|\.bak|\.orig|\.swp|~)$|^(Thumbs\.db|desktop\.ini|\.DS_Store)$/i';

$root = dirname(__DIR__);
$version = (string)require $root . '/config/version.php';
$out = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $out = substr($arg, 6);
    }
}
$out ??= dirname($root) . '/pn-mcq-releases/pn-mcq-' . $version . '.zip';
$outReal = str_replace('\\', '/', $out);
if (str_starts_with($outReal, str_replace('\\', '/', $root) . '/')) {
    fwrite(STDERR, "Write the zip outside the app folder, or it would be uploaded with the app.\n");
    exit(1);
}

if (!is_file($root . '/assets/vendor/katex/katex.min.js')) {
    fwrite(STDERR, "assets/vendor/katex is missing (it is not in Git). Copy it in before building.\n");
    exit(1);
}
if (!is_file($root . '/assets/vendor/pdfjs/pdf.min.js') || !is_file($root . '/assets/vendor/pdfjs/pdf.worker.min.js')) {
    fwrite(STDERR, "assets/vendor/pdfjs is missing (it is not in Git): pdf.min.js and pdf.worker.min.js of PDF.js 3.11.174. Copy them in before building.\n");
    exit(1);
}

$files = [];   // path in zip => path on disk
$emptyDirs = [];
$unknown = [];

$walk = static function (string $rel) use (&$walk, &$files, $root): void {
    foreach (scandir($root . '/' . $rel) ?: [] as $name) {
        if ($name === '.' || $name === '..' || preg_match(SKIP_NAMES, $name)) {
            continue;
        }
        $path = $rel . '/' . $name;
        if (is_dir($root . '/' . $path)) {
            $walk($path);
        } else {
            $files[$path] = $root . '/' . $path;
        }
    }
};

foreach (scandir($root) ?: [] as $name) {
    if ($name === '.' || $name === '..') {
        continue;
    }
    $full = $root . '/' . $name;
    if (is_dir($full)) {
        if (in_array($name, APP_DIRS, true)) {
            $walk($name);
        } elseif ($name === 'config') {
            foreach (CONFIG_FILES as $f) {
                if (is_file("$full/$f")) {
                    $files["config/$f"] = "$full/$f";
                }
            }
        } elseif (in_array($name, GUARDED_DIRS, true)) {
            foreach (['.htaccess', 'index.html'] as $g) {
                if (is_file("$full/$g")) {
                    $files["$name/$g"] = "$full/$g";
                }
            }
            if ($name === 'uploads') {
                foreach (UPLOAD_SUBDIRS as $sub) {
                    $found = false;
                    foreach (['.htaccess', 'index.html'] as $g) {
                        if (is_file("$full/$sub/$g")) {
                            $files["uploads/$sub/$g"] = "$full/$sub/$g";
                            $found = true;
                        }
                    }
                    if (!$found) {
                        $emptyDirs[] = "uploads/$sub";
                    }
                }
            }
        } elseif (!in_array($name, SKIP_DIRS, true)) {
            $unknown[] = $name . '/';
        }
        continue;
    }
    if ($name === '.htaccess' || in_array($name, ROOT_DOCS, true)) {
        $files[$name] = $full;
    } elseif (str_ends_with($name, '.php') && !in_array($name, SKIP_ROOT_PHP, true)) {
        $files[$name] = $full;
    }
}

// Belt and braces: whatever the lists say, these never ship.
foreach (array_keys($files) as $path) {
    if (preg_match('#(^|/)credentials(\.local|\.local\.real)?\.php$#', $path)
        || preg_match('#^(tools|\.git)/#', $path)
        || preg_match('#\.(docx|zip)$#i', $path)
        || (preg_match('#\.sql$#i', $path) && !preg_match('#^migrations/[^/]+\.sql$#', $path))) {
        fwrite(STDERR, "Refusing to build: $path would have been included.\n");
        exit(1);
    }
}

ksort($files);
@mkdir(dirname($out), 0755, true);
@unlink($out);
$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    fwrite(STDERR, "Cannot write $out\n");
    exit(1);
}
foreach ($files as $inZip => $disk) {
    $zip->addFile($disk, $inZip);
}
foreach ($emptyDirs as $d) {
    $zip->addEmptyDir($d);
}
$zip->addFromString('RELEASE.md', "Version $version\nBuilt " . date('j M Y, H:i') . "\n" . count($files) . " files\n\n"
    . "New client: extract here, open install.php in a browser.\nUpdate: extract over the old files, then run pn_db_update.php.\nSee INSTALL.md.\n");
$zip->close();

echo "Version $version: " . count($files) . " files, " . round(filesize($out) / 1048576, 1) . " MB\n$out\n";
if ($unknown) {
    echo "\nLeft out, not on any list (add to APP_DIRS or SKIP_DIRS in this file): " . implode(', ', $unknown) . "\n";
}
