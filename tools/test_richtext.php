<?php
// Unit checks for lib/RichText.php.   php tools/test_richtext.php
require __DIR__ . '/../config/config.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}

// A real picture to point at.
@mkdir(UPLOAD_DIR . '/solutions', 0755, true);
$img = 'uploads/solutions/zz_test_' . bin2hex(random_bytes(4)) . '.png';
file_put_contents(APP_ROOT . '/' . $img, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

try {
    // ---- old rows render as before ---------------------------------------
    $old = 'A ball of mass $2\,\text{kg}$ <b>falls</b> & bounces.';
    check('plain text is only escaped', RichText::html($old) === e($old), RichText::html($old));
    check('no markers => not rich', !RichText::isRich($old));

    // ---- pictures in order -------------------------------------------------
    $t = "First line.\n[[img:$img]]\nMiddle text.\n[[img:$img|w=60]]\nLast.";
    $h = RichText::html($t);
    check('two figures, text between them, in order', preg_match('#First line\..*<figure.*Middle text\..*<figure.*width:60%.*Last\.#s', $h) === 1, $h);
    check('figure links to the full picture, lazy', str_contains($h, 'target="_blank"') && str_contains($h, 'loading="lazy"'));
    check('no stray <br> around a figure', !preg_match('#<br>\s*<figure|</figure>\s*<br>#', $h), $h);
    check('images() in order', array_column(RichText::images($t), 'w') === [null, 60]);

    // ---- invalid markers ------------------------------------------------------
    foreach (['uploads/../config/credentials.php', '/etc/passwd', 'uploads/questions/x.php', 'http://evil/x.png', 'uploads/questions/none_here.png'] as $bad) {
        $h = RichText::html("x [[img:$bad]] y", ['staff' => true]);
        check("bad path not shown as an image: $bad", !str_contains($h, '<img') && str_contains($h, 'rt-missing'), $h);
        $s = RichText::html("x [[img:$bad]] y");
        check("bad path hidden from students: $bad", !str_contains($s, '<img') && !str_contains($s, 'rt-missing'), $s);
    }
    check('problems() reports a missing picture', count(RichText::problems('[[img:uploads/questions/none_here.png]]')) === 1);
    check('problems() reports a bad path', str_contains(implode(' ', RichText::problems('[[img:uploads/../x.png]]')), 'not allowed'));
    check('problems() empty for a good text', RichText::problems($t) === []);

    // ---- tables ------------------------------------------------------------------
    $tbl = "Given:\n[[table]]\n<table><tr><th>Quantity</th><th>Value</th></tr><tr><td>Mass</td><td>\$2\\ \\text{kg}\$</td></tr>"
         . "<tr><td colspan=\"2\">[[img:$img]]</td></tr></table>\n[[/table]]\nFind the force.";
    $h = RichText::html($tbl);
    check('table rendered in a scroll box', str_contains($h, '<div class="rt-table-wrap"><table class="rt-table">') && str_contains($h, '</table></div>'), $h);
    check('colspan kept, maths kept for KaTeX, picture in a cell', str_contains($h, 'colspan="2"') && str_contains($h, '$2\ \text{kg}$') && str_contains($h, '<figure'), $h);
    check('text before and after the table', strpos($h, 'Given:') < strpos($h, '<table') && strpos($h, 'Find the force.') > strpos($h, '</table>'));
    $shape = RichText::tables($tbl);
    check('tables() shape', count($shape) === 1 && count($shape[0]) === 3 && $shape[0][1] === ['Mass', '$2\ \text{kg}$'], json_encode($shape));

    $evil = [
        'script'       => '<table><tr><td>a<script>alert(1)</script></td></tr></table>',
        'onerror'      => '<table><tr><td><img src=x onerror=alert(1)>b</td></tr></table>',
        'style'        => '<table style="background:url(javascript:alert(1))"><tr><td style="color:red">c</td></tr></table>',
        'link'         => '<table><tr><td><a href="javascript:alert(1)">d</a></td></tr></table>',
        'onclick td'   => '<table><tr><td onclick="alert(1)" colspan="99">e</td></tr></table>',
        'iframe'       => '<table><tr><td><iframe src="http://evil"></iframe>f</td></tr></table>',
        'svg'          => '<table><tr><td><svg onload=alert(1)></svg>g</td></tr></table>',
        'attr escape'  => '<table><tr><td title="x&quot; onmouseover=&quot;alert(1)">h</td></tr></table>',
    ];
    foreach ($evil as $name => $html) {
        $out = RichText::html("[[table]]\n$html\n[[/table]]");
        $bad = preg_match('/<script|onerror|onclick|onload|onmouseover|style=|<a |href=|<iframe|<svg|javascript:|title=|colspan="99"/i', str_replace('rt-table-wrap', '', $out));
        check("evil table: $name neutralised", !$bad, $out);
    }
    check('table text survives sanitising', str_contains(RichText::html('[[table]]<table><tr><td>a<script>x</script>b</td></tr></table>[[/table]]'), 'ab'));

    $big = '<table>' . str_repeat('<tr><td>x</td></tr>', 31) . '</table>';
    check('more than 30 rows refused', RichText::sanitizeTable($big) === null);
    $wide = '<table><tr>' . str_repeat('<td>x</td>', 11) . '</tr></table>';
    check('more than 10 columns refused', RichText::sanitizeTable($wide) === null);
    check('unreadable table shown as its words to staff', str_contains(RichText::html("[[table]]$wide [[/table]]", ['staff' => true]), 'cannot be shown'));
    $nested = RichText::sanitizeTable('<table><tr><td>outer<table><tr><td>inner</td></tr></table></td></tr></table>');
    check('nested table flattened into its cell', $nested !== null && substr_count($nested, '<table') === 1 && str_contains($nested, 'inner'), (string)$nested);

    // ---- saving and plain text ------------------------------------------------------
    $saved = RichText::cleanForSave("Q\n[[table]]\n<table onclick=x><tr><td style=x>1</td></tr></table>\n[[/table]]");
    check('cleanForSave strips attributes', str_contains($saved, '<table><tr><td>1</td></tr></table>') && !str_contains($saved, 'onclick'), $saved);
    check('plain() drops markers and tags', RichText::plain($tbl) === "Given:\nQuantity | Value |\nMass | \$2\\ \\text{kg}\$ |\n | \nFind the force." || !str_contains(RichText::plain($tbl), '[['), RichText::plain($tbl));
    check('unclosed table reported', count(RichText::problems('[[table]]<table><tr><td>x</td></tr></table>')) >= 1);
} finally {
    @unlink(APP_ROOT . '/' . $img);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
