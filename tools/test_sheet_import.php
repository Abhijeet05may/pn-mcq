<?php
// The single-file Excel import: the reader on files built here (odd, broken
// and hostile ones), then upload, preview, commit and "Show to students"
// over HTTP. Cleans up after itself.
//     php tools/test_sheet_import.php
require __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/ImageExtractor.php';
const BASE = 'http://localhost/pn-mcq/';
const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
function http(string $jar, string $path, ?array $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['code' => $code, 'loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
/** Follows a redirect back into the app, for the flash it shows. */
function follow(string $jar, array $r): array
{
    return $r['loc'] === '' ? $r : http($jar, ltrim(substr($r['loc'], strpos($r['loc'], '/pn-mcq/') + 8), '/'));
}
function csrf(string $html): string { preg_match('/name="_csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
function clean(string $html): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $html); }

// ---- files -----------------------------------------------------------------

$made = [];
function tmp(string $body): string
{
    global $made;
    $f = tempnam(sys_get_temp_dir(), 'xl');
    file_put_contents($f, $body);
    return $made[] = $f;
}
function colName(int $n): string
{
    $s = '';
    while ($n > 0) { $s = chr(65 + ($n - 1) % 26) . $s; $n = intdiv($n - 1, 26); }
    return $s;
}
function x($s): string { return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }
/**
 * An .xlsx. A cell is text, or ['xml' => a whole <c> with {r} for its place].
 *
 * @param array<string,array> $sheets name => [rows, 'after' => xml after sheetData, 'hidden' => bool, 'drawing' => xml, 'hiddenRows' => []]
 */
function xlsx(array $sheets, array $extra = []): string
{
    global $made;
    $f = tempnam(sys_get_temp_dir(), 'xl');
    $z = new ZipArchive();
    $z->open($f, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
    $list = $rels = '';
    $n = 0;
    foreach ($sheets as $name => $s) {
        $n++;
        $list .= '<sheet name="' . x($name) . '" sheetId="' . $n . '"' . (empty($s['hidden']) ? '' : ' state="hidden"') . ' r:id="rId' . $n . '"/>';
        // One absolute target and the rest relative, as different writers do.
        $rels .= '<Relationship Id="rId' . $n . '" Type="' . $type . 'worksheet" Target="' . ($n === 1 ? '/xl/' : '') . 'worksheets/sheet' . $n . '.xml"/>';
        $data = '';
        foreach (array_values($s['rows']) as $i => $cells) {
            $r = $i + 1;
            $data .= '<row r="' . $r . '"' . (in_array($r, $s['hiddenRows'] ?? [], true) ? ' hidden="1"' : '') . '>';
            foreach (array_values($cells) as $c => $v) {
                $ref = colName($c + 1) . $r;
                if (is_array($v)) {
                    $data .= str_replace('{r}', $ref, $v['xml']);
                } elseif ($v !== '' && $v !== null) {
                    $data .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . x($v) . '</t></is></c>';
                }
            }
            $data .= '</row>';
        }
        $z->addFromString("xl/worksheets/sheet$n.xml", '<?xml version="1.0" encoding="UTF-8"?>' . ($s['doctype'] ?? '') . "<worksheet $ns><sheetData>$data</sheetData>" . ($s['after'] ?? '') . '</worksheet>');
        if (!empty($s['drawing'])) {
            $z->addFromString("xl/worksheets/_rels/sheet$n.xml.rels", '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $type . 'drawing" Target="../drawings/drawing1.xml"/></Relationships>');
            $z->addFromString('xl/drawings/drawing1.xml', $s['drawing']);
        }
    }
    foreach (['sharedStrings', 'styles'] as $part) {
        if (isset($extra[$part])) {
            $n++;
            $rels .= '<Relationship Id="rId' . $n . '" Type="' . $type . $part . '" Target="' . $part . '.xml"/>';
            $z->addFromString("xl/$part.xml", str_replace('{ns}', $ns, $extra[$part]));
        }
    }
    $z->addFromString('xl/workbook.xml', "<workbook $ns><sheets>$list</sheets></workbook>");
    $z->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');
    foreach ($extra['files'] ?? [] as $name => $body) {
        $z->addFromString($name, $body);
    }
    $z->close();
    return $made[] = $f;
}

$tokens = [];
function parse(string $file, array $topics = []): array
{
    global $tokens;
    $tokens[] = $t = bin2hex(random_bytes(8));
    return (new SheetImport($t))->parse($file, 'medium', 0.01, $topics);
}
function refused(string $file): string
{
    try { parse($file); return ''; } catch (RuntimeException $e) { return $e->getMessage(); }
}
/** A CSV as Excel writes one: quotes only where needed, CRLF, the BOM of "CSV UTF-8". */
function csvf(array $rows, string $sep = ',', string $start = "\xEF\xBB\xBF"): string
{
    $out = '';
    foreach ($rows as $cells) {
        $out .= implode($sep, array_map(static function ($v) use ($sep): string {
            $v = (string)$v;
            return preg_match('/["\r\n' . preg_quote($sep, '/') . ']/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
        }, $cells)) . "\r\n";
    }
    return tmp($start . $out);
}
function says(array $q, string $text, string $list = 'issues'): bool
{
    return (bool)array_filter($q[$list], static fn($x) => stripos($x, $text) !== false);
}

$HEAD = ['S.No', 'Question', 'Question Image (SVG)', 'Option (a)', 'Option (a) Image (SVG)', 'Option (b)', 'Option (b) Image (SVG)',
    'Option (c)', 'Option (c) Image (SVG)', 'Option (d)', 'Option (d) Image (SVG)', 'Correct Option', 'Solution', 'Solution Image (SVG)', 'Type', 'Difficulty', 'Topic'];
function row(array $o = []): array
{
    static $n = 0;
    $n++;
    $d = $o + ['no' => (string)$n, 'q' => "Question number $n has which value?", 'img' => '', 'a' => "a$n", 'ai' => '', 'b' => "b$n", 'bi' => '',
        'c' => "c$n", 'ci' => '', 'd' => "d$n", 'di' => '', 'key' => '(b)', 'sol' => "Worked: b$n.", 'si' => '', 'type' => '', 'level' => '', 'topic' => ''];
    $out = [];
    foreach (['no', 'q', 'img', 'a', 'ai', 'b', 'bi', 'c', 'ci', 'd', 'di', 'key', 'sol', 'si', 'type', 'level', 'topic'] as $k) $out[] = $d[$k];
    return $out;
}
function one(array $o = [], array $extra = [], array $topics = []): array
{
    global $HEAD;
    return parse(xlsx(['S' => ['rows' => [$HEAD, row($o)]]], $extra), $topics)['questions'][0];
}
$none = ['a' => '', 'b' => '', 'c' => '', 'd' => ''];
$SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 60"><line x1="5" y1="50" x2="95" y2="50" stroke="#000"/><text x="50" y="30">5 N</text></svg>';

$chapterId = $secondId = $staffId = 0;
$jar = tempnam(sys_get_temp_dir(), 'j');
$sessionTokens = [];

try {
    // ---- the reader: a plain row
    $q = one(['q' => 'If |A − B| = 5, find θ.', 'sol' => "Line one\nLine two"]);
    check('question, options, key and solution are read', $q['question'] === 'If |A - B| = 5, find θ.' && $q['option1'] !== '' && $q['correct_options'] === '2' && $q['question_type'] === 'single' && $q['issues'] === [], json_encode($q));
    check('line breaks in the solution are kept', $q['solution'] === "Line one\nLine two");
    check('the row and S.No are named', str_contains($q['sheet_ref'], 'Excel row 2') && str_contains($q['sheet_ref'], 'S.No'));
    check('topic is not set unless the sheet names one', !array_key_exists('topic_id', $q));

    $r = parse(xlsx(['Any name' => ['rows' => [['Prepared for a test'], ['Solution', 'Correct Answer', 'D', 'C', 'B', 'A', 'Question Text', 'Remarks'], ['why', 'c', 'four', 'three', 'two', 'one', 'Count to three?', 'ok']]]]));
    $q = $r['questions'][0];
    check('columns found by name, in any order, below a title line', $q['option1'] === 'one' && $q['option4'] === 'four' && $q['correct_options'] === '3' && $q['solution'] === 'why', json_encode($q));
    check('an unknown column is reported, not silently dropped', str_contains(implode(' ', $r['notes']), 'Remarks'));

    // ---- answers
    foreach (['(a)' => '1', 'D' => '4', 'Option c' => '3', 'b.' => '2', '[A]' => '1'] as $k => $want) {
        $q = one(['key' => $k]);
        check("key \"$k\"", $q['correct_options'] === $want && $q['issues'] === [], json_encode($q['issues']));
    }
    foreach (['a, c', '(A) and (C)', 'C & A', 'a/c'] as $k) {
        $q = one(['key' => $k]);
        check("key \"$k\" is multiple", $q['question_type'] === 'multiple' && $q['correct_options'] === '1,3', json_encode($q));
    }
    $q = one(['key' => '2']);
    check('a bare 2 beside options is never guessed', $q['correct_options'] === '' && says($q, 'The key gives a number'));
    check('an empty key is flagged', says(one(['key' => '']), 'No answer found'));
    check('a letter past the options is flagged', says($q = one(['key' => 'e']), 'neither a letter') && $q['correct_options'] === '');
    check('a word is not read as letters', says(one(['key' => 'bad']), 'neither a letter'));
    check('type single with two letters is flagged', says(one(['type' => 'single', 'key' => 'a,b']), 'more than one letter'));
    check('type multiple with one letter stands', one(['type' => 'Multiple Correct', 'key' => 'b'])['question_type'] === 'multiple');
    check('an unknown type is flagged', says(one(['type' => 'assertion']), 'not single, multiple or numerical'));
    $q = one($none + ['key' => '−4.25']);
    check('no options and a number: numerical', $q['question_type'] === 'numerical' && (float)$q['numerical_answer'] === -4.25 && $q['issues'] === [], json_encode($q));
    $q = one(['a' => 'N/A', 'b' => 'N/A', 'c' => 'N/A', 'd' => 'N/A', 'key' => '25', 'type' => 'numerical']);
    check('N/A in every option is an empty option', $q['question_type'] === 'numerical' && $q['option1'] === '' && $q['issues'] === []);
    check('numerical with options is flagged', says(one(['type' => 'numerical']), 'options are given'));
    check('a numerical answer with a unit is flagged', says(one($none + ['type' => 'numerical', 'key' => '25 J']), 'neither a letter nor a number'));
    check('more places than the column holds are flagged', says(one($none + ['key' => '0.12345678']), 'cannot be stored exactly'));
    check('three options are flagged', says(one(['d' => '']), 'Could not read four options'));
    check('two equal options are flagged', says(one(['a' => 'same', 'c' => 'same']), '(a) and (c) are the same'));
    check('level read', one(['level' => 'Hard'])['difficulty'] === 'hard');
    check('an unknown level is flagged', says(one(['level' => 'insane']), 'not easy, medium or hard'));
    check('a topic of the chapter is matched by name', one(['topic' => ' dot  product '], [], [['id' => 7, 'name' => 'Dot product']])['topic_id'] === 7);
    $q = one(['topic' => 'Nowhere']);
    check('an unknown topic is a note and is not made', !isset($q['topic_id']) && says($q, 'not one of this chapter', 'notes'));

    // ---- text
    $q = one(['b' => '(4î + ĵ)/3√2']);
    check('/3√2 is flagged, not changed', says($q, 'read two ways') && $q['option2'] === '(4î + ĵ)/3√2');
    check('1/4π is flagged', says(one(['a' => '1/4π']), 'read two ways'));
    check('/(3√2) is fine', one(['b' => 'x/(3√2)'])['issues'] === []);
    check('√2/3 is fine', one(['b' => '√2/3'])['issues'] === []);
    check('an unclosed $ is flagged', says(one(['q' => 'Find $x^2']), 'never closed'));
    check('LaTeX outside dollars is flagged', says(one(['sol' => 'So \frac{1}{2}']), 'outside'));
    check('good LaTeX is fine', one(['q' => 'Find $\frac{1}{2}mv^{2}$ at $30^\circ$.'])['issues'] === []);
    check('a bare % in maths is flagged', says(one(['a' => '$5%$']), 'write \%'));
    check('HTML is flagged', says(one(['q' => 'Area in m<sup>2</sup>']), 'HTML'));
    check('a plain less-than is not HTML', one(['q' => 'Given x<b and y>2, find y.'])['issues'] === []);
    check('r_P outside maths is a note only', says($q = one(['sol' => 'r = r_P − r_O']), 'shows as typed', 'notes') && $q['issues'] === []);
    $q = one(['q' => 'See [[img:uploads/questions/someone_elses.png]] and [[im[[img:g:uploads/temp/x.png]] it']);
    check('picture markers from a sheet are taken out', says($q, 'picture marker') && !str_contains($q['question'], '[[img:'), $q['question']);

    // ---- figures
    $q = one(['q' => 'Find R as shown in the figure.', 'img' => $SVG, 'si' => $SVG]);
    check('SVG staged under our own name', preg_match('#^uploads/temp/[a-f0-9]{16}/[a-f0-9]{16}\.svg$#', (string)$q['image']) === 1 && is_file(APP_ROOT . '/' . $q['image']) && $q['solution_image'] && $q['issues'] === [], json_encode($q));
    check('a staged SVG is drawable, so commit moves it', ImageExtractor::isDrawable(APP_ROOT . '/' . $q['image']));
    $q = one(['img' => str_replace('<text', '<script>alert(1)</script><text', $SVG)]);
    check('script is cut and the cut is flagged', says($q, 'taken out for safety') && !str_contains((string)file_get_contents(APP_ROOT . '/' . $q['image']), 'script'));
    check('a style attribute is flagged', says(one(['img' => str_replace('stroke="#000"', 'style="stroke:red"', $SVG)]), 'taken out for safety'));
    foreach (['broken' => '<svg><line', 'a link' => 'https://example.com/fig.png', 'a file name' => 'fig1.svg', 'empty drawing' => '<svg viewBox="0 0 9 9"></svg>',
              'too large' => '<svg viewBox="0 0 9 9"><text>' . str_repeat('x', 21000) . '</text></svg>',
              'entities' => '<!DOCTYPE svg [<!ENTITY a "b">]>' . $SVG] as $name => $bad) {
        $q = one(['img' => $bad]);
        check("figure, $name: not used, flagged, held hidden", $q['image'] === null && says($q, 'Question figure') && $q['figure_missing'] === ['image']);
    }
    $q = one(['si' => 'fig.png']);
    check('a bad solution figure does not hold the question', says($q, 'Solution figure') && $q['figure_missing'] === []);
    check('"-" in an image cell is empty', one(['img' => '-', 'ai' => 'nil'])['issues'] === []);
    $q = one(['q' => 'Find the current in the circuit shown in the figure.']);
    check('a figure talked about and not given is held', says($q, 'refers to a figure') && $q['figure_missing'] === ['image']);
    $q = one(['a' => '', 'ai' => $SVG]);
    check('an option may be a picture alone', $q['option1'] === '' && $q['option1_image'] !== null && !says($q, 'four options'));
    $q = one($none + ['img' => $SVG, 'key' => 'c']);
    check('a figure, no options and a letter: choices in the figure', $q['options_in_figure'] === true && $q['option3'] === '(c)' && $q['correct_options'] === '3' && $q['issues'] === [], json_encode($q));

    // ---- what Excel does to cells
    $shared = '<sst {ns}><si><t>Shared question?</t></si><si><r><t>x</t></r><r><rPr><vertAlign val="superscript"/></rPr><t>2</t></r></si><si><t>line_x000D_' . "\n" . 'two</t><rPh><t>NO</t></rPh></si></sst>';
    $styles = '<styleSheet {ns}><numFmts><numFmt numFmtId="164" formatCode="0.0&quot; N&quot;"/><numFmt numFmtId="165" formatCode="dd\-mmm"/><numFmt numFmtId="166" formatCode="0.00"/></numFmts><cellXfs><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="10"/><xf numFmtId="164"/><xf numFmtId="165"/><xf numFmtId="166"/></cellXfs></styleSheet>';
    $ex = ['sharedStrings' => $shared, 'styles' => $styles];
    $s = static fn(int $i): array => ['xml' => '<c r="{r}" t="s"><v>' . $i . '</v></c>'];
    $num = static fn(string $v, int $style = 0): array => ['xml' => '<c r="{r}" s="' . $style . '"><v>' . $v . '</v></c>'];
    $q = one(['q' => $s(0)], $ex);
    check('shared strings', $q['question'] === 'Shared question?' && $q['issues'] === [], json_encode($q));
    check('a superscript made by formatting is flagged', says(one(['a' => $s(1)], $ex), 'raised or lowered'));
    check('escapes decoded, phonetic text skipped', one(['sol' => $s(2)], $ex)['solution'] === "line\ntwo");
    $q = one(['a' => $num('0.30000000000000004'), 'b' => $num('5'), 'c' => $num('2.5', 5), 'd' => $num('1.5E-3')], $ex);
    check('numbers read as typed', $q['option1'] === '0.3' && $q['option2'] === '5' && $q['option3'] === '2.5' && $q['option4'] === '0.0015' && $q['issues'] === [], json_encode($q));
    check('a date is flagged and not used', says($q = one(['a' => $num('46338', 1)], $ex), 'date') && $q['option1'] === '');
    check('a custom date too', says(one(['a' => $num('46338', 4)], $ex), 'date'));
    check('per cent is flagged', says(one(['a' => $num('0.2', 2)], $ex), 'shows it differently'));
    check('a unit in the number format is flagged', says(one(['a' => $num('5', 3)], $ex), 'shows it differently'));
    check('a formula is flagged', says(one(['a' => ['xml' => '<c r="{r}"><f>1+1</f><v>2</v></c>']]), 'formula'));
    check('an Excel error is flagged', says(one(['a' => ['xml' => '<c r="{r}" t="e"><v>#REF!</v></c>']]), 'Excel error'));

    $drawing = '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"><xdr:twoCellAnchor><xdr:from><xdr:col>2</xdr:col><xdr:row>2</xdr:row></xdr:from></xdr:twoCellAnchor></xdr:wsDr>';
    $r = parse(xlsx([
        'Main' => ['rows' => [$HEAD, row(), row(), $HEAD, ['', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', ''], ['9'], row()],
            'after' => '<mergeCells><mergeCell ref="D2:F2"/></mergeCells>', 'drawing' => $drawing, 'hiddenRows' => [7]],
        'Notes' => ['rows' => [['just some words']]],
        'Old' => ['rows' => [$HEAD, row()], 'hidden' => true],
    ]));
    $qs = $r['questions'];
    check('repeated header, blank and number-only rows are skipped', count($qs) === 3 && array_column($qs, 'position') === [1, 2, 3], (string)count($qs));
    check('merged cells are flagged', says($qs[0], 'Merged cells'));
    check('a pasted picture is flagged and held', says($qs[1], 'cannot be read') && $qs[1]['figure_missing'] === ['image']);
    check('a hidden row is read, with a note', says($qs[2], 'hidden in Excel', 'notes'));
    $notes = implode(' ', $r['notes']);
    check('sheets not read are named', str_contains($notes, '"Notes"') && str_contains($notes, '"Old"'), $notes);
    $r = parse(xlsx(['One' => ['rows' => [$HEAD, row()]], 'Two' => ['rows' => [$HEAD, row()]]]));
    check('every sheet with the columns is read', count($r['questions']) === 2 && str_starts_with($r['questions'][1]['sheet_ref'], 'Two,'));

    // ---- CSV: the same columns, read the same way
    $csvRows = [$HEAD,
        row(['q' => 'Find $\vec{A}\cdot\vec{B}$ when "A" = 3î; the line ends in a backslash \\', 'a' => "two\r\nlines", 'b' => 'b, with a comma']),
        row($none + ['q' => 'The work done in joules is', 'key' => '12.5']),
        row(['q' => 'Two forces act as shown in the figure.', 'img' => $SVG])];
    $same = static function (array $r): array {
        foreach ($r['questions'] as &$q) {
            $q['image'] = $q['image'] ? sha1_file(APP_ROOT . '/' . $q['image']) : null;
            $q['sheet_ref'] = preg_replace('/^(Excel row|Row)/', 'R', $q['sheet_ref']);
        }
        return $r['questions'];
    };
    $fromSheet = parse(xlsx(['S' => ['rows' => $csvRows]]));
    $fromCsv = parse(csvf($csvRows));
    check('a CSV reads as the same sheet does', $same($fromCsv) === $same($fromSheet), json_encode(array_map(null, $same($fromCsv)[0], $same($fromSheet)[0]), JSON_UNESCAPED_UNICODE));
    $c0 = $fromCsv['questions'][0];
    check('CSV rows are named "Row n"', str_starts_with($c0['sheet_ref'], 'Row 2, S.No'), $c0['sheet_ref']);
    check('a backslash before the closing quote is LaTeX, not an escape', str_ends_with($c0['question'], '\\') && str_contains($c0['question'], '"A"') && $c0['option2'] === 'b, with a comma', $c0['question']);
    check('a line break inside a cell is kept', $c0['option1'] === "two\nlines");
    check('without the BOM too', count(parse(csvf($csvRows, ',', ''))['questions']) === 3);
    check('semicolons between cells', count(parse(csvf($csvRows, ';'))['questions']) === 3);
    $tabs = (string)file_get_contents(csvf($csvRows, "\t", ''));
    check("Excel's Unicode text: UTF-16 and tabs", $same(parse(tmp("\xFF\xFE" . mb_convert_encoding($tabs, 'UTF-16LE', 'UTF-8')))) === $same($fromSheet));
    $ansi = mb_convert_encoding(implode("\r\n", ['Question,Correct Option', 'An angle of 30° is,(a)']), 'Windows-1252', 'UTF-8');
    check("the old code page is refused, with the way to save it", str_contains(refused(tmp($ansi)), 'CSV UTF-8'));
    $dated = parse(csvf([$HEAD, row(['a' => '02-Jan', 'b' => 'Feb-13', 'c' => '01/02/2026', 'd' => '1.02E+15'])]))['questions'][0];
    check('a date Excel made is flagged in a CSV', substr_count(implode(' ', $dated['issues']), 'looks like a date') === 3, json_encode($dated['issues']));
    check("Excel's short number is flagged", says($dated, "Excel's short form (1.02E+15)"));
    check('a CSV with no columns', str_contains(refused(csvf([['Hello'], ['World']])), 'No Question and Answer'));
    check('a NUL byte is not a CSV', str_contains(refused(tmp("Question,Answer\n\0x,1")), 'not an Excel'));
    $manyCsv = [['Question', 'Answer']];
    for ($i = 0; $i <= SheetImport::MAX_ROWS; $i++) $manyCsv[] = ["Number $i?", '1'];
    check('the row limit holds for a CSV', str_contains(refused(csvf($manyCsv)), (string)SheetImport::MAX_ROWS));

    // ---- files refused
    check('plain text is read as a CSV, and has no columns', str_contains(refused(tmp('hello, not a workbook')), 'No Question and Answer'));
    check('a damaged zip', str_contains(refused(tmp("PK\x03\x04 damaged")), 'could not be opened'));
    check('old .xls', str_contains(refused(tmp("\xD0\xCF\x11\xE0" . str_repeat("\0", 600))), '.xls'));
    check('a Word file', str_contains(refused(__DIR__ . '/fixtures/paper.docx'), 'Word'));
    check('no columns', str_contains(refused(xlsx(['S' => ['rows' => [['Hello'], ['World']]]])), 'No Question and Answer'));
    check('two columns for one part', str_contains(refused(xlsx(['S' => ['rows' => [['Question', 'Question Text', 'Answer'], ['x', 'y', 'a']]]])), 'mean the same'));
    check('names and no questions', str_contains(refused(xlsx(['S' => ['rows' => [$HEAD]]])), 'no questions'));
    check('a DTD', str_contains(refused(xlsx(['S' => ['rows' => [$HEAD, row()], 'doctype' => '<!DOCTYPE worksheet [<!ENTITY a "aaaa">]>']])), 'will not read'));
    check('damaged XML', str_contains(refused(xlsx(['S' => ['rows' => [$HEAD, row()], 'after' => '<broken>']])), 'damaged'));
    check('too large unpacked', str_contains(refused(xlsx(['S' => ['rows' => [$HEAD, row()]]], ['sharedStrings' => str_repeat(' ', 31457280 + 100)])), 'unpacked'));
    $many = [['Question', 'Answer']];
    for ($i = 0; $i <= SheetImport::MAX_ROWS; $i++) $many[] = ["Number $i?", '1'];
    check('more than the limit', str_contains(refused(xlsx(['S' => ['rows' => $many]])), (string)SheetImport::MAX_ROWS));
    array_pop($many);
    check('the limit itself', count(parse(xlsx(['S' => ['rows' => $many]]))['questions']) === SheetImport::MAX_ROWS);

    // ---- over HTTP
    $cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
    $chapterId = Db::insert('chapters', ['name' => 'ZZ sheet import test', 'category' => $cat, 'is_visible' => 0]);
    $secondId = Db::insert('chapters', ['name' => 'ZZ sheet import test two', 'category' => $cat, 'is_visible' => 0]);
    Db::insert('topics', ['chapter_id' => $chapterId, 'name' => 'Dot product', 'sort_order' => 1]);
    $pw = 'Zz#' . bin2hex(random_bytes(4));
    $staffId = Db::insert('admin_users', ['username' => 'zz_sheet', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_sheet', 'password' => $pw]);

    $w = http($jar, 'qbank/bulk_upload.php');
    check('the Word form is still the first one, with both tabs', clean($w['body']) && str_contains($w['body'], 'name="paper"') && !str_contains($w['body'], 'name="sheet"') && str_contains($w['body'], 'Single file (Excel or CSV)'));
    $f = http($jar, 'qbank/bulk_upload.php?mode=excel');
    check('the Excel form: one file, both ticks on, the format to copy', clean($f['body']) && str_contains($f['body'], 'name="sheet"') && !str_contains($f['body'], 'name="paper"')
        && str_contains($f['body'], 'name="from_ai" value="1" checked') && str_contains($f['body'], 'name="hidden" value="1" checked') && str_contains($f['body'], 'id="ai-format"')
        && str_contains($f['body'], 'accept=".xlsx,.csv"'));
    preg_match('/<textarea id="ai-format"[^>]*>(.*?)<\/textarea>/s', $f['body'], $m);
    preg_match('/^\s*(S\.No \| .+)$/m', html_entity_decode($m[1] ?? ''), $cols);
    $names = explode(' | ', trim($cols[1] ?? ''));
    check('the format given to the AI is one the reader takes', count($names) === 17 && $names === array_merge([$HEAD[0], 'Type'], array_slice($HEAD, 1, 13), ['Difficulty', 'Topic']), implode('|', $names));

    $upload = static function (string $file, array $more, int $chapter, string $name = 'ai bank.xlsx') use ($jar): array {
        $h = http($jar, 'qbank/bulk_upload.php?mode=excel')['body'];
        return http($jar, 'qbank/bulk_upload.php', ['_csrf' => csrf($h), 'mode' => 'excel', 'chapter_id' => $chapter, 'difficulty' => 'medium',
            'numerical_tolerance' => '0.01', 'sheet' => new CURLFile($file, XLSX, $name)] + $more, true);
    };
    $file = xlsx(['Vectors' => ['rows' => [$HEAD,
        row(['q' => 'If |A + B| = 5, find the angle.', 'topic' => 'Dot product']),
        row(['q' => 'If |A − B| = 5, find the angle.']),
        row(['q' => 'Two forces act as shown in the figure.', 'img' => $SVG, 'si' => $SVG, 'ai' => $SVG]),
        row(['q' => 'The resultant in this drawing is', 'img' => 'fig4.png']),
        row($none + ['q' => 'The work done in joules is', 'key' => '12.5']),
        row(['q' => 'A question that will be sent back <b']),
        row(['q' => 'A figure that gets attached', 'img' => 'fig7.png']),
        row(['q' => 'Skip me, please']),
    ]]]);
    $r = $upload($file, ['from_ai' => '1', 'hidden' => '1'], $chapterId);
    check('upload goes to the preview', str_contains($r['loc'], 'bulk_preview.php'), $r['loc']);
    $html = http($jar, 'qbank/bulk_preview.php')['body'];
    check('preview opens clean with every row', clean($html) && str_contains($html, 'All (8)'));
    check('the two ticks are stated', str_contains($html, 'stay hidden from students') && str_contains($html, 'They get the AI label'));
    check('a changed sign is a note, not a duplicate', str_contains($html, 'Duplicates (0)') && substr_count($html, 'Worded like question #1') === 1);
    check('reloading does not pile notes up', substr_count(http($jar, 'qbank/bulk_preview.php')['body'], 'Worded like question #1') === 1);
    check('needs a look: only the two bad figures', str_contains($html, 'Needs a look (2)'), preg_match('/Needs a look \(\d+\)/', $html, $mm) ? $mm[0] : '');
    check('cards name their Excel row', str_contains($html, 'Excel row 4') && str_contains($html, 'S.No'));
    check('the figure is shown from staging', preg_match('#<img src="[^"]*uploads/temp/[a-f0-9]{16}/[a-f0-9]{16}\.svg#', $html) === 1);
    check('text from the sheet is escaped', str_contains($html, 'sent back &lt;b'));
    check('no talk of Word figures on an Excel preview', !str_contains($html, 'Figures drawn inside Word'));
    if (preg_match('#uploads/temp/([a-f0-9]{16})/#', $html, $m)) $sessionTokens[] = $m[1];

    $png = tmp(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $up = json_decode(http($jar, 'qbank/bulk_replace_image.php', ['csrf_token' => csrf($html), 'index' => '6', 'type' => 'image', 'file' => new CURLFile($png, 'image/png', 'f.png')], true)['body'], true);
    check('a figure attached in the preview', !empty($up['success']), json_encode($up));

    $edits = [0 => ['option1' => 'edited in the preview', 'source' => 'manual', 'batch_id' => '1', 'is_active' => '1', 'image' => 'uploads/branding/x.png', 'figure_missing' => []],
              3 => ['figure_missing' => [], 'is_active' => '1'], 7 => ['skip' => '1']];
    $r = http($jar, 'qbank/bulk_commit.php', ['_csrf' => csrf($html), 'edits' => json_encode($edits), 'file_count' => '0', 'form_complete' => '1']);
    $rows = Db::all('SELECT * FROM questions WHERE chapter_id = ? ORDER BY id', [$chapterId]);
    check('seven saved, the skip left out', count($rows) === 7, (string)count($rows));
    $batch = (int)($rows[0]['batch_id'] ?? 0);
    $rec = Db::one('SELECT * FROM import_batches WHERE id = ?', [$batch]);
    check('each knows its import, and the browser cannot pick it', $rec && (int)$rec['chapter_id'] === $chapterId && array_unique(array_column($rows, 'batch_id')) == [$batch]);
    check('one file, so no key file on the record', $rec && $rec['answer_file'] === null && $rec['filename'] === 'ai bank.xlsx');
    check('the commit opens that import', str_contains($r['loc'], "import=$batch"), $r['loc']);
    check('all hidden, whatever the browser sent', !array_filter($rows, static fn($q) => (int)$q['is_active'] !== 0));
    check('all carry the AI label, whatever the browser sent', array_unique(array_column($rows, 'source')) === ['ai']);
    check('preview edit saved, forged path ignored', $rows[0]['option1'] === 'edited in the preview' && $rows[0]['image'] === null);
    check('topic saved', $rows[0]['topic_id'] !== null);
    $fig = $rows[2];
    foreach (['image' => 'questions', 'solution_image' => 'solutions', 'option1_image' => 'options'] as $col => $dir) {
        check("$col moved into uploads/$dir", preg_match("#^uploads/$dir/\d{8}_[a-f0-9]{16}\.svg$#", (string)$fig[$col]) === 1 && is_file(APP_ROOT . '/' . $fig[$col]), (string)$fig[$col]);
    }
    check('numerical saved', $rows[4]['question_type'] === 'numerical' && (float)$rows[4]['numerical_answer'] === 12.5);
    check('the attached figure saved', str_ends_with((string)$rows[6]['image'], '.png'));
    check('staging removed', !$sessionTokens || !is_dir(UPLOAD_DIR . '/temp/' . $sessionTokens[0]));

    $list = follow($jar, $r);
    check('the list shows the bar: six ready, one held', clean($list['body']) && str_contains($list['body'], 'Show to students (6)') && str_contains($list['body'], '1 more stay hidden'), substr(strip_tags($list['body']), 0, 300));
    check('Import Complete counts them all as hidden', str_contains($list['body'], '<span>7 hidden</span>'));
    check('the list is that import only, and says so', str_contains($list['body'], "Only one import") && str_contains($list['body'], 'name="import" value="' . $batch . '"'));
    check('the chapter offers the bar too', str_contains(http($jar, 'qbank/questions.php?chapter_id=' . $chapterId)['body'], 'Look through them'));
    check('the AI questions list is not broken by it', clean(http($jar, 'qbank/ai_questions.php?chapter_id=' . $chapterId)['body']));
    $d = http($jar, 'qbank/demo_test.php', ['_csrf' => csrf($list['body']), 'list' => '', 'filters' => "chapter_id=$chapterId&import=$batch"]);
    check('a demo test can be taken from the hidden import', str_contains($d['loc'], 'demo_test.php'), $d['loc']);
    check('another import id finds none of them', substr_count(http($jar, "qbank/questions.php?chapter_id=$chapterId&import=" . ($batch + 99999))['body'], 'class="bulk-cb"') === 0);

    Db::update('questions', ['verify_note' => 'Check the wording'], 'id = ?', [(int)$rows[5]['id']]);
    $post = ['action' => 'show_import', 'import' => $batch, 'return' => "chapter_id=$chapterId&import=$batch"];
    http($jar, 'qbank/questions_bulk.php', ['_csrf' => 'wrong'] + $post);
    check('Show needs the token', (int)Db::value('SELECT SUM(is_active) FROM questions WHERE chapter_id = ?', [$chapterId]) === 0);

    Db::run('INSERT INTO staff_permissions (audience, perm_key, value) VALUES (?, ?, 0)', ['person:' . $staffId, 'bank.edit']);
    $locked = http($jar, "qbank/questions.php?chapter_id=$chapterId")['body'];
    check('no edit right, no bar', !str_contains($locked, 'Show to students ('));
    http($jar, 'qbank/questions_bulk.php', ['_csrf' => csrf($list['body'])] + $post);
    check('no edit right, no show', (int)Db::value('SELECT SUM(is_active) FROM questions WHERE chapter_id = ?', [$chapterId]) === 0);
    Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $staffId]);

    $done = follow($jar, http($jar, 'qbank/questions_bulk.php', ['_csrf' => csrf($list['body'])] + $post));
    $now = array_map('intval', array_column(Db::all('SELECT is_active FROM questions WHERE chapter_id = ? ORDER BY id', [$chapterId]), 'is_active'));
    check('shown: all but the missing figure and the one sent back', $now === [1, 1, 1, 0, 1, 0, 1], json_encode($now));
    check('and it says so', str_contains($done['body'], '5 questions now shown') && str_contains($done['body'], '2 stay hidden'));
    check('History keeps the hidden version', (int)Db::value("SELECT COUNT(*) FROM question_revisions WHERE reason = 'import: shown' AND question_id IN (SELECT id FROM questions WHERE chapter_id = ?)", [$chapterId]) === 5);
    check('once only: the bar is gone', !str_contains($done['body'], 'Show to students ('));
    Db::update('questions', ['is_active' => 0], 'id = ?', [(int)$rows[0]['id']]);
    $again = follow($jar, http($jar, 'qbank/questions_bulk.php', ['_csrf' => csrf($list['body'])] + $post));
    check('a second press shows nothing a person hid later', (int)Db::value('SELECT is_active FROM questions WHERE id = ?', [(int)$rows[0]['id']]) === 0 && str_contains($again['body'], 'not waiting to be shown'));

    // ---- the same file again
    $upload($file, ['from_ai' => '1', 'hidden' => '1'], $chapterId);
    $html = http($jar, 'qbank/bulk_preview.php')['body'];
    check('the same file again: seven already in the chapter', str_contains($html, 'Duplicates (7)') && substr_count($html, 'Already exists in this chapter') === 7, preg_match('/Duplicates \(\d+\)/', $html, $mm) ? $mm[0] : '');
    if (preg_match('#uploads/temp/([a-f0-9]{16})/#', $html, $m)) $sessionTokens[] = $m[1];
    http($jar, 'qbank/bulk_upload_cancel.php', ['_csrf' => csrf($html)]);
    check('cancel saves nothing', (int)Db::value('SELECT COUNT(*) FROM questions WHERE chapter_id = ?', [$chapterId]) === 7);

    // ---- a CSV, and questions only alike
    $block = 'A block of mass 2 kg slides down a rough incline of angle 30 degrees. Find the friction force.';
    $r = $upload(csvf([$HEAD, row(['q' => 'If |A + B| = 7, find the angle.']), row(['q' => $block]),
        row(['q' => str_replace(['2 kg', '30'], ['4 kg', '37'], $block)]), row(['q' => str_replace(['2 kg', '30'], ['6 kg', '45'], $block)])]), [], $chapterId, 'alike.csv');
    $html = http($jar, 'qbank/bulk_preview.php')['body'];
    check('a CSV goes to the preview, its rows named', str_contains($r['loc'], 'bulk_preview.php') && clean($html) && str_contains($html, 'All (4)') && str_contains($html, 'Row 2, S.No'));
    check('alike in the bank: a note naming it', str_contains($html, 'Like ID ' . $rows[0]['id'] . ' (the same words with other numbers)') && str_contains($html, 'in this chapter. Check it is not a repeat'));
    check('alike in the file: one line above the cards, not a note on each',
        substr_count($html, 'have the same words as another with other numbers') === 1 && str_contains($html, '3 questions in this file') && str_contains($html, '#2 (3 times)'));
    check('alike is never a duplicate', str_contains($html, 'Duplicates (0)'));
    if (preg_match('#uploads/temp/([a-f0-9]{16})/#', $html, $m)) $sessionTokens[] = $m[1];
    http($jar, 'qbank/bulk_upload_cancel.php', ['_csrf' => csrf($html)]);

    // ---- both ticks off
    $twice = xlsx(['S' => ['rows' => [$HEAD, row(['q' => 'Typed twice in one file?']), row(['q' => 'Typed twice in one file?'])]]]);
    $upload($twice, [], $secondId, 'plain.xlsx');
    $html = http($jar, 'qbank/bulk_preview.php')['body'];
    check('a true repeat in one file is still a duplicate', str_contains($html, 'Duplicates (1)') && str_contains($html, 'shown to students at once'));
    $r = http($jar, 'qbank/bulk_commit.php', ['_csrf' => csrf($html), 'edits' => '{}', 'file_count' => '0', 'form_complete' => '1']);
    $two = Db::all('SELECT * FROM questions WHERE chapter_id = ?', [$secondId]);
    check('ticks off: visible, no AI label, no bar', count($two) === 2 && (int)$two[0]['is_active'] === 1 && $two[0]['source'] === 'docx'
        && !str_contains($r['loc'], 'import=') && !str_contains(follow($jar, $r)['body'], 'Show to students ('));

    // ---- the wrong file in each form
    $e = $upload(__DIR__ . '/fixtures/paper.docx', [], $secondId, 'paper.xlsx');
    check('a Word file in the Excel form goes back with the reason', str_contains($e['loc'], 'mode=excel') && str_contains(follow($jar, $e)['body'], 'This is a Word file'), $e['loc']);
    $h = http($jar, 'qbank/bulk_upload.php')['body'];
    $e = http($jar, 'qbank/bulk_upload.php', ['_csrf' => csrf($h), 'chapter_id' => $secondId, 'difficulty' => 'easy',
        'paper' => new CURLFile($twice, XLSX, 'x.docx'), 'key' => new CURLFile($twice, XLSX, 'y.docx')], true);
    check('an Excel file in the Word form is refused cleanly', str_contains(follow($jar, $e)['body'], 'Import failed'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach (array_filter([$chapterId, $secondId]) as $chId) {
        foreach (Db::all('SELECT id, image, solution_image, option1_image, option2_image, option3_image, option4_image, option5_image, option6_image FROM questions WHERE chapter_id = ?', [$chId]) as $row) {
            Db::run('DELETE FROM question_revisions WHERE question_id = ?', [$row['id']]);
            unset($row['id']);
            foreach (array_filter($row) as $f) @unlink(APP_ROOT . '/' . $f);
        }
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chId]);
        Db::run('DELETE FROM topics WHERE chapter_id = ?', [$chId]);
        Db::run('DELETE FROM import_batches WHERE chapter_id = ?', [$chId]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$chId]);
    }
    if ($staffId) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $staffId]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$staffId]);
        Db::run("DELETE FROM login_attempts WHERE username = 'zz_sheet'");
    }
    foreach (array_merge($tokens, $sessionTokens) as $t) ImageExtractor::discard($t);
    foreach (array_merge($made, [$jar]) as $f) @unlink($f);
    echo "\ncleaned up\n";
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
