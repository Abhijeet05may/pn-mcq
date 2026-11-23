/*
 * Editing pictures and tables inside a question or solution box.
 *
 * Works on a <textarea class="rich-editor"> followed by its
 * .katex-preview. The text stays the source: every button here only
 * rewrites [[img:...]] markers and [[table]] blocks in it, then fires
 * "input" so the preview redraws through RichText.html().
 *
 *   data-upload="<url of qbank/rich_image.php>"
 *   data-kind="question" | "solution"
 *   data-target="import"  (pictures go to the import's staging folder)
 */
(function () {
    'use strict';

    var IMG = /\[\[img:([^\]|\s]{1,255})(?:\|w=(\d{1,3}))?\]\]/g;
    var TABLE = /\[\[table\]\]([\s\S]*?)\[\[\/table\]\]/g;

    function csrf() {
        var el = document.querySelector('input[name="_csrf"]');
        return el ? el.value : '';
    }

    function changed(ta) {
        ta.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function insertAtCursor(ta, block) {
        var s = ta.selectionStart != null ? ta.selectionStart : ta.value.length;
        var e = ta.selectionEnd != null ? ta.selectionEnd : s;
        var before = ta.value.slice(0, s), after = ta.value.slice(e);
        // A block sits on lines of its own.
        if (before && !/\n$/.test(before)) block = '\n' + block;
        if (after && !/^\n/.test(after)) block = block + '\n';
        ta.value = before + block + after;
        ta.selectionStart = ta.selectionEnd = (before + block).length;
        changed(ta);
    }

    /** Every marker in the text, in order, with where it sits. */
    function markers(text) {
        var out = [], m;
        IMG.lastIndex = 0;
        while ((m = IMG.exec(text)) !== null) out.push({ at: m.index, len: m[0].length, path: m[1], w: m[2] || null });
        return out;
    }

    function inTable(text, at) {
        var m;
        TABLE.lastIndex = 0;
        while ((m = TABLE.exec(text)) !== null) {
            if (at > m.index && at < m.index + m[0].length) return m;
        }
        return null;
    }

    function upload(ta, file) {
        var fd = new FormData();
        fd.append('_csrf', csrf());
        fd.append('file', file);
        fd.append('kind', ta.dataset.kind || 'question');
        if (ta.dataset.target) fd.append('target', ta.dataset.target);
        return fetch(ta.dataset.upload, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server.' }; })
            .then(function (res) {
                if (!res.ok) { alert(res.error || 'The picture was not saved.'); return null; }
                return res.path;
            });
    }

    function pickFile(then) {
        var input = document.createElement('input');
        input.type = 'file';
        input.accept = '.png,.jpg,.jpeg,.gif,.webp';
        input.addEventListener('change', function () { if (input.files[0]) then(input.files[0]); });
        input.click();
    }

    // ---- one marker -------------------------------------------------------

    function replaceMarker(ta, k, fn) {
        var list = markers(ta.value), m = list[k];
        if (!m) return;
        var next = fn(m);
        ta.value = ta.value.slice(0, m.at) + next + ta.value.slice(m.at + m.len);
        if (next === '') ta.value = ta.value.replace(/\n{3,}/g, '\n\n').replace(/^\n+|\n+$/g, '');
        changed(ta);
    }

    function markerText(path, w) {
        return '[[img:' + path + (w ? '|w=' + w : '') + ']]';
    }

    /** Move a picture past the line above or below it. */
    function move(ta, k, dir) {
        var list = markers(ta.value), m = list[k];
        if (!m || inTable(ta.value, m.at)) return;
        var lines = ta.value.split('\n'), pos = 0, at = -1;
        for (var i = 0; i < lines.length; i++) {
            if (m.at >= pos && m.at < pos + lines[i].length + 1) { at = i; break; }
            pos += lines[i].length + 1;
        }
        if (at < 0) return;
        // The marker gets its own line first, if it shares one.
        var own = lines[at].trim() === ta.value.substr(m.at, m.len);
        if (!own) {
            var line = lines[at], off = m.at - pos;
            var parts = [line.slice(0, off).trim(), line.substr(off, m.len), line.slice(off + m.len).trim()].filter(Boolean);
            lines.splice.apply(lines, [at, 1].concat(parts));
            at = parts.indexOf(line.substr(off, m.len)) + at;
        }
        var to = at + dir;
        while (to >= 0 && to < lines.length && lines[to].trim() === '') to += dir;
        if (to < 0 || to >= lines.length) return;
        // A table moves as one piece: jump over its whole block.
        if (lines[to].indexOf(dir < 0 ? '[[/table]]' : '[[table]]') !== -1) {
            while (to >= 0 && to < lines.length && lines[to].indexOf(dir < 0 ? '[[table]]' : '[[/table]]') === -1) to += dir;
            if (to < 0 || to >= lines.length) return;
        }
        var item = lines.splice(at, 1)[0];
        lines.splice(to, 0, item);
        ta.value = lines.join('\n');
        changed(ta);
    }

    function controls(ta, preview) {
        var figs = preview.querySelectorAll('figure.rt-fig, .rt-missing');
        var list = markers(ta.value);
        // Figures in the preview and markers in the text line up one to
        // one, in order, except unreadable tables; give up rather than guess.
        if (figs.length !== list.length) return;
        figs.forEach(function (fig, k) {
            var bar = document.createElement('div');
            bar.className = 'rt-tools';
            var inT = !!inTable(ta.value, list[k].at);
            [
                ['↑', 'Move up', function () { move(ta, k, -1); }, inT],
                ['↓', 'Move down', function () { move(ta, k, 1); }, inT],
                ['Size', 'Width as a percentage of the page', function () {
                    var w = prompt('Width, as a percentage of the page (10 to 100). Leave empty for the natural size.', list[k].w || '');
                    if (w === null) return;
                    w = w.trim() === '' ? null : Math.max(10, Math.min(100, parseInt(w, 10) || 100));
                    replaceMarker(ta, k, function (m) { return markerText(m.path, w); });
                }],
                ['Replace', 'Replace this picture', function () {
                    pickFile(function (file) {
                        upload(ta, file).then(function (path) {
                            if (path) replaceMarker(ta, k, function (m) { return markerText(path, m.w); });
                        });
                    });
                }],
                ['Remove', 'Remove this picture', function () {
                    if (confirm('Remove this picture from the text?')) replaceMarker(ta, k, function () { return ''; });
                }]
            ].forEach(function (b) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-sm';
                btn.textContent = b[0];
                btn.title = b[1];
                btn.disabled = !!b[3];
                btn.addEventListener('click', b[2]);
                bar.appendChild(btn);
            });
            fig.insertAdjacentElement('afterend', bar);
        });
    }

    // ---- tables -------------------------------------------------------------

    /** The table block around the cursor, if any. */
    function tableAtCursor(ta) {
        var pos = ta.selectionStart || 0, m;
        TABLE.lastIndex = 0;
        while ((m = TABLE.exec(ta.value)) !== null) {
            if (pos >= m.index && pos <= m.index + m[0].length) return { at: m.index, len: m[0].length, inner: m[1] };
        }
        return null;
    }

    /** A grid model from a table: rows of { html, colspan, rowspan }, and whether row 1 is a header. */
    function model(inner) {
        var t = window.RichText.sanitizeTable(inner);
        var rows = [];
        var header = false;
        if (t) {
            Array.prototype.forEach.call(t.querySelectorAll('tr'), function (tr, r) {
                var cells = [];
                Array.prototype.forEach.call(tr.children, function (c) {
                    if (r === 0 && c.tagName === 'TH') header = true;
                    cells.push({ html: c.innerHTML.replace(/<br>/g, '\n'), colspan: +(c.getAttribute('colspan') || 1), rowspan: +(c.getAttribute('rowspan') || 1) });
                });
                rows.push(cells);
            });
        }
        return { rows: rows, header: header };
    }

    function build(g) {
        var esc = function (s) { return s.replace(/\n/g, '<br>'); };
        var html = '<table>';
        g.rows.forEach(function (cells, r) {
            var tag = r === 0 && g.header ? 'th' : 'td';
            html += '<tr>';
            cells.forEach(function (c) {
                html += '<' + tag + (c.colspan > 1 ? ' colspan="' + c.colspan + '"' : '') + (c.rowspan > 1 ? ' rowspan="' + c.rowspan + '"' : '') + '>'
                    + esc(c.html) + '</' + tag + '>';
            });
            html += '</tr>';
        });
        return '[[table]]\n' + html + '</table>\n[[/table]]';
    }

    /**
     * Cell text is kept as typed, as HTML: the allowlist on the server
     * (and RichText.sanitizeTable here) decides what of it survives. Plain
     * text with < or & in it is escaped first, so "a < b" stays text.
     */
    function cellValueToHtml(v) {
        if (/<\/?(b|i|sub|sup|br)\b/i.test(v)) return v;
        return v.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    function gridEditor(ta, host) {
        var found = tableAtCursor(ta);
        if (!found) { alert('Put the cursor inside a table in the box first, or use "Insert table".'); return; }
        var g = model(found.inner);
        if (!g.rows.length) { alert('This table cannot be read. Use "View source" to fix it.'); }
        var panel = document.createElement('div');
        panel.className = 'rt-grid panel';
        var sel = { r: 0, c: 0 };

        function cols() { return Math.max.apply(null, g.rows.map(function (r) { return r.length; }).concat([1])); }

        function draw() {
            panel.innerHTML = '';
            var bar = document.createElement('div');
            bar.className = 'rt-grid-bar';
            [
                ['+ Row', function () { var n = []; for (var i = 0; i < cols(); i++) n.push({ html: '', colspan: 1, rowspan: 1 }); g.rows.splice(sel.r + 1, 0, n); }],
                ['− Row', function () { if (g.rows.length > 1) g.rows.splice(sel.r, 1); sel.r = Math.min(sel.r, g.rows.length - 1); }],
                ['+ Column', function () { g.rows.forEach(function (r) { r.splice(Math.min(sel.c + 1, r.length), 0, { html: '', colspan: 1, rowspan: 1 }); }); }],
                ['− Column', function () { g.rows.forEach(function (r) { if (r.length > 1) r.splice(Math.min(sel.c, r.length - 1), 1); }); sel.c = 0; }],
                ['Merge right', function () {
                    var row = g.rows[sel.r], c = row[sel.c], n = row[sel.c + 1];
                    if (!n) return;
                    c.colspan += n.colspan; if (n.html.trim()) c.html += ' ' + n.html; row.splice(sel.c + 1, 1);
                }],
                ['Merge down', function () {
                    var c = g.rows[sel.r][sel.c], below = g.rows[sel.r + c.rowspan];
                    if (!below || !below[sel.c]) return;
                    if (below[sel.c].html.trim()) c.html += '\n' + below[sel.c].html;
                    below.splice(sel.c, 1); c.rowspan += 1;
                }],
                [g.header ? 'Header row: on' : 'Header row: off', function () { g.header = !g.header; }],
                ['View source', function () { source(); }, true],
                ['Done', function () { apply(); panel.remove(); }, true]
            ].forEach(function (b) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-sm' + (b[0] === 'Done' ? ' btn-primary' : '');
                btn.textContent = b[0];
                btn.addEventListener('click', function () { b[1](); if (!b[2]) { apply(); draw(); } });
                bar.appendChild(btn);
            });
            panel.appendChild(bar);
            var t = document.createElement('table');
            t.className = 'rt-grid-table';
            g.rows.forEach(function (cells, r) {
                var tr = document.createElement('tr');
                cells.forEach(function (c, ci) {
                    var td = document.createElement('td');
                    if (c.colspan > 1) td.colSpan = c.colspan;
                    if (c.rowspan > 1) td.rowSpan = c.rowspan;
                    if (r === sel.r && ci === sel.c) td.className = 'is-sel';
                    var input = document.createElement('textarea');
                    input.rows = 1;
                    input.className = 'form-control';
                    input.value = c.html.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
                    input.setAttribute('aria-label', 'Row ' + (r + 1) + ', cell ' + (ci + 1));
                    input.addEventListener('focus', function () {
                        sel = { r: r, c: ci };
                        panel.querySelectorAll('td.is-sel').forEach(function (x) { x.className = ''; });
                        td.className = 'is-sel';
                    });
                    input.addEventListener('input', function () { c.html = cellValueToHtml(input.value); apply(); });
                    td.appendChild(input);
                    tr.appendChild(td);
                });
                t.appendChild(tr);
            });
            var wrap = document.createElement('div');
            wrap.className = 'rt-table-wrap';
            wrap.appendChild(t);
            panel.appendChild(wrap);
            var hint = document.createElement('p');
            hint.className = 'hint';
            hint.textContent = 'Click a cell to choose it for the buttons. Maths in $...$ and pictures as [[img:...]] work inside cells. Bold, italic, sub and superscript can be typed as <b>, <i>, <sub>, <sup>.';
            panel.appendChild(hint);
        }

        function apply() {
            var cur = tableAtCursorAt(found.at);
            if (!cur) return;
            var block = build(g);
            ta.value = ta.value.slice(0, cur.at) + block + ta.value.slice(cur.at + cur.len);
            found.len = block.length;
            changed(ta);
        }

        function tableAtCursorAt(at) {
            TABLE.lastIndex = at;
            var m = TABLE.exec(ta.value);
            return m && m.index === at ? { at: m.index, len: m[0].length } : null;
        }

        function source() {
            var cur = tableAtCursorAt(found.at);
            if (!cur) return;
            var box = prompt('The table as HTML. Only table, tr, th, td, br, b, i, sub and sup are kept, with colspan and rowspan.',
                ta.value.substr(cur.at, cur.len).replace(/^\[\[table\]\]\n?|\n?\[\[\/table\]\]$/g, ''));
            if (box === null) return;
            ta.value = ta.value.slice(0, cur.at) + '[[table]]\n' + box.trim() + '\n[[/table]]' + ta.value.slice(cur.at + cur.len);
            changed(ta);
            g = model(box);
            draw();
        }

        draw();
        host.appendChild(panel);
    }

    function insertTable(ta, host) {
        var size = prompt('Rows × columns, for example 3x2 (at most 30 rows and 10 columns).', '3x2');
        if (!size) return;
        var m = size.match(/(\d+)\s*[x×*,]\s*(\d+)/i);
        if (!m) return;
        var rows = Math.max(1, Math.min(30, +m[1])), cols = Math.max(1, Math.min(10, +m[2]));
        var html = '<table>';
        for (var r = 0; r < rows; r++) {
            html += '<tr>';
            for (var c = 0; c < cols; c++) html += r === 0 ? '<th>Heading</th>' : '<td></td>';
            html += '</tr>';
        }
        html += '</table>';
        insertAtCursor(ta, '[[table]]\n' + html + '\n[[/table]]');
        // Put the cursor inside the new table and open the grid.
        var at = ta.value.lastIndexOf('[[table]]', ta.selectionStart);
        ta.selectionStart = ta.selectionEnd = at + 2;
        gridEditor(ta, host);
    }

    // A "match the lists" question (decision F54): JEE Advanced and NEET ask
    // it as single correct, so it is a table and four coded options, not a
    // type of its own. Fills only what is empty; the teacher writes the rest.
    function insertListMatch(ta, host) {
        var rows = '<tr><th>List-I</th><th>List-II</th></tr>';
        ['A', 'B', 'C', 'D'].forEach(function (l, i) {
            rows += '<tr><td>(' + l + ') </td><td>(' + ['P', 'Q', 'R', 'S'][i] + ') </td></tr>';
        });
        insertAtCursor(ta, 'Match List-I with List-II.\n[[table]]\n<table>' + rows + '</table>\n[[/table]]\nChoose the correct answer from the options given below.');
        var form = ta.form;
        if (form) {
            ['A-P, B-Q, C-R, D-S', 'A-Q, B-P, C-S, D-R', 'A-R, B-S, C-P, D-Q', 'A-S, B-R, C-Q, D-P'].forEach(function (code, i) {
                var o = form.elements['option' + (i + 1)];
                if (o && !o.value.trim()) {
                    o.value = code;
                    o.dispatchEvent(new Event('input', { bubbles: true }));
                }
            });
            var single = form.querySelector('input[name="question_type"][value="single"]');
            if (single && !single.checked) single.click();
        }
        var at = ta.value.lastIndexOf('[[table]]', ta.selectionStart);
        ta.selectionStart = ta.selectionEnd = at + 2;
        gridEditor(ta, host);
    }

    // ---- set up --------------------------------------------------------------

    function setup(ta) {
        var host = document.createElement('div');
        host.className = 'rt-editor-tools';
        var bar = document.createElement('div');
        bar.className = 'rt-toolbar';
        [
            ['Insert image here', function () {
                pickFile(function (file) {
                    upload(ta, file).then(function (path) { if (path) insertAtCursor(ta, markerText(path)); });
                });
            }],
            ['Insert table', function () { insertTable(ta, host); }],
            ['Edit table at cursor', function () { gridEditor(ta, host); }]
        ].concat(ta.name === 'question' ? [['List match (List-I / List-II)', function () { insertListMatch(ta, host); }]] : []).forEach(function (b) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-sm';
            btn.textContent = b[0];
            btn.addEventListener('click', b[1]);
            bar.appendChild(btn);
        });
        host.appendChild(bar);
        ta.insertAdjacentElement('beforebegin', host);
    }

    window.RichEditor = {
        setup: setup,
        /** Called by the preview after it redraws. */
        decorate: function (ta, preview) {
            if (ta.classList.contains('rich-editor') && ta.dataset.upload) controls(ta, preview);
        }
    };

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('textarea.rich-editor[data-upload]').forEach(setup);
    });
})();
