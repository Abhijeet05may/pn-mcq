<?php
// EMF figures as SVG (lib/EmfToSvg.php) where Imagick cannot read EMF:
// the real DPP figures convert and pass SvgSanitizer; a bitmap, rubbish
// or a record it cannot draw gives null; a hand-made EMF lands where it
// should; and with Imagick switched off, DPP-10 imports with its
// figures as SVG that move into the bank like any picture.
//
//     php tools/test_emf_svg.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . substr($detail, 0, 300)) . "\n";
}

/** A minimal EMF: a header, the given records, and EOF. */
function emf(string $records): string
{
    $header = pack('VV', 1, 108) . pack('l4', 0, 0, 99, 99) . pack('l4', 0, 0, 2645, 2645)
        . pack('V', 0x464D4520) . str_repeat("\0", 28) . pack('l2', 1024, 768) . pack('l2', 270, 203) . str_repeat("\0", 20);
    return $header . $records . pack('VVVVV', 14, 20, 0, 0, 20);
}

// ---- the real figures -------------------------------------------------
$converted = 0;
$logoNull = 0;
foreach (['DPP-10.docx', 'DPP-10 SOLUTION.docx'] as $docx) {
    $path = APP_ROOT . '/' . $docx;
    if (!is_file($path)) {
        echo "skip: $docx is not here\n";
        continue;
    }
    $zip = new ZipArchive();
    $zip->open($path);
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = $zip->getNameIndex($i);
        if (!preg_match('/\.emf$/i', $n)) {
            continue;
        }
        $data = $zip->getFromIndex($i);
        $svg = EmfToSvg::convert($data);
        if (strlen($data) > 1000000) {
            $logoNull += $svg === null ? 1 : 0; // the header logo is a bitmap
            continue;
        }
        if ($svg !== null && SvgSanitizer::clean($svg) !== null && str_contains($svg, '<path') && str_contains($svg, '<text')) {
            $converted++;
        } else {
            check("$docx $n converts", false, $svg === null ? 'null' : 'not clean');
        }
    }
}
if (is_file(APP_ROOT . '/DPP-10.docx')) {
    check('every DPP-10 figure becomes a clean SVG with lines and labels', $converted === 9, (string)$converted);
    check('the bitmap logo is left alone, not drawn wrong', $logoNull === 2, (string)$logoNull);
}

// ---- hand-made ----------------------------------------------------------
$line = pack('V2', 87, 28 + 8) . pack('l4', 0, 0, 99, 99) . pack('V', 2) . pack('s4', 0, 0, 99, 99);
$svg = EmfToSvg::convert(emf($line));
check('a polyline from corner to corner', $svg !== null && preg_match('/<path d="M0[ ,]0l[\d.]+ [\d.]+"/', $svg) === 1, (string)$svg);
check('the size follows the reference device', $svg !== null && str_contains($svg, 'viewBox="0 0 '), (string)$svg);

$arc = pack('V2', 45, 40) . pack('l4', 0, 0, 50, 50) . pack('l4', 0, 0, 50, 50);
check('a record it cannot draw (an arc) gives null', EmfToSvg::convert(emf($line . $arc)) === null);
check('rubbish gives null', EmfToSvg::convert('not an emf at all') === null && EmfToSvg::convert(str_repeat("\0", 200)) === null);
$cut = substr(emf($line), 0, 120);
check('a cut-off file gives null', EmfToSvg::convert($cut) === null);
$text = pack('V2', 84, 76 + 4) . pack('l4', 0, 0, 99, 99) . pack('V', 1) . pack('g2', 1.0, 1.0) . pack('l2', 10, 20)
    . pack('V3', 2, 76, 0) . pack('l4', 0, 0, 99, 99) . pack('V', 0) . mb_convert_encoding('<b', 'UTF-16LE', 'UTF-8');
$svg = EmfToSvg::convert(emf($text));
check('a label is text, escaped', $svg !== null && str_contains($svg, '>&lt;b</text>') && SvgSanitizer::clean($svg) !== null, (string)$svg);

// ---- through the importer, as on a machine without Imagick ----------------
if (is_file(APP_ROOT . '/DPP-10.docx')) {
    ImageExtractor::$useImagick = false;
    $token = bin2hex(random_bytes(8));
    $moved = [];
    try {
        $p = new DocxParser($token);
        $qs = DocxParser::mergeAnswers($p->parseQuestions(APP_ROOT . '/DPP-10.docx', 'easy'), $p->parseAnswers(APP_ROOT . '/DPP-10 SOLUTION.docx'));
        $issues = array_sum(array_map(static fn($q) => count($q['issues']), $qs));
        check('DPP-10 imports with no question needing a look', count($qs) === 20 && $issues === 0, "questions " . count($qs) . ", issues $issues");
        $svgOpts = 0;
        $svgMarks = [];
        foreach ($qs as $q) {
            for ($o = 1; $o <= MAX_OPTIONS; $o++) {
                $svgOpts += str_ends_with((string)($q["option{$o}_image"] ?? ''), '.svg') ? 1 : 0;
            }
            foreach (RichText::images($q['solution'] ?? '') as $m) {
                if (str_ends_with($m['path'], '.svg')) {
                    $svgMarks[] = $m['path'];
                }
            }
        }
        check('picture options arrive as SVG', $svgOpts === 8, (string)$svgOpts);
        check('figures in the worked solutions arrive as SVG', count($svgMarks) === 2, json_encode($svgMarks));
        check('a staged SVG counts as a picture a browser can draw', $svgMarks && ImageExtractor::isDrawable(APP_ROOT . '/' . $svgMarks[0]));
        $lost = false;
        $text = ImageExtractor::promoteMarkers('Solution [[img:' . ($svgMarks[0] ?? '') . ']]', $token, 'solutions', $lost, $moved);
        check('an SVG marker moves into the bank', !$lost && preg_match('#\[\[img:uploads/solutions/\d{8}_[a-f0-9]{16}\.svg\]\]#', $text) === 1, $text);
        $bad = APP_ROOT . '/uploads/temp/' . $token . '/0123456789abcdef.svg';
        file_put_contents($bad, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script>');
        check('an SVG the sanitizer refuses is not a picture', !ImageExtractor::isDrawable($bad));
    } catch (Throwable $e) {
        check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    } finally {
        ImageExtractor::$useImagick = true;
        ImageExtractor::discard($token);
        foreach ($moved as $final) {
            @unlink(APP_ROOT . '/' . $final);
        }
    }
}

echo "\n$pass passed, $fail failed\n";
