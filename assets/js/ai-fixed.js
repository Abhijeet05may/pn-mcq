/*
 * The AI fixed questions page: draw the maths, refuse "Accept" on a fix
 * whose LaTeX KaTeX cannot draw, show a word-by-word diff of the source
 * text, and the keyboard shortcuts.
 */
(function () {
    'use strict';

    // ---- maths, and the KaTeX check ----------------------------------------
    document.querySelectorAll('.fix-card').forEach(function (card) {
        var broken = false;
        card.querySelectorAll('.tex').forEach(function (el) {
            window.RichText.math(el);
            window.RichText.bind(el);
        });
        card.querySelectorAll('.fix-after').forEach(function (el) {
            if (el.querySelector('.katex-error')) broken = true;
        });
        if (broken) {
            var badge = card.querySelector('.katex-bad');
            if (badge) badge.hidden = false;
            card.querySelectorAll('.fix-accept').forEach(function (b) {
                b.disabled = true;
                b.title = 'KaTeX cannot draw the new text. Use "Edit then accept" to correct it.';
            });
        }
    });

    // ---- word diff ------------------------------------------------------------
    function tokens(s) { return s.match(/\s+|[^\s]+/g) || []; }

    /** Longest common subsequence of tokens; small texts only. */
    function diff(a, b) {
        var A = tokens(a), B = tokens(b);
        if (A.length * B.length > 4000000) return null;
        var n = A.length, m = B.length, i, j;
        var L = [];
        for (i = 0; i <= n; i++) { L.push(new Uint16Array(m + 1)); }
        for (i = n - 1; i >= 0; i--) {
            for (j = m - 1; j >= 0; j--) {
                L[i][j] = A[i] === B[j] ? L[i + 1][j + 1] + 1 : Math.max(L[i + 1][j], L[i][j + 1]);
            }
        }
        var out = [];
        i = 0; j = 0;
        while (i < n && j < m) {
            if (A[i] === B[j]) { out.push(['=', A[i]]); i++; j++; }
            else if (L[i + 1][j] >= L[i][j + 1]) { out.push(['-', A[i++]]); }
            else { out.push(['+', B[j++]]); }
        }
        while (i < n) out.push(['-', A[i++]]);
        while (j < m) out.push(['+', B[j++]]);
        return out;
    }

    document.querySelectorAll('.fix-card').forEach(function (card) {
        var src = {};
        try { src = JSON.parse(card.querySelector('.fix-sources').textContent || '{}'); } catch (e) { /* no diff */ }
        card.querySelectorAll('.fix-diff-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var field = btn.getAttribute('data-field');
                var box = card.querySelector('.fix-diff[data-field="' + field + '"]');
                if (!box) return;
                if (!box.hidden) { box.hidden = true; btn.textContent = 'Show changes'; return; }
                if (!box.childNodes.length) {
                    var pair = src[field] || ['', ''];
                    var d = diff(pair[0], pair[1]);
                    if (!d) { box.textContent = 'Too long to compare word by word.'; }
                    else {
                        d.forEach(function (part) {
                            var span = document.createElement(part[0] === '=' ? 'span' : (part[0] === '-' ? 'del' : 'ins'));
                            span.textContent = part[1];
                            box.appendChild(span);
                        });
                    }
                }
                box.hidden = false;
                btn.textContent = 'Hide changes';
            });
        });
    });

    // ---- bulk ticks -------------------------------------------------------------
    var all = document.getElementById('bulk-all');
    var go = document.getElementById('bulk-go');
    if (all && go) {
        var boxes = Array.prototype.slice.call(document.querySelectorAll('.bulk-cb'));
        var refresh = function () { go.disabled = !boxes.some(function (b) { return b.checked; }); };
        all.disabled = !boxes.length;
        all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); refresh(); });
        boxes.forEach(function (b) { b.addEventListener('change', refresh); });
        refresh();
    }

    // ---- keyboard: A accept, R reject, E edit, J/K next and previous ------------
    var cards = Array.prototype.slice.call(document.querySelectorAll('.fix-card'));
    var at = 0;
    function focus(i) {
        if (!cards.length) return;
        at = Math.max(0, Math.min(cards.length - 1, i));
        cards.forEach(function (c) { c.classList.remove('is-focus'); });
        cards[at].classList.add('is-focus');
        cards[at].scrollIntoView({ block: 'start', behavior: 'smooth' });
    }
    document.addEventListener('keydown', function (ev) {
        if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
        var t = ev.target;
        if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable)) return;
        var card = cards[at];
        var key = ev.key.toLowerCase();
        var press = function (sel) {
            var b = card && card.querySelector(sel);
            if (!b || b.disabled) return false;
            ev.preventDefault();
            b.click();
            return true;
        };
        if (key === 'j') { ev.preventDefault(); focus(at + 1); }
        else if (key === 'k') { ev.preventDefault(); focus(at - 1); }
        else if (key === 'a') press('[data-key="accept"]') || press('[data-key="verify"]');
        else if (key === 'r') press('[data-key="reject"]');
        else if (key === 'e') press('[data-key="edit"]');
    });
    if (cards.length) cards[0].classList.add('is-focus');
})();
