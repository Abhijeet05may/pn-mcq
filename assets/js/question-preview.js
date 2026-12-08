/*
 * The question editor's live preview and its option rows (1.99.0).
 *
 * The preview draws the question as a student would see it on the test
 * screen, from what is in the form now, saved or not: the passage above it,
 * the text with its maths, pictures and tables (the same renderer as the
 * student's screen, assets/js/rich-text.js), the figure, and the options or
 * the answer box. "Show answer" adds the key and the solution. It reads the
 * form and never writes to it.
 *
 * It also gives the fifth and sixth options a Remove button (the first four
 * are always there and must be filled), and stops a save with an empty one
 * of the first four, before the server has to say so.
 *
 * It runs beside assets/js/qbank.js, which still switches the type, the
 * answer areas and the "Add option" button: ids and names stay as qbank.js
 * expects them.
 */
(function () {
    'use strict';

    var form = document.getElementById('question-form');
    var live = document.getElementById('qe-live');
    if (!form) return;

    var MIN = 4, MAX = 6;
    var LETTERS = 'abcdef';

    function $(id) { return document.getElementById(id); }
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    }
    function typeNow() {
        var t = form.querySelector('input[name="question_type"]:checked');
        return t ? t.value : 'single';
    }
    function rowShown(i) {
        var row = $('option-row-' + i);
        return !!row && row.style.display !== 'none';
    }
    function optionCount() {
        var n = MIN;
        for (var i = MIN + 1; i <= MAX; i++) { if (rowShown(i)) n = i; }
        return n;
    }

    /* ---------- pictures: a file just chosen shows at once ---------- */

    var chosen = {};   // input name -> data URL of a file picked and not saved yet
    function storedPicture(name) {
        // The thumbnail beside the file box holds the stored picture, or the
        // one qbank.js drew from a file just picked.
        var input = form.querySelector('input[type="file"][name="' + name + '"]');
        if (!input) return '';
        var remove = form.querySelector('input[name="remove_' + name + '"]');
        if (remove && remove.checked && !chosen[name]) return '';
        if (chosen[name]) return chosen[name];
        var thumb = input.dataset.preview ? $(input.dataset.preview) : null;
        var img = thumb ? thumb.querySelector('img') : null;
        return img ? img.getAttribute('src') : '';
    }
    form.querySelectorAll('input[type="file"]').forEach(function (input) {
        input.addEventListener('change', function () {
            var name = input.name;
            if (!input.files || !input.files[0]) { delete chosen[name]; schedule(); return; }
            var reader = new FileReader();
            reader.onload = function (e) { chosen[name] = e.target.result; schedule(); };
            reader.readAsDataURL(input.files[0]);
        });
    });

    /* ---------- drawing ---------- */

    function mathIn(node) {
        if (!window.renderMathInElement) return;
        try {
            window.renderMathInElement(node, {
                delimiters: [
                    { left: '$$', right: '$$', display: true },
                    { left: '\\[', right: '\\]', display: true },
                    { left: '$', right: '$', display: false },
                    { left: '\\(', right: '\\)', display: false }
                ],
                throwOnError: false,
                errorColor: getComputedStyle(document.documentElement).getPropertyValue('--state-danger').trim() || undefined
            });
            if (window.RichText && window.RichText.markLatex) window.RichText.markLatex(node);
        } catch (e) { /* the box below the field already names the fault */ }
    }
    function rich(text, cls) {
        var box = el('div', cls);
        if (window.RichText) {
            box.innerHTML = window.RichText.html(String(text || ''), { staff: true });
            window.RichText.bind(box);
        } else {
            box.textContent = String(text || '');
        }
        return box;
    }
    function picture(src, cls) {
        var fig = el('div', 'qe-live-fig' + (cls ? ' ' + cls : ''));
        var img = el('img');
        img.src = src;
        img.alt = 'Figure';
        fig.appendChild(img);
        return fig;
    }

    var passages = {};
    (function () {
        var data = $('qe-passage-data');
        if (data) { try { passages = JSON.parse(data.textContent || '{}'); } catch (e) { passages = {}; } }
    })();

    function draw() {
        if (!live) return;
        var body = $('qe-live-body');
        if (!body) return;
        var type = typeNow();
        var showKey = !!($('qe-live-key') && $('qe-live-key').checked);
        var frag = document.createDocumentFragment();

        // The passage the question belongs to, above it, as on the test screen.
        if (type === 'passage') {
            var pid = ($('f-passage') || {}).value || '';
            var p = passages[pid];
            if (p) {
                var pb = el('div', 'qe-live-passage');
                // Not its title: a title is often the text's first words, cut inside its maths.
                pb.appendChild(el('div', 'qe-live-tag', 'Passage'));
                pb.appendChild(rich(p.c, 'qe-live-text'));
                if (p.img) pb.appendChild(picture(p.img));
                frag.appendChild(pb);
            } else {
                frag.appendChild(el('p', 'qe-live-note', 'Choose the passage to see it here.'));
            }
        }

        var qText = ($('f-question') || {}).value || '';
        var head = el('div', 'qe-live-qhead');
        head.appendChild(el('span', 'qe-live-qno', 'Q.'));
        var kind = { single: 'Single correct', multiple: 'One or more correct', numerical: 'Numerical answer', passage: 'Passage', subjective: 'Written answer' }[type] || '';
        if (kind) head.appendChild(el('span', 'qe-live-kind', kind));
        frag.appendChild(head);

        if (qText.trim() === '') {
            frag.appendChild(el('p', 'qe-live-note', 'The question shows here as you type it.'));
        } else {
            frag.appendChild(rich(qText, 'qe-live-text'));
        }
        var qPic = storedPicture('image');
        if (qPic) frag.appendChild(picture(qPic));

        var inFigure = !!($('f-options-in-figure') && $('f-options-in-figure').checked);
        var keys = [];
        form.querySelectorAll('.correct-tick:checked').forEach(function (t) { keys.push(parseInt(t.value, 10)); });

        if (type === 'numerical') {
            var nb = el('div', 'qe-live-num');
            nb.appendChild(el('span', 'qe-live-num-label', 'Your answer'));
            var box = el('div', 'qe-live-num-box');
            var ans = ($('f-num-ans') || {}).value || '';
            var tol = ($('f-num-tol') || {}).value || '';
            box.textContent = showKey && ans !== '' ? ans + (tol !== '' && parseFloat(tol) > 0 ? '  (± ' + tol + ')' : '') : '';
            if (showKey && ans !== '') box.classList.add('is-key');
            nb.appendChild(box);
            if (showKey && ans === '') nb.appendChild(el('p', 'qe-live-warn', 'No answer typed yet.'));
            frag.appendChild(nb);
        } else if (type === 'subjective') {
            var wb = el('div', 'qe-live-num');
            wb.appendChild(el('span', 'qe-live-num-label', 'The student writes the answer or adds photos of the working.'));
            frag.appendChild(wb);
        } else {
            var list = el('ol', 'qe-live-opts' + (type === 'multiple' ? ' is-multi' : ''));
            var n = optionCount();
            for (var i = 1; i <= n; i++) {
                var li = el('li', 'qe-live-opt');
                var isKey = keys.indexOf(i) >= 0;
                if (showKey && isKey) li.classList.add('is-key');
                li.appendChild(el('span', 'qe-live-mark', LETTERS.charAt(i - 1)));
                var cell = el('div', 'qe-live-opt-body');
                if (inFigure && i <= MIN) {
                    cell.appendChild(el('span', 'qe-live-note', 'Option (' + LETTERS.charAt(i - 1) + ') in the figure'));
                } else {
                    var t = ($('f-opt' + i) || {}).value || '';
                    var oPic = storedPicture('option' + i + '_image');
                    if (t.trim() === '' && !oPic) {
                        cell.appendChild(el('span', 'qe-live-empty', 'Empty'));
                        li.classList.add('is-empty');
                    }
                    if (t.trim() !== '') cell.appendChild(rich(t, 'qe-live-text'));
                    if (oPic) cell.appendChild(picture(oPic, 'is-small'));
                }
                li.appendChild(cell);
                if (showKey && isKey) li.appendChild(el('span', 'qe-live-tick', '✓'));
                list.appendChild(li);
            }
            frag.appendChild(list);
            if (showKey && !keys.length) frag.appendChild(el('p', 'qe-live-warn', 'No right option marked yet.'));
            if (!showKey) {
                frag.appendChild(el('p', 'qe-live-hint', type === 'multiple' ? 'The student may pick more than one.' : 'The student picks one.'));
            }
        }

        if (showKey) {
            var sol = ($('f-solution') || {}).value || '';
            var sPic = storedPicture('solution_image');
            var sb = el('div', 'qe-live-sol');
            sb.appendChild(el('div', 'qe-live-tag', 'Solution'));
            if (sol.trim() === '' && !sPic) sb.appendChild(el('p', 'qe-live-note', 'No solution written.'));
            if (sol.trim() !== '') sb.appendChild(rich(sol, 'qe-live-text'));
            if (sPic) sb.appendChild(picture(sPic));
            frag.appendChild(sb);
        }

        body.innerHTML = '';
        body.appendChild(frag);
        mathIn(body);
    }

    var timer = null;
    function schedule() {
        clearTimeout(timer);
        timer = setTimeout(draw, 200);
    }

    /* ---------- options: Remove on the last extra one ---------- */

    function addButton() {
        var wrap = $('add-option-wrap');
        return wrap ? wrap.querySelector('button') : null;
    }
    function syncOptions() {
        var n = optionCount();
        for (var i = 1; i <= MAX; i++) {
            var btn = form.querySelector('[data-remove-option="' + i + '"]');
            if (btn) btn.hidden = !(i > MIN && i === n);
        }
        var wrap = $('add-option-wrap');
        if (wrap) {
            wrap.hidden = n >= MAX;
            wrap.style.display = n >= MAX ? 'none' : '';
            var b = addButton();
            if (b) b.textContent = '+ Add option ' + LETTERS.charAt(n);
        }
    }
    function removeOption(i) {
        if (i <= MIN || i !== optionCount()) return;
        var row = $('option-row-' + i);
        if (!row) return;
        var ta = $('f-opt' + i);
        if (ta) { ta.value = ''; ta.classList.remove('is-missing'); }
        var file = form.querySelector('input[type="file"][name="option' + i + '_image"]');
        if (file) {
            file.value = '';
            delete chosen[file.name];
            var thumb = file.dataset.preview ? $(file.dataset.preview) : null;
            // A stored picture is taken off on save; a file only picked is simply dropped.
            var remove = form.querySelector('input[name="remove_option' + i + '_image"]');
            if (remove) remove.checked = true;
            else if (thumb) thumb.innerHTML = '<span class="qe-thumb-none">No picture</span>';
        }
        var tick = row.querySelector('.correct-tick');
        if (tick) tick.checked = false;
        var pv = $('preview-opt' + i);
        if (pv) pv.innerHTML = '';
        row.style.display = 'none';
        syncOptions();
        form.dispatchEvent(new Event('change', { bubbles: true }));
        schedule();
        var prev = $('f-opt' + (i - 1));
        if (prev) prev.focus();
    }
    form.querySelectorAll('[data-remove-option]').forEach(function (btn) {
        btn.addEventListener('click', function () { removeOption(parseInt(btn.dataset.removeOption, 10)); });
    });
    // qbank.js shows the next row; this then moves the Remove button to it.
    var add = addButton();
    // A row brought back keeps "Remove this picture" ticked, where the teacher can see it and untick it.
    if (add) add.addEventListener('click', function () { setTimeout(function () { syncOptions(); schedule(); }, 0); });

    /* ---------- the first four must be filled ---------- */

    function emptyRequired() {
        var type = typeNow();
        if (type === 'numerical' || type === 'subjective') return null;
        if ($('f-options-in-figure') && $('f-options-in-figure').checked) return null;
        for (var i = 1; i <= optionCount(); i++) {
            var ta = $('f-opt' + i);
            if (!ta) continue;
            var hasPic = !!storedPicture('option' + i + '_image');
            if (ta.value.trim() === '' && !hasPic) return ta;
        }
        return null;
    }
    form.addEventListener('submit', function (ev) {
        var ta = emptyRequired();
        form.querySelectorAll('.qe-opt textarea.is-missing').forEach(function (t) { t.classList.remove('is-missing'); });
        var msg = $('qe-opt-missing');
        if (!ta) { if (msg) msg.hidden = true; return; }
        ev.preventDefault();
        ev.stopImmediatePropagation();
        ta.classList.add('is-missing');
        if (msg) {
            var n = parseInt(ta.id.replace('f-opt', ''), 10);
            var letter = LETTERS.charAt(n - 1);
            msg.textContent = n <= MIN
                ? 'Option (' + letter + ') is empty. Write it or give it a picture: options (a) to (d) are needed.'
                : 'Option (' + letter + ') is empty. Write it, give it a picture, or remove it.';
            msg.hidden = false;
        }
        ta.scrollIntoView({ behavior: 'smooth', block: 'center' });
        ta.focus({ preventScroll: true });
    }, true);
    form.addEventListener('input', function (ev) {
        if (ev.target.classList && ev.target.classList.contains('is-missing') && ev.target.value.trim() !== '') {
            ev.target.classList.remove('is-missing');
            var msg = $('qe-opt-missing');
            if (msg && !form.querySelector('textarea.is-missing')) msg.hidden = true;
        }
    });

    /* ---------- open and close on a small screen ---------- */

    function openLive() {
        if (!live) return;
        draw();
        live.classList.add('is-open');
        document.documentElement.classList.add('qe-live-lock');
        var close = live.querySelector('[data-qe-live-close]');
        if (close) close.focus();
    }
    function closeLive() {
        if (!live) return;
        live.classList.remove('is-open');
        document.documentElement.classList.remove('qe-live-lock');
    }
    document.querySelectorAll('[data-qe-live-open]').forEach(function (b) { b.addEventListener('click', openLive); });
    document.querySelectorAll('[data-qe-live-close]').forEach(function (b) { b.addEventListener('click', closeLive); });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && live && live.classList.contains('is-open')) closeLive();
    });

    /* ---------- start ---------- */

    form.addEventListener('input', schedule);
    form.addEventListener('change', schedule);
    if ($('qe-live-key')) $('qe-live-key').addEventListener('change', draw);
    function start() { syncOptions(); draw(); }
    // KaTeX loads with defer: draw once it is there.
    if (document.readyState === 'complete') start(); else window.addEventListener('load', start);
})();
