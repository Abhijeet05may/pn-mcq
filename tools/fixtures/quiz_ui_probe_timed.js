// Run inside the saved test screen by tools/test_quiz_ui.php --timed, on
// either screen: a paper of three sections on their own clocks, a minute
// each, ending a section early allowed. Section A runs out (time is moved
// on), B is left with "Next section", C hands the paper in at zero.
(function () {
    var out = [];
    function ok(c, l) { out.push((c ? 'PASS ' : 'FAIL ') + l); }
    function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
    function $(s) { return document.querySelector(s); }
    function $$(s) { return Array.prototype.slice.call(document.querySelectorAll(s)); }
    function tabs() { return $$('.section-tab'); }
    function done() {
        var pre = document.createElement('pre');
        pre.id = 'probe-out';
        pre.textContent = out.join('\n');
        document.body.appendChild(pre);
    }
    var E = QuizEngine;
    var realNow = Date.now.bind(Date);
    var shift = 0;
    Date.now = function () { return realNow() + shift; };

    (async function () {
        try {
            await wait(800);
            var T = QUIZ_DATA.timing;
            ok(T && T.sections.length === 3 && T.current === T.sections[0].id, 'the paper is timed by section, the first open');
            ok(tabs().length === 3 && tabs()[0].classList.contains('active'), 'the first tab is the open one');
            ok(tabs()[1].disabled && tabs()[2].disabled && tabs()[1].classList.contains('locked'), 'later sections are locked');
            ok(/section/i.test($('#timer-label').textContent), 'the clock shows the section\'s time');
            var n1 = QUIZ_DATA.sections[0].questions.length;
            ok($$('#palette-grid button').length === n1, 'the palette shows the open section only');
            tabs()[1].click();
            await wait(200);
            ok(E.currentSection() === 0, 'a locked tab does not open');

            $$('#palette-grid button')[n1 - 1].click();
            await wait(200);
            $('input[name="opt"]').click();
            $('#btn-save-next').click();
            await wait(300);
            ok(E.currentSection() === 0 && E.current().localIdx === n1 - 1, 'Save & Next stops at the section\'s last question');
            ok(/^save$/i.test($('#btn-save-next').textContent.trim()) && $('#submit-summary').hidden,
                'there it reads Save, not Save & Submit, and opens no summary');
            var btn = $('#btn-submit-test');
            ok(!btn.hidden && /next/i.test(btn.textContent), 'before the last section the button offers the next section');
            if ($('#btn-submit-bar')) {
                ok(/next section/i.test($('#btn-submit-bar').textContent), 'so does the phone bar\'s copy');
            }
            ok(E.submit() === false && __submitted === null, 'the paper cannot be handed in before its last section');

            // Section A's minute runs out with nobody touching anything.
            shift += 61 * 1000;
            await wait(1500);
            ok(E.currentSection() === 1, 'when a section\'s time is up the next opens by itself');
            ok(tabs()[0].disabled && tabs()[0].classList.contains('locked') && tabs()[1].classList.contains('active'), 'the section behind is locked');
            ok(!$('#timeup-overlay').hidden, 'a notice says the section changed');
            ok(__log.some(function (l) { return l.items.some(function (i) { return i.q === QUIZ_DATA.sections[0].questions[n1 - 1].id && i.a !== ''; }); }), 'the answer on screen when the section ended was sent');
            await wait(2800);
            ok($('#timeup-overlay').hidden, 'the notice goes away');

            window.confirm = function () { return true; };
            window.alert = function () {};
            window.__nextId = T.sections[2].id;
            btn.click();
            await wait(900);
            var req = __log.filter(function (l) { return /next_section/.test(l.url); }).pop();
            ok(req && String(req.sectionId) === String(T.sections[1].id), '"Next section" asks the server, naming the section left');
            ok(E.currentSection() === 2, 'the last section opens');
            await wait(2800);
            ok(!btn.hidden && !/next/i.test(btn.textContent), 'in the last section the button hands in');
            tabs()[0].click();
            tabs()[1].click();
            await wait(200);
            ok(E.currentSection() === 2, 'a closed section does not open again');

            __serverLeft = 0;
            shift += 3 * 3600 * 1000;
            await wait(1500);
            ok(__submitted !== null, 'the paper is handed in when time runs out');
        } catch (e) {
            out.push('ERROR ' + e.message + ' ' + e.stack);
        }
        done();
    })();
})();
