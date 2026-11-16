// The Exam Center screen with strict save (the default), driven through
// its own buttons by tools/test_quiz_ui.php. Saves are stubbed; __log holds
// every request the engine sent.
(function () {
    var out = [];
    function ok(c, l) { out.push((c ? 'PASS ' : 'FAIL ') + l); }
    function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
    function $(s) { return document.querySelector(s); }
    function $$(s) { return Array.prototype.slice.call(document.querySelectorAll(s)); }
    function pal() { return $$('#palette-grid button'); }
    function tabs() { return $$('.ec-tab'); }
    function state(i) {
        var b = pal()[i];
        return ['answered', 'not-answered', 'not-visited', 'marked-answered', 'marked'].filter(function (s) { return b.classList.contains('ec-' + s); })[0];
    }
    function qno() { return $('#ec-qno').textContent; }
    function opts() { return $$('input[name=opt]'); }
    function sent(pred) {
        return __log.some(function (e) { return e.items.some(pred); });
    }
    function lastSent(pred) {
        for (var i = __log.length - 1; i >= 0; i--) {
            var it = __log[i].items.filter(pred);
            if (it.length) return it[it.length - 1];
        }
        return null;
    }
    function key(k) { $('.ec-key[data-key="' + k + '"]').click(); }
    function done() {
        var pre = document.createElement('pre');
        pre.id = 'probe-out';
        pre.textContent = out.join('\n');
        document.body.appendChild(pre);
    }

    (async function () {
        try {
            await wait(300);
            ok(document.body.classList.contains('ec') && !!$('#ec-panel'), 'Exam Center screen drawn');
            ok(tabs().length === QUIZ_DATA.sections.length && tabs()[0].classList.contains('active'), 'one tab per section, first active (' + tabs().length + ')');
            ok(qno() === '1' && $('#ec-qtype').textContent === 'MCQ', 'opens on question 1, MCQ');
            ok(state(0) === 'not-answered' && pal()[0].classList.contains('is-current'), 'question 1 is visited at the start (red) and highlighted');
            ok(state(1) === 'not-visited', 'question 2 not visited');
            ok(/^\d+:\d\d$/.test($('#timer-display').textContent), 'clock MMM:SS ' + $('#timer-display').textContent);
            ok(/SECTION 1 \(Maximum Marks: \d+\)/.test($('.ec-secbox').textContent), 'section box: ' + $('.ec-secbox-title').textContent);
            ok(/Marks for correct answer: 3 \| Negative Marks: 1\.0/.test($('#ec-marks').textContent), 'marks row: ' + $('#ec-marks').textContent);
            ok($('#count-not-ans').textContent === '1' && $('#count-not-vis').textContent === String(pal().length - 1), 'legend counts the section');
            ok(/Answered: \d/.test(tabs()[0].querySelector('.ec-tip').textContent), 'tab tooltip has the counts');

            // Strict save: a pick alone is not saved, and moving away discards it.
            var o = opts();
            var pickVal = o[2].value;
            o[2].click();
            await wait(700);
            var qid1 = QUIZ_DATA.sections[0].questions[0].id;
            ok(!sent(function (i) { return i.q === qid1 && i.a !== ''; }), 'a pick alone is not saved');
            pal()[1].click();
            await wait(50);
            ok(qno() === '2' && state(1) === 'not-answered', 'palette jump: question 2 now visited');
            pal()[0].click();
            await wait(50);
            ok(opts().every(function (x) { return !x.checked; }) && state(0) === 'not-answered', 'the unsaved pick was discarded');

            // Save & Next saves and moves on.
            opts()[2].click();
            $('#btn-save-next').click();
            await wait(600);
            ok(qno() === '2' && state(0) === 'answered', 'Save & Next: answered (green), on question 2');
            ok(lastSent(function (i) { return i.q === qid1; }).a === pickVal, 'Save & Next sent the answer ' + pickVal);
            ok($('#count-ans').textContent === '1', 'legend: 1 answered');

            // Offline: Save & Next is kept on the device and sent on reconnect.
            __net = 'down';
            pal()[3].click();
            var q4o = QUIZ_DATA.sections[0].questions[3].id;
            var v4 = opts()[0].value;
            opts()[0].click();
            $('#btn-save-next').click();
            await wait(700);
            var stored = JSON.parse(localStorage.getItem('pnq_pending_' + QUIZ_DATA.attemptId) || '{}');
            ok(stored[q4o] && stored[q4o].a === v4, 'offline: the saved answer is kept on the device');
            ok(!$('#sync-banner').hidden && /waiting|offline/i.test($('#sync-banner').textContent), 'compact sync banner: ' + $('#sync-banner').textContent);
            __net = 'ok';
            window.dispatchEvent(new Event('online'));
            await wait(600);
            ok($('#sync-banner').hidden && lastSent(function (i) { return i.q === q4o; }).a === v4, 'back online: sent, banner gone');
            // Question 4 was the last of the section, so Save & Next left it.
            tabs()[0].click();
            pal()[1].click();

            // Mark for Review & Next, without then with an answer.
            $('#btn-mark-next').click();
            await wait(50);
            ok(state(1) === 'marked' && qno() === '3', 'Mark & Next without an answer: marked (purple)');
            opts()[0].click();
            $('#btn-mark-next').click();
            await wait(50);
            ok(state(2) === 'marked-answered' && qno() === '4', 'Mark & Next with an answer: marked and answered');
            ok(!!pal()[2].querySelector('.ec-tick') && getComputedStyle(pal()[2].querySelector('.ec-tick')).display !== 'none', 'its green tick shows');

            // Clear Response under strict save: the screen only, until saved.
            pal()[0].click();
            await wait(50);
            ok(opts().some(function (x) { return x.checked; }), 'the saved answer is shown on return');
            var before = __log.length;
            $('#btn-clear').click();
            await wait(500);
            ok(opts().every(function (x) { return !x.checked; }) && state(0) === 'answered', 'Clear Response clears the screen, the saved answer stays');
            ok(!__log.slice(before).some(function (e) { return e.items.some(function (i) { return i.q === qid1 && i.a === ''; }); }), 'nothing removed on the server yet');
            $('#btn-save-next').click();
            await wait(600);
            ok(state(0) === 'not-answered' && lastSent(function (i) { return i.q === qid1; }).a === '', 'saving the empty response removes it: not answered');

            // The last question of a section moves on to the next section.
            var n1 = QUIZ_DATA.sections[0].questions.length;
            pal()[n1 - 1].click();
            $('#btn-save-next').click();
            await wait(50);
            ok(tabs()[1].classList.contains('active') && qno() === '1' && $('#ec-qtype').textContent === 'MSQ', 'Save & Next at the end of a section opens the next section');
            ok(/Partial Marks/.test($('.ec-secbox').textContent) && /\+3/.test($('.ec-secbox').textContent) && /choosing ONLY \(A\) will get \+1 mark;/.test($('.ec-secbox').textContent),
                'one-or-more section box: partial marks and the worked example');
            ok($$('input[type=checkbox][name=opt]').length >= 2, 'MSQ uses tick boxes');

            // Numerical: the keypad.
            var saIdx = QUIZ_DATA.sections.findIndex(function (s) { return s.questions.some(function (q) { return q.question_type === 'numerical'; }); });
            if (saIdx >= 0) {
                tabs()[saIdx].click();
                await wait(50);
                var box = $('#ans-numerical');
                ok($('#ec-qtype').textContent === 'SA' && !!box && /NUMERICAL VALUE/.test($('.ec-secbox').textContent), 'SA question with its section box');
                ok(box.getAttribute('inputmode') === 'none', 'the box never opens a phone keyboard');
                key('1'); key('2'); key('.'); key('5'); key('.');
                ok(box.value === '12.5', 'keypad: one decimal point (' + box.value + ')');
                key('-');
                ok(box.value === '12.5', 'keypad: minus refused after digits');
                key('left'); key('left'); key('left'); key('left');
                key('-');
                ok(box.value === '-12.5', 'arrows move the cursor; minus at the front (' + box.value + ')');
                // Cursor after "-" (1), two steps right (3): Backspace takes the "2".
                key('right'); key('right'); key('back');
                ok(box.value === '-1.5', 'Backspace deletes before the cursor (' + box.value + ')');
                key('clear');
                ok(box.value === '', 'Clear All');
                key('7'); key('.'); key('2'); key('5');
                var k1 = new KeyboardEvent('keydown', { key: 'a', bubbles: true, cancelable: true });
                box.dispatchEvent(k1);
                var k2 = new KeyboardEvent('keydown', { key: '5', bubbles: true, cancelable: true });
                box.dispatchEvent(k2);
                ok(k1.defaultPrevented && !k2.defaultPrevented, 'keyboard: letters refused, digits allowed (keypad-only is off)');
                box.value = '7.2x5';
                box.dispatchEvent(new Event('input', { bubbles: true }));
                ok(box.value === '7.25', 'typed junk is undone (' + box.value + ')');
                var saQ = QUIZ_DATA.sections[saIdx].questions[0].id;
                await wait(1300);
                ok(!sent(function (i) { return i.q === saQ && i.a !== ''; }), 'a typed number is not saved on its own');
                $('#btn-save-next').click();
                await wait(600);
                ok(lastSent(function (i) { return i.q === saQ; }).a === '7.25', 'Save & Next saves the number');
            } else {
                out.push('SKIP no numerical section');
            }

            // The very last question: Save & Submit saves and opens the
            // summary; Mark for Review stays put with a note.
            tabs()[tabs().length - 1].click();
            await wait(50);
            pal()[pal().length - 1].click();
            var lastNo = qno();
            ok($('#btn-save-next').textContent === QUIZ_UI.text.save_submit && $('#btn-mark-next').textContent === QUIZ_UI.text.mark,
                'last question: the buttons read Save & Submit and Mark for Review');
            $('#btn-save-next').click();
            await wait(50);
            ok(qno() === lastNo && !$('#submit-summary').hidden, 'last question: Save & Submit opens the summary');
            $('#summary-cancel').click();
            $('#btn-mark-next').click();
            await wait(50);
            ok(qno() === lastNo && !$('#ec-last-note').hidden, 'last question: Mark for Review stays, note shown');
            pal()[0].click();
            ok($('#btn-save-next').textContent === QUIZ_UI.text.save_next, 'away from the last question it reads Save & Next again');
            ok($('#ec-last-note').hidden, 'the note goes on moving away');

            // Windows.
            $('#ec-open-paper').click();
            ok(!$('#ec-paper-modal').hidden && $$('#ec-paper-body .ec-paper-q').length === pal().length
                && $$('#ec-paper-body input').length === 0, 'Question Paper: every question of the section, nothing to answer');
            $('#ec-paper-modal [data-close]').click();
            ok($('#ec-paper-modal').hidden, 'Question Paper closes');
            $('#ec-open-instr').click();
            ok(!$('#ec-instr-modal').hidden && /INSTRUCTIONS TO CANDIDATES/.test($('#ec-instr-modal').textContent), 'Instructions window');
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
            ok($('#ec-instr-modal').hidden, 'Escape closes it');

            // Folding the panel.
            $('#ec-collapse').click();
            ok(document.body.classList.contains('ec-folded') && getComputedStyle($('#ec-panel')).display === 'none', 'the chevron folds the panel');
            $('#ec-collapse').click();
            ok(!document.body.classList.contains('ec-folded'), 'and brings it back');

            // Summary.
            $('#btn-submit-test').click();
            ok(!$('#submit-summary').hidden && $$('#summary-body tr').length === QUIZ_DATA.sections.length, 'submit summary, a row per section');
            $('#summary-cancel').click();
            ok($('#submit-summary').hidden, 'No, go back');

            // Time runs out with a pick on screen that was never saved.
            tabs()[1].click();
            await wait(50);
            pal()[2].click();
            var q4 = QUIZ_DATA.sections[1].questions[2].id;
            opts()[1].click();
            __serverLeft = 0;
            var realNow = Date.now.bind(Date);
            Date.now = function () { return realNow() + 4 * 3600 * 1000; };
            await wait(1300);
            var items = JSON.parse(__submitted || '[]');
            ok(__submitted !== null && !$('#timeup-overlay').hidden, 'paper handed in at zero, overlay shown');
            var it4 = items.filter(function (i) { return i.q === q4; })[0];
            ok(it4 && it4.a === '', 'the unsaved pick is not counted (' + JSON.stringify(it4) + ')');
            ok(items.some(function (i) { return i.a === pickVal || i.a === '7.25'; }), 'saved answers are in the hand-in');
            before = __log.length;
            $('#btn-save-next').click();
            await wait(300);
            ok(__log.length === before, 'locked after time up');
        } catch (e) {
            out.push('ERROR ' + e.message + ' ' + e.stack);
        }
        done();
    })();
})();
