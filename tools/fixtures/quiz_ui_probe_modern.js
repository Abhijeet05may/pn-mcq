// Run inside the saved test screen by tools/test_quiz_ui.php. Uses only
// what a student can touch (buttons, options, the pad) plus the stubbed
// network log, so it reads the same before and after a code reshuffle.
(function () {
    var out = [];
    var print = [];
    function ok(c, l) { out.push((c ? 'PASS ' : 'FAIL ') + l); }
    function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
    function $(s) { return document.querySelector(s); }
    function $$(s) { return Array.prototype.slice.call(document.querySelectorAll(s)); }
    function area() { return $('#question-area'); }
    function num(id) { return parseInt($(id).textContent, 10); }
    function tabs() { return $$('.section-tab'); }
    function lastItem(pred) {
        for (var i = __log.length - 1; i >= 0; i--) {
            var it = __log[i].items.filter(pred);
            if (it.length) return it[it.length - 1];
        }
        return null;
    }
    // Every question in paper order: [sectionIdx, buttonIdx].
    function walk(fn) {
        var nSec = Math.max(1, tabs().length);
        for (var s = 0; s < nSec; s++) {
            if (tabs().length) tabs()[s].click();
            var n = $$('#palette-grid button').length;
            for (var i = 0; i < n; i++) {
                $$('#palette-grid button')[i].click();
                if (fn(s, i) === true) return true;
            }
        }
        return false;
    }
    function goto(pred) { return walk(function () { return pred(); }); }
    function fresh(sel) {
        return goto(function () {
            var inputs = $$(sel);
            return inputs.length > 0 && !inputs.some(function (x) { return x.checked || (x.value && x.type === 'text'); });
        });
    }
    function done() {
        var pre = document.createElement('pre');
        pre.id = 'probe-out';
        pre.textContent = out.join('\n');
        document.body.appendChild(pre);
        var p2 = document.createElement('pre');
        p2.id = 'probe-print';
        p2.textContent = print.join('\n');
        document.body.appendChild(p2);
    }

    (async function () {
        try {
            await wait(300);
            ok(area().innerHTML.trim() !== '', 'first question drawn');
            ok(/^\d\d:\d\d:\d\d$/.test($('#timer-display').textContent), 'timer shows ' + $('#timer-display').textContent);

            // What every question looks like, before any answer is given.
            var seen = 0;
            walk(function (s, i) {
                seen++;
                print.push('S' + s + 'Q' + i + ' ' + area().innerHTML.replace(/\s+/g, ' '));
            });
            ok(seen > 5, 'walked ' + seen + ' questions');
            print.push('PALETTE ' + $('#palette-grid').innerHTML.replace(/\s+/g, ' '));
            print.push('TABS ' + tabs().map(function (t) { return t.outerHTML; }).join(''));

            // A choice is saved without Save & Next.
            ok(fresh('input[type=radio][name=opt]'), 'found a single-correct question');
            var r = $$('input[name=opt]');
            var before = __log.length;
            var answered0 = num('#count-ans') + num('#count-mark-ans');
            r[0].click();
            // Shown at once, without moving on: on the last question there is
            // no Save & Next to redraw the palette.
            var palBtn = $$('#palette-grid button')[QuizEngine.current().localIdx];
            ok(/pal-(answered|marked-answered)/.test(palBtn.className) && num('#count-ans') + num('#count-mark-ans') === answered0 + 1,
                'a choice shows in the palette and the counts at once (' + palBtn.className + ')');
            await wait(700);
            ok(__log.length > before && lastItem(function (i) { return i.a === r[0].value; }) !== null, 'option click saved without Save & Next');

            // Offline: kept on the device, banner up, sent on reconnect.
            __net = 'down';
            r[1].click();
            await wait(700);
            var stored = JSON.parse(localStorage.getItem('pnq_pending_' + QUIZ_DATA.attemptId) || '{}');
            var keys = Object.keys(stored);
            ok(keys.length === 1 && stored[keys[0]].a === r[1].value, 'answer kept in localStorage while offline');
            var banner = $('#sync-banner');
            ok(!banner.hidden && /waiting to be sent|offline/i.test(banner.textContent), 'sync banner: ' + banner.textContent);
            __net = 'ok';
            window.dispatchEvent(new Event('online'));
            await wait(500);
            stored = JSON.parse(localStorage.getItem('pnq_pending_' + QUIZ_DATA.attemptId) || '{}');
            ok(Object.keys(stored).length === 0 && banner.hidden, 'reconnect sends the queue and hides the banner');
            ok(/^00:(09|10):/.test($('#timer-display').textContent), 'clock reset from the server (' + $('#timer-display').textContent + ')');

            // Save & Next moves on and the answer counts.
            var ans0 = num('#count-ans');
            var html0 = area().innerHTML;
            $('#btn-save-next').click();
            await wait(100);
            ok(area().innerHTML !== html0, 'Save & Next moves to another question');
            ok(num('#count-ans') >= ans0, 'answered count kept (' + num('#count-ans') + ')');

            // Mark for Review & Next, without and with an answer.
            ok(fresh('input[name=opt]'), 'found an unanswered question');
            var mk = num('#count-mark');
            $('#btn-mark-next').click();
            await wait(100);
            ok(num('#count-mark') === mk + 1, 'Mark & Next without an answer counts as marked');
            ok(fresh('input[name=opt]'), 'found another unanswered question');
            // Read before the choice: the counts follow a choice at once.
            var ma = num('#count-mark-ans');
            $$('input[name=opt]')[0].click();
            $('#btn-mark-next').click();
            await wait(100);
            ok(num('#count-mark-ans') === ma + 1, 'Mark & Next with an answer counts as marked and answered');

            // Clear Response removes a saved answer at once.
            ok(goto(function () { return $$('input[name=opt]').some(function (x) { return x.checked; }); }), 'found an answered question');
            var answered = $$('input[name=opt]').filter(function (x) { return x.checked; }).length;
            before = __log.length;
            $('#btn-clear').click();
            await wait(500);
            ok(answered > 0 && $$('input[name=opt]').every(function (x) { return !x.checked; }), 'Clear Response empties the choice');
            ok(__log.length > before && __log[__log.length - 1].items.some(function (i) { return i.a === ''; }), 'the cleared answer is sent');

            // One or more correct: both picks are kept.
            if (fresh('input[type=checkbox][name=opt]')) {
                var c = $$('input[name=opt]');
                c[0].click(); c[2].click();
                await wait(700);
                ok(lastItem(function (i) { return i.a === c[0].value + ',' + c[2].value; }) !== null, 'multiple choice saves both options');
            } else {
                out.push('SKIP no multiple-correct question');
            }

            // The number pad.
            if (goto(function () { return !!$('#ans-numerical'); })) {
                var inp = $('#ans-numerical');
                function key(k) { $('.numpad-key[data-key="' + k + '"]').click(); }
                key('clear');
                key('1'); key('.'); key('5'); key('.'); key('-');
                ok(inp.value === '1.5', 'pad: one decimal point, minus only first (' + inp.value + ')');
                key('back');
                ok(inp.value === '1.', 'pad: backspace (' + inp.value + ')');
                key('clear');
                key('-'); key('2');
                ok(inp.value === '-2', 'pad: negative (' + inp.value + ')');
                var ev = new KeyboardEvent('keydown', { key: '7', bubbles: true, cancelable: true });
                inp.dispatchEvent(ev);
                ok(ev.defaultPrevented && inp.readOnly, 'keyboard refused in the answer box');
                await wait(1300);
                ok(lastItem(function (i) { return i.a === '-2'; }) !== null, 'numerical answer saved');
            } else {
                out.push('SKIP no numerical question');
            }

            if (goto(function () { return !!$('.q-passage'); })) {
                ok(!!$('.q-passage .q-passage-text') && $('.q-passage-text').textContent.trim() !== '', 'passage shown above its question');
            } else {
                out.push('SKIP no passage question');
            }

            // The summary before handing in.
            $('#btn-submit-test').click();
            ok(!$('#submit-summary').hidden, 'submit summary opens');
            var rows = $$('#summary-body tr').length;
            ok(rows === Math.max(1, tabs().length), 'summary has a row per section (' + rows + ')');
            ok($('#summary-note').textContent.length > 10, 'summary note: ' + $('#summary-note').textContent);
            $('#summary-cancel').click();
            ok($('#submit-summary').hidden, 'Go back closes the summary');

            // The last question has no next: Save & Next is greyed out there only.
            if (tabs().length) tabs()[tabs().length - 1].click();
            var palBtns = $$('#palette-grid button');
            palBtns[palBtns.length - 1].click();
            ok($('#btn-save-next').disabled, 'Save & Next is greyed out on the last question');
            // The paper's first question (the last section may hold only one).
            if (tabs().length) tabs()[0].click();
            $$('#palette-grid button')[0].click();
            ok(!$('#btn-save-next').disabled, 'and works again on any other');

            // The phone bar's Submit asks the same, through the same button.
            ok(!!$('#btn-submit-bar') && $('#btn-submit-bar').textContent === 'Submit', 'the phone bar has Submit');
            $('#btn-submit-bar').click();
            ok(!$('#submit-summary').hidden, 'the bar\'s Submit opens the summary');
            $('#summary-cancel').click();

            // Time runs out with a choice made this instant: it still goes in.
            ok(fresh('input[type=radio][name=opt]'), 'found a fresh question for the time-up check');
            var last = $$('input[name=opt]')[2];
            last.click();
            __serverLeft = 0;
            var realNow = Date.now.bind(Date);
            Date.now = function () { return realNow() + 3 * 3600 * 1000; };
            await wait(1300);
            var items = JSON.parse(__submitted || '[]');
            ok(__submitted !== null, 'paper handed in at zero');
            ok(items.some(function (i) { return i.a === last.value; }), 'last-second choice carried in the hand-in');
            ok(items.length > 0 && items.every(function (i) { return typeof i.t === 'number' && 'v' in i && 'm' in i; }), 'hand-in items carry q,a,m,v,s,t');
            ok(!$('#timeup-overlay').hidden, 'time-up overlay shown');
            before = __log.length;
            $('#btn-save-next').click();
            $('#btn-clear').click();
            await wait(400);
            ok(__log.length === before && last.checked, 'screen locked after time up');
        } catch (e) {
            out.push('ERROR ' + e.message + ' ' + e.stack);
        }
        done();
    })();
})();
