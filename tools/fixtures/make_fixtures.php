<?php
// Builds tools/fixtures/paper.docx and key.docx: Word files with pictures
// between lines, tables (merged cells, equations, a picture in a cell, a
// table inside a table) and options laid out as a table.
//     php tools/fixtures/make_fixtures.php
const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

function p(string $inner, bool $numbered = false): string
{
    $pr = $numbered ? '<w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr>' : '';
    return "<w:p>$pr$inner</w:p>";
}
function r(string $text, bool $bold = false): string
{
    $rpr = $bold ? '<w:rPr><w:b/></w:rPr>' : '';
    return '<w:r>' . $rpr . '<w:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1) . '</w:t></w:r>';
}
function frac(string $a, string $b): string
{
    return "<m:oMath><m:f><m:num><m:r><m:t>$a</m:t></m:r></m:num><m:den><m:r><m:t>$b</m:t></m:r></m:den></m:f></m:oMath>";
}
function img(string $rid): string
{
    return '<w:r><w:drawing><wp:inline><wp:extent cx="914400" cy="914400"/><wp:docPr id="1" name="p"/><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
        . '<pic:pic><pic:blipFill><a:blip r:embed="' . $rid . '"/></pic:blipFill></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
}
/** @param array<int,array<int,string|array>> $rows cell = inner paragraphs xml, or [xml, tcPr xml] */
function tbl(array $rows, bool $headerRow = false): string
{
    $x = '<w:tbl><w:tblPr/>';
    foreach ($rows as $i => $row) {
        $x .= '<w:tr>' . ($headerRow && $i === 0 ? '<w:trPr><w:tblHeader/></w:trPr>' : '');
        foreach ($row as $cell) {
            [$body, $pr] = is_array($cell) ? $cell : [$cell, ''];
            $x .= "<w:tc><w:tcPr>$pr</w:tcPr>$body</w:tc>";
        }
        $x .= '</w:tr>';
    }
    return $x . '</w:tbl>';
}
function docx(string $file, string $body, array $images): void
{
    $doc = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="' . W . '" xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
        . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
        . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
        . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><w:body>' . $body . '</w:body></w:document>';
    $rels = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach ($images as $rid => $name) {
        $rels .= '<Relationship Id="' . $rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/' . $name . '"/>';
    }
    $rels .= '</Relationships>';
    @unlink($file);
    $z = new ZipArchive();
    $z->open($file, ZipArchive::CREATE);
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Default Extension="png" ContentType="image/png"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    $z->addFromString('word/document.xml', $doc);
    $z->addFromString('word/_rels/document.xml.rels', $rels);
    foreach ($images as $name) {
        $z->addFromString('word/media/' . $name, pngOf($name));
    }
    $z->close();
}
/** A small distinct PNG per name, so each picture is its own file. */
function pngOf(string $name): string
{
    $hex = substr(md5($name), 0, 6);
    if (function_exists('imagecreatetruecolor')) {
        $im = imagecreatetruecolor(40, 20);
        imagefill($im, 0, 0, (int)hexdec($hex));
        ob_start(); imagepng($im); return (string)ob_get_clean();
    }
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
}

$dir = __DIR__;
$images = [
    'rIdA' => 'a.png', 'rIdB' => 'b.png', 'rIdC' => 'c.png', 'rIdD' => 'd.png', 'rIdE' => 'e.png',
    'rIdF' => 'f.png', 'rIdG' => 'g.png', 'rIdH' => 'h.png', 'rIdI' => 'i.png', 'rIdJ' => 'j.png',
    'rIdK' => 'k.png', 'rIdL' => 'l.png', 'rIdM' => 'm.png',
];

// ---- question paper -----------------------------------------------------
$paper = '';
// 1. (a) plain question; its solution in the key has text-picture-text-picture-text.
$paper .= p(r('A car accelerates from rest to 20 m/s in 5 s. Find the acceleration.'), true);
$paper .= p(r('(a) 2 m/s² (b) 4 m/s² (c) 5 m/s² (d) 10 m/s²'));
// 2. (b) a table with a bold header row, a merged-right cell, a merged-down cell and an equation.
$paper .= p(r('Use the data in the table to find the ratio.'), true);
$paper .= tbl([
    [p(r('Quantity', true)), p(r('Body A', true)), p(r('Body B', true))],
    [[p(r('Mass')), '<w:vMerge w:val="restart"/>'], p(r('2 kg')), p(r('3 kg'))],
    [['', '<w:vMerge/>'], p(r('Ratio ') . frac('1', '2')), p(r('—'))],
    [[p(r('Both bodies start from rest')), '<w:gridSpan w:val="3"/>']],
]);
$paper .= p(r('(a) 1 : 2 (b) 2 : 3 (c) 3 : 2 (d) 1 : 1'));
// 3. (c) a table in the question; the key has one in the solution too.
$paper .= p(r('From the table, which material is the best conductor?'), true);
$paper .= tbl([[p(r('Material')), p(r('Resistivity'))], [p(r('Copper')), p(r('1.7e-8'))], [p(r('Iron')), p(r('9.7e-8'))]]);
$paper .= p(r('(a) Copper (b) Iron (c) Both (d) Neither'));
// 4. (d) the options laid out as a 2 × 2 table.
$paper .= p(r('A ball falls freely for 1 s. How far does it fall? (g = 10 m/s²)'), true);
$paper .= tbl([[p(r('(A) 5 m')), p(r('(B) 10 m'))], [p(r('(C) 15 m')), p(r('(D) 20 m'))]]);
// 5. (e) a picture inside a table cell.
$paper .= p(r('The circuit element in the table is shown in the picture. Name it.'), true);
$paper .= tbl([[p(r('Symbol')), p(r('Value'))], [p(img('rIdC')), p(r('10 Ω'))]]);
$paper .= p(r('(a) Resistor (b) Capacitor (c) Inductor (d) Diode'));
// 6. options as a 1 × 4 table numbered 1. to 4.
$paper .= p(r('Which is a vector quantity?'), true);
$paper .= tbl([[p(r('1. Mass')), p(r('2. Velocity')), p(r('3. Time')), p(r('4. Energy'))]]);
// 7. a table inside a table: flattened and flagged.
$paper .= p(r('Read the nested table and answer.'), true);
$paper .= tbl([[p(r('Outer')) . tbl([[p(r('inner one')), p(r('inner two'))]])]]);
$paper .= p(r('(a) one (b) two (c) three (d) four'));
// 8. text, picture, text, picture, text in the question itself.
$paper .= p(r('Look at the first figure.'), true);
$paper .= p(img('rIdD'));
$paper .= p(r('Now compare it with the second figure.'));
$paper .= p(img('rIdE'));
$paper .= p(r('Which shows more current?'));
$paper .= p(r('(a) First (b) Second (c) Same (d) Cannot say'));
// 9. (f) the question has its own figure, and every option is its own picture too.
$paper .= p(r('In the circuit shown, the output waveform Y is'), true);
$paper .= p(img('rIdF'));
$paper .= p(r('(a) ') . img('rIdG'));
$paper .= p(r('(b) ') . img('rIdH'));
$paper .= p(r('(c) ') . img('rIdI'));
$paper .= p(r('(d) ') . img('rIdJ'));
// 10. (g) each option is its own small table, not the options-as-one-table shape of q4.
$paper .= p(r('A two-input gate has the truth table shown for each option below. Which is the AND gate?'), true);
$paper .= p(r('(a)'));
$paper .= tbl([[p(r('A')), p(r('B')), p(r('Y'))], [p(r('0')), p(r('0')), p(r('0'))], [p(r('1')), p(r('1')), p(r('1'))]]);
$paper .= p(r('(b)'));
$paper .= tbl([[p(r('A')), p(r('B')), p(r('Y'))], [p(r('0')), p(r('0')), p(r('1'))], [p(r('1')), p(r('1')), p(r('0'))]]);
$paper .= p(r('(c)'));
$paper .= tbl([[p(r('A')), p(r('B')), p(r('Y'))], [p(r('0')), p(r('0')), p(r('0'))], [p(r('1')), p(r('0')), p(r('1'))]]);
$paper .= p(r('(d)'));
$paper .= tbl([[p(r('A')), p(r('B')), p(r('Y'))], [p(r('0')), p(r('0')), p(r('1'))], [p(r('1')), p(r('0')), p(r('0'))]]);
// 11. (h) three options are pictures, the fourth is plain text.
$paper .= p(r('Which symbol below is NOT a logic gate?'), true);
$paper .= p(r('(a) ') . img('rIdK'));
$paper .= p(r('(b) ') . img('rIdL'));
$paper .= p(r('(c) ') . img('rIdM'));
$paper .= p(r('(d) None of these'));
docx("$dir/paper.docx", $paper, $images);

// ---- answer key -------------------------------------------------------------
$key = '';
$key .= p(r('(b) First, $a = \frac{v}{t}$.'), true);
$key .= p(img('rIdA'));
$key .= p(r('Then the graph gives the slope.'));
$key .= p(img('rIdB'));
$key .= p(r('So the answer is 4 m/s².'));
$key .= p(r('(b)'), true);
$key .= p(r('(a) Compare the values:'), true);
$key .= tbl([[p(r('Copper')), p(r('lowest'))], [p(r('Iron')), p(r('higher'))]]);
$key .= p(r('Copper has the least resistivity.'));
$key .= p(r('(a) s = ½gt² = 5 m'), true);
$key .= p(r('(a)'), true);
$key .= p(r('(b)'), true);
$key .= p(r('(a)'), true);
$key .= p(r('(a)'), true);
$key .= p(r('(a)'), true);
// The same key two answers short, so the last two questions of the paper
// find nothing at their place in it.
$keyShort = $key;
$key .= p(r('(b)'), true);
$key .= p(r('(d)'), true);
docx("$dir/key.docx", $key, $images);
docx("$dir/key_short.docx", $keyShort, $images);
echo "written: paper.docx, key.docx, key_short.docx\n";

// ---- DPP table layout -------------------------------------------------------
// The paper as one table: "N. | question" rows, then label cells a) b) …
// four, two or one to a row, blank rows between. No Word numbering at all.
$span = static fn(int $n): string => '<w:gridSpan w:val="' . $n . '"/>';
$blank9 = array_fill(0, 9, p(''));
$dppImages = ['rIdA' => 'a.png', 'rIdB' => 'b.png', 'rIdF' => 'f.png', 'rIdG' => 'g.png', 'rIdH' => 'h.png', 'rIdI' => 'i.png', 'rIdJ' => 'j.png'];

$dpp = tbl([[p(r('CLASS : XIth')), p(r('SUBJECT : PHYSICS')), p(r('DPP No. : 7'))]]);
$dpp .= tbl([[p(r('Topic :- GRAVITATION'))]]);
$dpp .= p('');
$dpp .= tbl([
    // 1: two options to a row, and a fraction in the question.
    [p(r('1.')), [p(r('A planet has mass ') . frac('1', '7') . r(' that of the earth. Find g there.')), $span(8)]],
    [p(''), p(r('a)')), [p(r('g/7')), $span(3)], p(r('b)')), [p(r('2g/7')), $span(3)]],
    [p(''), p(r('c)')), [p(r('4g/7')), $span(3)], p(r('d)')), [p(r('7g')), $span(3)]],
    $blank9,
    // 2: a picture under the question, four options to a row.
    [p(r('2.')), [p(r('Two stars are shown in the figure.')) . p(img('rIdF')), $span(8)]],
    [p(''), p(r('a)')), p(r('1 km/s')), p(r('b)')), p(r('2 km/s')), p(r('c)')), p(r('3 km/s')), p(r('d)')), p(r('4 km/s'))],
    $blank9,
    // 3: every option a picture.
    [p(r('3.')), [p(r('Which graph shows F(r) against r?')), $span(8)]],
    [p(''), p(r('a)')), p(img('rIdG')), p(r('b)')), p(img('rIdH')), p(r('c)')), p(img('rIdI')), p(r('d)')), p(img('rIdJ'))],
    $blank9,
    // 4: long options, one to a row.
    [p(r('4.')), [p(r('A man in a satellite feels weightless because the pull of the earth is')), $span(8)]],
    [p(''), p(r('a)')), [p(r('Zero at that place')), $span(7)]],
    [p(''), p(r('b)')), [p(r('Balanced by the pull of the moon')), $span(7)]],
    [p(''), p(r('c)')), [p(r('Equal to the centripetal force')), $span(7)]],
    [p(''), p(r('d)')), [p(r('Cancelled by the design of the satellite')), $span(7)]],
    [p(''), p(''), [p(''), $span(7)]],
    // 5: four options to a row; its key letter and its solution disagree.
    [p(r('5.')), [p(r('Escape speed from the earth is about')), $span(8)]],
    [p(''), p(r('a)')), p(r('7.9 km/s')), p(r('b)')), p(r('9.8 km/s')), p(r('c)')), p(r('11.2 km/s')), p(r('d)')), p(r('15 km/s'))],
]);
docx("$dir/dpp_paper.docx", $dpp, $dppImages);

// The key: worked solutions by number (none for 4), and the ANSWER-KEY grid.
$dppKey = tbl([[p(r('Solutions CLASS : XIth')), p(r('DPP No. : 7'))]]);
$dppKey .= tbl([
    [p(r('1')), p(r('(b)')) . p(r('Mass is a seventh and radius half, so g becomes 4/7 of g... here 2g/7 is taken.'))],
    [p(''), p('')],
    [p(r('2')), p(r('(c)')) . p(r('First find the neutral point.')) . p(img('rIdA')) . p(r('Then use energy conservation.'))],
    [p(r('3')), p(r('(a) Inside the sphere F grows with r.'))],
    [p(r('5')), p(r('(d)')) . p(r('Escape speed is 11.2 km/s.'))],
]);
$dppKey .= tbl([
    [[p(r('ANSWER-KEY')), $span(6)]],
    [p(r('Q.')), p(r('1')), p(r('2')), p(r('3')), p(r('4')), p(r('5'))],
    [p(r('A.')), p(r('B')), p(r('C')), p(r('A')), p(r('C')), p(r('C'))],
]);
docx("$dir/dpp_key.docx", $dppKey, $dppImages);
echo "written: dpp_paper.docx, dpp_key.docx\n";
