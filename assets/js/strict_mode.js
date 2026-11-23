/*
 * Strict mode on the test screen (migration 080, decision F60): the paper is
 * sat in full screen. Leaving it covers the paper until the student comes
 * back, and the engine counts it for staff; right-click and copying are off.
 * Nothing is handed in because of it: a call or a notification leaves full
 * screen too, and an iPhone cannot enter it at all (there leaving the page is
 * still counted as a tab switch). This file only draws; QuizEngine counts,
 * keeps and sends. Loaded after either screen.
 */
(function () {
    'use strict';
    if (typeof QuizEngine === 'undefined' || !QuizEngine.strict) return;
    const E = QuizEngine;
    const root = document.documentElement;
    const canFull = !!(root.requestFullscreen || root.webkitRequestFullscreen)
        && document.fullscreenEnabled !== false && document.webkitFullscreenEnabled !== false;
    const isFull = () => !!(document.fullscreenElement || document.webkitFullscreenElement);
    const enter = () => {
        const p = root.requestFullscreen ? root.requestFullscreen() : (root.webkitRequestFullscreen ? root.webkitRequestFullscreen() : null);
        if (p && p.catch) p.catch(() => { /* refused: the cover stays */ });
    };

    const cover = document.createElement('div');
    cover.className = 'strict-cover';
    cover.setAttribute('role', 'dialog');
    cover.setAttribute('aria-modal', 'true');
    cover.setAttribute('aria-labelledby', 'strict-title');
    cover.innerHTML = '<div class="strict-box"><h2 id="strict-title"></h2><p id="strict-text"></p><button type="button" class="strict-go"></button></div>';
    cover.hidden = true;
    document.body.appendChild(cover);
    const title = cover.querySelector('h2');
    const text = cover.querySelector('p');
    const go = cover.querySelector('button');

    function show(t, p, b) {
        title.textContent = t;
        text.textContent = p;
        go.textContent = b;
        cover.hidden = false;
        go.focus();
    }

    if (canFull) {
        go.addEventListener('click', enter);
        if (!isFull()) {
            show('This test is sat in full screen',
                'Leaving full screen covers the paper and is counted; your teacher sees how often. The clock keeps running all the time.',
                'Start in full screen');
        }
        const changed = () => {
            if (isFull()) {
                cover.hidden = true;
                return;
            }
            if (E.handingIn() || E.isTimeUp()) return;
            const n = E.noteFullscreenExit();
            show('You left full screen',
                'That is counted: ' + n + (n === 1 ? ' time' : ' times') + ' so far. Go back to full screen to carry on; the clock has not stopped.',
                'Back to full screen');
        };
        document.addEventListener('fullscreenchange', changed);
        document.addEventListener('webkitfullscreenchange', changed);
    } else {
        go.addEventListener('click', () => { cover.hidden = true; });
        show('Full screen is not available here',
            'This device cannot show the test in full screen. Leaving the test page is still counted.',
            'Start the test');
    }

    // No right-click menu and no copying of the paper. Typing an answer still works.
    const outsideAnswer = e => !(e.target && e.target.closest && e.target.closest('input, textarea'));
    ['contextmenu', 'copy', 'cut'].forEach(ev => document.addEventListener(ev, e => { if (outsideAnswer(e)) e.preventDefault(); }));
    document.addEventListener('dragstart', e => e.preventDefault());
})();
