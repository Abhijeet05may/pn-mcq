<?php
// Writes tools/richtext_harness.html: the browser renderer checked
// against the PHP one, and the editor's buttons checked on a textarea.
// Then open it headless:
//   msedge --headless=new --dump-dom http://localhost/pn-mcq/tools/richtext_harness.html
require __DIR__ . '/../config/config.php';

@mkdir(UPLOAD_DIR . '/solutions', 0755, true);
$img = 'uploads/solutions/zz_js_harness.png';
file_put_contents(APP_ROOT . '/' . $img, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

$cases = [
    'plain'      => 'A ball of mass $2\,\text{kg}$ <b>falls</b> & bounces.',
    'two images' => "First line.\n[[img:$img]]\nMiddle text.\n[[img:$img|w=60]]\nLast.",
    'table'      => "Given:\n[[table]]\n<table><tr><th>Q</th><th>V</th></tr><tr><td rowspan=\"2\">Mass</td><td>\$2\$</td></tr><tr><td colspan=\"1\">[[img:$img]]</td></tr></table>\n[[/table]]\nFind it.",
    'evil'       => "[[table]]<table onclick=x><tr><td style=\"x\">a<script>alert(1)</script><img src=x onerror=alert(1)>b<a href=\"javascript:x\">c</a></td></tr></table>[[/table]]",
    'bad path'   => 'x [[img:uploads/../config/credentials.php]] y',
];
$php = [];
foreach ($cases as $k => $t) {
    $php[$k] = RichText::html($t, ['staff' => true]);
}
// Run from the command line, url() has no base; the harness sits in tools/.
$html = '<!doctype html><meta charset="utf-8"><title>harness</title><script>window.BASE_URL = "/pn-mcq/";</script>'
    . '<script src="../assets/js/rich-text.js"></script><script src="../assets/js/rich-editor.js"></script>'
    . '<pre id="out">running</pre><div id="scratch"></div><script>'
    . 'var CASES=' . json_encode($cases, JSON_HEX_TAG | JSON_HEX_AMP) . ';var PHP=' . json_encode($php, JSON_HEX_TAG | JSON_HEX_AMP) . ';var IMG=' . json_encode($img) . ';'
    . <<<'JS'
var res = [];
function check(name, ok, detail) { res.push((ok ? 'ok   ' : 'FAIL ') + name + (ok ? '' : '  -- ' + (detail || ''))); }
window.onerror = function (msg, src, line, col, err) {
    document.getElementById('out').textContent = res.join('\n') + '\nERROR ' + msg + ' line ' + line + '\n' + (err && err.stack);
};
// The same page structure from both renderers: the order of figures,
// tables and cells, their spans, and the text.
function sig(html) {
    var d = document.createElement('div');
    d.innerHTML = html;
    var out = [];
    (function walk(n) {
        n.childNodes.forEach(function (c) {
            if (c.nodeType === 3) { var t = c.data.replace(/\s+/g, ' ').trim(); if (t) out.push('"' + t + '"'); }
            else if (c.nodeType === 1) {
                var tag = c.tagName.toLowerCase();
                // The app's folder is not part of the comparison: PHP run from
                // the command line has no base, the browser has /pn-mcq.
                var a = ['colspan', 'rowspan', 'style', 'src'].filter(function (x) { return c.hasAttribute(x); })
                    .map(function (x) { return x + '=' + c.getAttribute(x).replace(/^\/pn-mcq/, ''); });
                out.push('<' + tag + (a.length ? ' ' + a.join(' ') : '') + '>');
                walk(c);
            }
        });
    })(d);
    return out.join(' ');
}
Object.keys(CASES).forEach(function (k) {
    var js = RichText.html(CASES[k], { staff: true });
    check('JS renders like PHP: ' + k, sig(js) === sig(PHP[k]), '\nJS : ' + sig(js) + '\nPHP: ' + sig(PHP[k]));
});
check('JS: no script, handlers, links or styles from a table',
    !/<script|onerror|onclick|href="javascript|style="x"/i.test(RichText.html(CASES.evil, { staff: true })));

// ---- the editor's buttons on a textarea ----------------------------------------
var host = document.getElementById('scratch');
host.innerHTML = '<textarea class="rich-editor" data-upload="x" data-kind="solution"></textarea><div class="katex-preview"></div>';
var ta = host.querySelector('textarea'), pv = host.querySelector('.katex-preview');
function redraw() { pv.innerHTML = RichText.html(ta.value, { staff: true }); RichEditor.decorate(ta, pv); }
ta.addEventListener('input', redraw);
RichEditor.setup(ta);
ta.value = 'Line one.\n[[img:' + IMG + ']]\nLine two.\nLine three.';
redraw();
function tool(k, label) {
    var bars = pv.querySelectorAll('.rt-tools');
    var b = Array.prototype.find.call(bars[k].querySelectorAll('button'), function (x) { return x.textContent === label; });
    b.click();
}
tool(0, '↓');
check('move down puts the picture after the next line', ta.value === 'Line one.\nLine two.\n[[img:' + IMG + ']]\nLine three.', JSON.stringify(ta.value));
tool(0, '↑'); tool(0, '↑');
check('move up twice puts it first', ta.value.indexOf('[[img:') === 0, JSON.stringify(ta.value));
window.prompt = function () { return '45'; };
tool(0, 'Size');
check('size writes |w=45', ta.value.indexOf('|w=45]]') !== -1, JSON.stringify(ta.value));
window.confirm = function () { return true; };
tool(0, 'Remove');
check('remove takes the marker out', ta.value.indexOf('[[img:') === -1 && ta.value.indexOf('Line two.') !== -1, JSON.stringify(ta.value));

// Insert a table, then use the grid.
ta.value = 'Before.';
ta.selectionStart = ta.selectionEnd = ta.value.length;
window.prompt = function () { return '3x2'; };
Array.prototype.find.call(host.querySelectorAll('.rt-toolbar button'), function (b) { return b.textContent === 'Insert table'; }).click();
var t = RichText.sanitizeTable(ta.value.match(/\[\[table\]\]([\s\S]*)\[\[\/table\]\]/)[1]);
check('insert table makes a 3 x 2 block with a header row', t && t.querySelectorAll('tr').length === 3 && t.querySelectorAll('th').length === 2, JSON.stringify(ta.value));
var grid = host.querySelector('.rt-grid');
check('the grid opens', !!grid);
var cells = grid.querySelectorAll('textarea');
cells[2].value = 'Mass'; cells[2].dispatchEvent(new Event('input'));
cells[3].value = '$2\\,kg$'; cells[3].dispatchEvent(new Event('input'));
check('typing in the grid writes the cell', ta.value.indexOf('<td>Mass</td><td>$2\\,kg$</td>') !== -1, JSON.stringify(ta.value));
cells[2].focus();
Array.prototype.find.call(grid.querySelectorAll('button'), function (b) { return b.textContent === 'Merge right'; }).click();
check('merge right makes colspan 2', /<td colspan="2">Mass \$2\\,kg\$<\/td>/.test(ta.value), JSON.stringify(ta.value));
Array.prototype.find.call(host.querySelectorAll('.rt-grid button'), function (b) { return b.textContent === '+ Row'; }).click();
check('+ Row adds a row', RichText.sanitizeTable(ta.value.match(/\[\[table\]\]([\s\S]*)\[\[\/table\]\]/)[1]).querySelectorAll('tr').length === 4, JSON.stringify(ta.value));
check('the text before the table is kept', ta.value.indexOf('Before.') === 0);

var fails = res.filter(function (r) { return r.indexOf('FAIL') === 0; }).length;
document.getElementById('out').textContent = res.join('\n') + '\n\n' + (res.length - fails) + ' passed, ' + fails + ' failed';
JS
    . '</script>';
file_put_contents(__DIR__ . '/richtext_harness.html', $html);
echo "written tools/richtext_harness.html\n";
