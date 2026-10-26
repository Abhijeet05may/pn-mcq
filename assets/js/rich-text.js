/*
 * The browser's twin of lib/RichText.php: question text with [[img:...]]
 * markers and [[table]]...[[/table]] blocks, as safe HTML, for live
 * previews. Keep the two in step.
 *
 * Nothing typed is put into the page as HTML except a table, and a table
 * is rebuilt from the same allowlist the server uses.
 */
(function () {
    'use strict';

    var IMG_RE = /\[\[img:([^\]|\s]{1,255})(?:\|w=(\d{1,3}))?\]\]/g;
    var TABLE_RE = /\[\[table\]\]([\s\S]*?)\[\[\/table\]\]/g;
    var PATH_RE = /^uploads\/(?:questions|solutions|options|passages|ai|temp\/[a-f0-9]{8,32})\/[A-Za-z0-9_\-]{1,120}\.(?:png|jpe?g|gif|webp|svg)$/i;
    var TAGS = ['table', 'thead', 'tbody', 'tr', 'th', 'td', 'br', 'b', 'i', 'sub', 'sup'];
    var DROP = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript', 'textarea', 'select', 'button', 'form', 'input', 'link', 'meta', 'title'];

    function esc(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    function base() {
        return (window.BASE_URL || '/').replace(/\/?$/, '/');
    }

    function figure(path, w, staff) {
        if (!PATH_RE.test(path) || path.indexOf('..') !== -1) {
            return staff ? '<span class="rt-missing">Image missing: ' + esc(path) + '</span>' : '';
        }
        var url = esc(base() + path);
        var style = w ? ' style="width:' + Math.max(10, Math.min(100, parseInt(w, 10))) + '%"' : '';
        return '<figure class="rt-fig" data-path="' + esc(path) + '"><a href="' + url + '" target="_blank" rel="noopener"><img src="' + url + '" alt="Figure" loading="lazy"' + style + '></a></figure>';
    }

    /** After html() is in the page: a picture that will not load shows the server's "missing" box. */
    function bind(el) {
        el.querySelectorAll('figure.rt-fig img').forEach(function (img) {
            img.addEventListener('error', function () {
                var fig = img.closest('figure');
                var box = document.createElement('span');
                box.className = 'rt-missing';
                box.textContent = 'Image missing: ' + (fig.getAttribute('data-path') || '');
                fig.replaceWith(box);
            }, { once: true });
        });
    }

    function copyAllowed(from, to, doc) {
        Array.prototype.forEach.call(from.childNodes, function (child) {
            if (child.nodeType === 3) {
                if (['TABLE', 'THEAD', 'TBODY', 'TR'].indexOf(to.tagName) === -1) to.appendChild(doc.createTextNode(child.data));
                return;
            }
            if (child.nodeType !== 1) return;
            var tag = child.tagName.toLowerCase();
            if (DROP.indexOf(tag) !== -1) return;
            if (TAGS.indexOf(tag) === -1 || tag === 'table') {
                if (tag === 'table' || tag === 'p' || tag === 'div') to.appendChild(doc.createTextNode(' '));
                copyAllowed(child, to, doc);
                return;
            }
            var el = doc.createElement(tag);
            if (tag === 'td' || tag === 'th') {
                ['colspan', 'rowspan'].forEach(function (a) {
                    var v = child.getAttribute(a);
                    if (v && /^\d+$/.test(v) && +v > 1 && +v <= 20) el.setAttribute(a, String(+v));
                });
            }
            to.appendChild(el);
            if (tag !== 'br') copyAllowed(child, el, doc);
        });
    }

    /** A clean <table> element, or null when it is not a usable table. */
    function sanitizeTable(html) {
        if (html.length > 20480) return null;
        var src = new DOMParser().parseFromString('<body>' + html + '</body>', 'text/html');
        var table = src.querySelector('table');
        if (!table) return null;
        var out = document.implementation.createHTMLDocument('');
        var t = out.createElement('table');
        copyAllowed(table, t, out);
        var rows = t.querySelectorAll('tr');
        if (!rows.length || rows.length > 30) return null;
        for (var i = 0; i < rows.length; i++) {
            var cols = 0;
            Array.prototype.forEach.call(rows[i].children, function (c) {
                if (c.tagName === 'TD' || c.tagName === 'TH') cols += Math.max(1, parseInt(c.getAttribute('colspan') || '1', 10));
            });
            if (!cols || cols > 10) return null;
        }
        return t;
    }

    function inline(s, staff) {
        s = s.replace(/\n*(\[\[img:[^\]]*\]\])\n*/g, '\x01$1\x01').replace(/^\n+|\n+$/g, '');
        var html = esc(s).replace(/\n/g, '<br>');
        html = html.replace(/\x01?\[\[img:([^\]|\s]{1,255})(?:\|w=(\d{1,3}))?\]\]\x01?/g, function (m, p, w) { return figure(p, w, staff); });
        return html.replace(/\x01/g, '');
    }

    function tableHtml(inner, staff) {
        var t = sanitizeTable(inner);
        if (!t) {
            var words = esc(inner.replace(/<\/t[dh]>/gi, ' | ').replace(/<[^>]*>/g, ''));
            return staff ? '<div class="rt-missing">This table cannot be shown. Its text: ' + words + '</div>' : '<p>' + words + '</p>';
        }
        t.className = 'rt-table';
        var html = t.outerHTML.replace(IMG_RE, function (m, p, w) { return figure(p, w, staff); });
        return '<div class="rt-table-wrap">' + html + '</div>';
    }

    /** Safe HTML for a question text. opts.staff shows missing pictures as a box. */
    function html(text, opts) {
        text = String(text == null ? '' : text);
        var staff = !!(opts && opts.staff);
        var out = '', pos = 0, m;
        TABLE_RE.lastIndex = 0;
        while ((m = TABLE_RE.exec(text)) !== null) {
            out += inline(text.slice(pos, m.index), staff);
            out += tableHtml(m[1], staff);
            pos = m.index + m[0].length;
        }
        return out + inline(text.slice(pos), staff);
    }

    /** Render maths in an element the way every page does. */
    function math(el, onError) {
        if (!window.renderMathInElement) return;
        renderMathInElement(el, {
            delimiters: [
                {left: '$$', right: '$$', display: true},
                {left: '\\[', right: '\\]', display: true},
                {left: '$', right: '$', display: false},
                {left: '\\(', right: '\\)', display: false}
            ],
            throwOnError: false,
            errorCallback: onError || function () {}
        });
        markLatex(el);
    }

    // LaTeX that did not become maths: a $ that is never closed, or a
    // command written outside $...$. KaTeX leaves both as ordinary text,
    // which reads like a typo and is easily missed. Staff screens show it
    // in red, with the reason on hover, so it gets fixed.
    var LEFTOVER = /\$[^$]*$|\\(?:[A-Za-z]+|[{}_^])(?:\s*\{[^{}]*\})*|[_^]\{[^{}]*\}/g;
    function markLatex(el) {
        if (!el || !document.createTreeWalker) return;
        var found = [];
        var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, {
            acceptNode: function (n) {
                var p = n.parentNode;
                if (!p || (p.closest && p.closest('.katex, .katex-error, .tex-bad, script, style, textarea'))) return NodeFilter.FILTER_REJECT;
                return /[$\\]|[_^]\{/.test(n.nodeValue) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT;
            }
        });
        while (walker.nextNode()) found.push(walker.currentNode);
        found.forEach(function (node) {
            var text = node.nodeValue, frag = document.createDocumentFragment(), pos = 0, m;
            LEFTOVER.lastIndex = 0;
            while ((m = LEFTOVER.exec(text)) !== null) {
                if (m[0] === '') { LEFTOVER.lastIndex++; continue; }
                frag.appendChild(document.createTextNode(text.slice(pos, m.index)));
                var bad = document.createElement('span');
                bad.className = 'tex-bad';
                bad.title = m[0].charAt(0) === '$'
                    ? 'LaTeX error: this $ is never closed, so the maths after it is not drawn.'
                    : 'LaTeX error: this is outside $ … $, so it is not drawn as maths.';
                bad.textContent = m[0];
                frag.appendChild(bad);
                pos = m.index + m[0].length;
            }
            if (pos === 0) return;
            frag.appendChild(document.createTextNode(text.slice(pos)));
            node.parentNode.replaceChild(frag, node);
        });
    }

    window.RichText = { html: html, bind: bind, sanitizeTable: sanitizeTable, math: math, markLatex: markLatex, esc: esc };
})();
