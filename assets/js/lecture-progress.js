/*
 * How much of a lecture was played (lib/Lectures.php, migration 081).
 *
 * Listens to the player through its own message interface, never a script
 * of the host's: YouTube's widget messages (the embed carries enablejsapi
 * and our origin) and Bunny Stream's Player.js events. A ten-second piece
 * counts once half of it was played without a jump, so skipping ahead marks
 * nothing. New pieces go to student/lecture_progress.php every fifteen
 * seconds and when the page is hidden; the server keeps the union and limits
 * each save to the time since the last one. VdoCipher's player has no such
 * interface, so there the page only records that it was opened.
 *
 * Draws nothing but the bar and the "Continue from" button the page gives.
 */
(function () {
  'use strict';
  var box = document.querySelector('[data-lecture-progress]');
  if (!box) { return; }
  var frame = box.querySelector('iframe');
  var provider = box.getAttribute('data-provider');
  if (!frame || (provider !== 'youtube' && provider !== 'bunny')) { return; }

  var PIECE = 10;
  var SEND_EVERY = 15000;
  var saveUrl = box.getAttribute('data-save');
  var token = box.getAttribute('data-token');
  var lectureId = box.getAttribute('data-lecture');
  var origin;
  try { origin = new URL(frame.src).origin; } catch (e) { return; }

  var last = null;      // the last time the player reported, in seconds
  var position = 0;
  var duration = 0;
  var played = {};      // piece -> seconds played through without a jump
  var counted = {};     // pieces already queued or sent
  var queue = [];
  var moved = false;    // something to save since the last save
  var heard = false;
  var seekTo = null;

  var bar = document.querySelector('[data-lecture-bar]');
  var label = document.querySelector('[data-lecture-label]');
  var resumeBtn = document.querySelector('[data-lecture-resume]');

  function post(msg) {
    try { frame.contentWindow.postMessage(JSON.stringify(msg), origin); } catch (e) { /* the frame is gone */ }
  }

  function read(data) {
    if (typeof data === 'string') {
      try { return JSON.parse(data); } catch (e) { return null; }
    }
    return data && typeof data === 'object' ? data : null;
  }

  function time(t, d) {
    if (typeof t !== 'number' || !isFinite(t) || t < 0) { return; }
    if (typeof d === 'number' && isFinite(d) && d > 0) { duration = d; }
    if (last !== null) {
      var delta = t - last;
      if (delta > 0 && delta <= 3) {
        var p = Math.floor(last / PIECE);
        played[p] = (played[p] || 0) + delta;
        var len = duration > 0 ? Math.min(PIECE, duration - p * PIECE) : PIECE;
        if (!counted[p] && played[p] >= Math.max(0.5, Math.min(5, len / 2))) {
          counted[p] = true;
          queue.push(p);
        }
      }
    }
    if (t !== last) { moved = true; }
    last = t;
    position = t;
  }

  function show(r) {
    if (bar) { bar.style.width = Math.max(0, Math.min(100, r.percent)) + '%'; }
    if (label) { label.textContent = r.done ? 'Watched' : r.percent + '% watched'; }
  }

  function form() {
    var f = new FormData();
    f.append('_csrf', token);
    f.append('id', lectureId);
    f.append('pieces', queue.join(','));
    f.append('position', String(Math.floor(position)));
    f.append('duration', String(Math.round(duration)));
    return f;
  }

  function send() {
    if (!moved && !queue.length) { return; }
    var sent = queue.slice();
    var body = form();
    moved = false;
    fetch(saveUrl, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (r) {
        if (r && r.ok) {
          queue = queue.filter(function (p) { return sent.indexOf(p) < 0; });
          show(r);
        }
      })
      .catch(function () { /* kept in the queue for the next save */ });
  }

  if (provider === 'youtube') {
    var listen = function () { post({ event: 'listening', id: 'lecture', channel: 'widget' }); };
    frame.addEventListener('load', listen);
    var tries = 0;
    var knock = setInterval(function () {
      if (heard || ++tries > 40) { clearInterval(knock); return; }
      listen();
    }, 500);
    window.addEventListener('message', function (ev) {
      if (ev.source !== frame.contentWindow || ev.origin !== origin) { return; }
      var d = read(ev.data);
      if (!d || !d.event) { return; }
      heard = true;
      var info = d.info && typeof d.info === 'object' ? d.info : null;
      if (info) {
        if (typeof info.duration === 'number' && info.duration > 0) { duration = info.duration; }
        if (typeof info.currentTime === 'number') { time(info.currentTime, info.duration); }
      }
    });
    seekTo = function (s) {
      post({ event: 'command', func: 'seekTo', args: [s, true], id: 'lecture', channel: 'widget' });
      post({ event: 'command', func: 'playVideo', args: [], id: 'lecture', channel: 'widget' });
      last = null;
    };
  } else {
    var subscribe = function () {
      post({ context: 'player.js', version: '0.0.11', method: 'addEventListener', value: 'timeupdate', listener: 'lecture-time' });
    };
    frame.addEventListener('load', function () { setTimeout(subscribe, 300); });
    window.addEventListener('message', function (ev) {
      if (ev.source !== frame.contentWindow || ev.origin !== origin) { return; }
      var d = read(ev.data);
      if (!d || d.context !== 'player.js') { return; }
      heard = true;
      if (d.event === 'ready') { subscribe(); }
      if (d.event === 'timeupdate' && d.value) { time(d.value.seconds, d.value.duration); }
    });
    seekTo = function (s) {
      post({ context: 'player.js', version: '0.0.11', method: 'setCurrentTime', value: s });
      post({ context: 'player.js', version: '0.0.11', method: 'play' });
      last = null;
    };
  }

  if (resumeBtn) {
    resumeBtn.hidden = false;
    resumeBtn.addEventListener('click', function () {
      seekTo(parseFloat(resumeBtn.getAttribute('data-lecture-resume')) || 0);
      resumeBtn.hidden = true;
    });
  }

  setInterval(send, SEND_EVERY);
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') { send(); }
  });
  window.addEventListener('pagehide', function () {
    if ((moved || queue.length) && navigator.sendBeacon) {
      navigator.sendBeacon(saveUrl, form());
      moved = false;
    }
  });
})();
