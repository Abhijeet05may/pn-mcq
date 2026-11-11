// The Exam Center screen with strict save off and keypad-only on: every
// change is saved as on the Modern screen, and the keyboard cannot type.
(function () {
    var out = [];
    function ok(c, l) { out.push((c ? 'PASS ' : 'FAIL ') + l); }
    function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
    function $(s) { return document.querySelector(s); }
    function $$(s) { return Array.prototype.slice.call(document.querySelectorAll(s)); }
    function pal() { return $$('#palette-grid button'); }
    function opts() { return $$('input[name=opt]'); }
    function lastSent(pred) {
        for (var i = __log.length - 1; i >= 0; i--) {
            var it = __log[i].items.filter(pred);
            if (it.length) return it[it.length - 1];
        }
        return null;
    }
    function done() {
        var pre = document.createElement('pre');
        pre.id = 'probe-out';
        pre.textContent = out.join('\n');
        document.body.appendChild(pre);
    }

    (async function () {
        try {
            await wait(300);
            var qid1 = QUIZ_DATA.sections[0].questions[0].id;
            var v = opts()[1].value;
            opts()[1].click();
            await wait(700);
            ok((lastSent(function (i) { return i.q === qid1; }) || {}).a === v, 'a pick is saved at once');
            pal()[1].click();
            pal()[0].click();
            ok(opts()[1].checked && pal()[0].classList.contains('ec-answered'), 'moving away keeps it: answered');
            $('#btn-clear').click();
            await wait(600);
            ok((lastSent(function (i) { return i.q === qid1; }) || {}).a === '' && pal()[0].classList.contains('ec-not-answered'), 'Clear Response removes it at once');

            var saIdx = QUIZ_DATA.sections.findIndex(function (s) { return s.questions.some(function (q) { return q.question_type === 'numerical'; }); });
            if (saIdx >= 0) {
                $$('.ec-tab')[saIdx].click();
                var box = $('#ans-numerical');
                ok(box.readOnly, 'keypad only: the box is read-only');
                var k = new KeyboardEvent('keydown', { key: '5', bubbles: true, cancelable: true });
                box.dispatchEvent(k);
                ok(k.defaultPrevented, 'keypad only: a digit key is refused');
                $('.ec-key[data-key="4"]').click();
                $('.ec-key[data-key="2"]').click();
                var saQ = QUIZ_DATA.sections[saIdx].questions[0].id;
                await wait(1300);
                ok((lastSent(function (i) { return i.q === saQ; }) || {}).a === '42', 'the keypad number is saved after a pause');
            } else {
                out.push('SKIP no numerical section');
            }

            // Time up: what is on screen counts, as on the Modern screen.
            $$('.ec-tab')[0].click();
            pal()[2].click();
            var q3 = QUIZ_DATA.sections[0].questions[2].id;
            var w = opts()[3].value;
            opts()[3].click();
            __serverLeft = 0;
            var realNow = Date.now.bind(Date);
            Date.now = function () { return realNow() + 4 * 3600 * 1000; };
            await wait(1300);
            var items = JSON.parse(__submitted || '[]');
            ok(items.some(function (i) { return i.q === q3 && i.a === w; }), 'time up: the last pick on screen is counted');
        } catch (e) {
            out.push('ERROR ' + e.message + ' ' + e.stack);
        }
        done();
    })();
})();
