/*
 * "What is the AI doing right now": a spinner with a running clock and
 * the question being worked on, and a live list of what has been done,
 * newest first. Used by the fixer run, the bank review and the question
 * generator, which each do one question per request so the page always
 * knows which one is next.
 *
 *   var act = AiActivity(document.getElementById('host'), { link: function (item) { return url; } });
 *   act.now(item, 'Checking');   // item: { id, chapter, text }
 *   act.done(item);              // item + { result, kind, model }
 *   act.idle('Finished.');
 */
(function () {
    'use strict';

    window.AiActivity = function (host, opts) {
        opts = opts || {};
        host.classList.add('ai-activity');
        host.hidden = false;
        host.innerHTML = '<div class="ai-now" aria-live="polite"><span class="ai-spinner" aria-hidden="true"></span>'
            + '<span class="ai-now-text"></span><span class="ai-clock" aria-hidden="true"></span></div>'
            + '<ol class="ai-log" aria-label="Done so far, newest first"></ol>';
        var nowBox = host.querySelector('.ai-now');
        var nowText = host.querySelector('.ai-now-text');
        var clock = host.querySelector('.ai-clock');
        var list = host.querySelector('.ai-log');
        var since = 0, timer = null, count = 0;

        function tick() {
            var s = Math.floor((Date.now() - since) / 1000);
            clock.textContent = s < 60 ? s + ' s' : Math.floor(s / 60) + ' min ' + (s % 60) + ' s';
        }
        function label(item) {
            if (!item) return '';
            return (item.id ? '#' + item.id : (item.title || '')) + (item.chapter ? ' · ' + item.chapter : '') + (item.text ? ' — ' + item.text : '');
        }

        return {
            /** Show what is being worked on, with a clock from now. */
            now: function (item, verb) {
                nowBox.classList.remove('is-idle');
                nowText.textContent = (verb || 'Working on') + (item ? ' ' + label(item) : '…');
                since = Date.now();
                clearInterval(timer);
                tick();
                timer = setInterval(tick, 1000);
            },
            /** Add one finished item to the top of the list. */
            done: function (item) {
                var li = document.createElement('li');
                li.className = 'ai-log-' + (item.kind || 'clean');
                var href = opts.link ? opts.link(item) : null;
                var head = document.createElement(href ? 'a' : 'strong');
                if (href) { head.href = href; head.target = '_blank'; head.rel = 'noopener'; }
                head.textContent = item.id ? '#' + item.id : (item.title || '');
                li.appendChild(head);
                li.appendChild(document.createTextNode((item.chapter ? ' · ' + item.chapter : '') + ' — ' + (item.result || 'done')));
                if (item.model) {
                    var m = document.createElement('span');
                    m.className = 'ai-log-model';
                    m.textContent = ' via ' + item.model;
                    li.appendChild(m);
                }
                if (item.text) {
                    var t = document.createElement('div');
                    t.className = 'ai-log-text';
                    t.textContent = item.text;
                    li.appendChild(t);
                }
                list.insertBefore(li, list.firstChild);
                // The page stays light on a long run: the newest 200 are kept.
                if (++count > 200) list.removeChild(list.lastChild);
            },
            /** Nothing running: say why, stop the clock. */
            idle: function (text) {
                clearInterval(timer);
                nowBox.classList.add('is-idle');
                nowText.textContent = text || 'Stopped.';
                clock.textContent = '';
            }
        };
    };
})();
