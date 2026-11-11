<?php

/**
 * Temporary. Delete after use.
 *
 * The parser's image path reads correctly on inspection, and the
 * database has no images from this chapter. This runs the real
 * extractor against the real file and says which of the two is true:
 * nothing was found, or something was found and thrown away later.
 *
 * Put the .docx beside this file and open:
 *   /pn-mcq/tools/image_probe.php?f=01__Units_and_Dimensions_Easy.docx
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_QBANK);

header('Content-Type: text/plain; charset=utf-8');

$name = basename((string)($_GET['f'] ?? ''));
$path = __DIR__ . '/' . $name;

if ($name === '' || !is_file($path)) {
    exit("Put the .docx in tools/ and pass ?f=filename.docx\n");
}

echo "file: $name\n";
echo "size: " . filesize($path) . "\n\n";

$zip = new ZipArchive();
if ($zip->open($path) !== true) {
    exit("Could not open as a .docx\n");
}

// ---- what is in the archive -------------------------------------
echo "=== word/media ===\n";
$media = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $n = $zip->getNameIndex($i);
    if (str_starts_with($n, 'word/media/')) {
        $media[] = $n;
    }
}
foreach ($media as $m) {
    echo '  ' . $m . '  ' . $zip->statName($m)['size'] . " bytes\n";
}
echo '  total: ' . count($media) . "\n\n";

// ---- what the document references --------------------------------
$xml = $zip->getFromName('word/document.xml');
preg_match_all('/r:embed="([^"]+)"/', $xml, $m);
$embeds = array_values(array_unique($m[1]));
echo "=== r:embed ids in document.xml: " . count($embeds) . " ===\n";

$rels = $zip->getFromName('word/_rels/document.xml.rels');
preg_match_all('/Id="([^"]+)"[^>]*Target="([^"]+)"/', $rels, $r, PREG_SET_ORDER);
$map = [];
foreach ($r as $row) {
    $map[$row[1]] = $row[2];
}

// ---- run the real extractor --------------------------------------
//
// This is the part that matters. Everything above is description; this
// is the code the importer actually uses, against the file that
// actually failed.
echo "\n=== ImageExtractor::extract() on each id ===\n";

$token = 'probe_' . bin2hex(random_bytes(4));
try {
    $ex = new ImageExtractor($zip, $token);
} catch (Throwable $e) {
    exit('ImageExtractor could not start: ' . $e->getMessage() . "\n"
        . "That is almost certainly uploads/temp not being writable.\n");
}

$ok = 0;
foreach ($embeds as $id) {
    $target = $map[$id] ?? '(no relationship)';
    $got    = $ex->extract($id);

    if ($got === null) {
        printf("  %-8s -> %-26s FAILED\n", $id, $target);
    } else {
        $ok++;
        $abs  = APP_ROOT . '/' . $got['path'];
        $size = is_file($abs) ? filesize($abs) : 0;
        printf(
            "  %-8s -> %-26s ok  %s  %d bytes%s\n",
            $id,
            $target,
            basename($got['path']),
            $size,
            $got['note'] ? '  NOTE: ' . $got['note'] : ''
        );
    }
}

echo "\n$ok of " . count($embeds) . " extracted.\n";

$zip->close();

echo "\n=== environment ===\n";
echo 'imagick loaded: ' . (extension_loaded('imagick') ? 'yes' : 'no') . "\n";
if (extension_loaded('imagick')) {
    $f = (new Imagick())->queryFormats();
    echo '  EMF: ' . (in_array('EMF', $f, true) ? 'yes' : 'no') . "\n";
    echo '  WMF: ' . (in_array('WMF', $f, true) ? 'yes' : 'no') . "\n";
}
echo 'uploads/temp writable: '
    . (is_writable(UPLOAD_DIR . '/temp') ? 'yes' : 'NO — this alone would explain it') . "\n";
echo 'ALLOWED_IMAGE_EXT: ' . implode(', ', ALLOWED_IMAGE_EXT) . "\n";

ImageExtractor::discard($token);
echo "\nStaging cleaned up. Delete this file when you are done.\n";
