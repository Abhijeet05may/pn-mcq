<?php
/**
 * Re-syncs the standalone Question Checker's copied files from this
 * app's own lib/ and assets/, so a DocxParser (or RichText,
 * ImageExtractor, OmmlToLatex, Helpers) fix made here reaches the
 * checker without ever hand-editing a second copy.
 *
 * Run after any change to those files:
 *     php tools/build_checker_package.php
 *
 * The checker package itself (bootstrap.php, index.php, run.bat, the
 * bundled php/ runtime) is not part of this app's own code and is
 * never touched by this script — only the five files it copies.
 */
declare(strict_types=1);

$src = dirname(__DIR__);
$dst = (string)($argv[1] ?? dirname($src) . '/question-checker');

if (!is_dir($dst)) {
    fwrite(STDERR, "Checker package not found at: $dst\n"
        . "Pass its folder as the first argument if it lives somewhere else.\n");
    exit(1);
}

// EmfToSvg and SvgSanitizer: the checker's PHP has no Imagick, so Word's
// EMF figures reach it only as SVG.
$libFiles = ['DocxParser.php', 'RichText.php', 'ImageExtractor.php', 'OmmlToLatex.php', 'Helpers.php', 'EmfToSvg.php', 'SvgSanitizer.php'];
foreach ($libFiles as $name) {
    $from = "$src/lib/$name";
    $to = "$dst/lib/$name";
    if (!is_file($from)) {
        fwrite(STDERR, "Missing in this app: lib/$name\n");
        exit(1);
    }
    copy($from, $to);
    echo "lib/$name\n";
}

$katexFiles = [
    'katex.min.css', 'katex.min.js', 'contrib/auto-render.min.js',
];
foreach ($katexFiles as $rel) {
    $from = "$src/assets/vendor/katex/$rel";
    $to = "$dst/assets/vendor/katex/$rel";
    if (!is_file($from)) {
        continue; // KaTeX itself hasn't changed; nothing to re-sync.
    }
    @mkdir(dirname($to), 0755, true);
    copy($from, $to);
    echo "assets/vendor/katex/$rel\n";
}
foreach (glob("$src/assets/vendor/katex/fonts/*") ?: [] as $font) {
    copy($font, "$dst/assets/vendor/katex/fonts/" . basename($font));
}
echo "fonts/ (" . count(glob("$src/assets/vendor/katex/fonts/*") ?: []) . " files)\n";

echo "\nDone. The checker package at $dst now matches this app's lib/.\n";
