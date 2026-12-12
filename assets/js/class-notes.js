/*
 * Class notes (migration 099): a teacher's photos are made smaller on the
 * phone before they go up, so a 5 MB camera picture of the board goes as a
 * few hundred kilobytes, still sharp enough to read. The input keeps the
 * smaller files (a DataTransfer), so the form posts and the server checks
 * exactly as without this script. Also names the files picked and stops a
 * pick past the limit.
 */
(function () {
  'use strict';
  var EDGE = 2000, QUALITY = 0.85, BIG = 900 * 1024;

  function shrink(file) {
    return new Promise(function (resolve) {
      if (!/^image\/(jpeg|png|webp)$/.test(file.type) || file.size < BIG) { resolve(file); return; }
      var url = URL.createObjectURL(file);
      var img = new Image();
      img.onload = function () {
        var k = Math.min(1, EDGE / Math.max(img.naturalWidth, img.naturalHeight));
        var c = document.createElement('canvas');
        c.width = Math.round(img.naturalWidth * k);
        c.height = Math.round(img.naturalHeight * k);
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        c.toBlob(function (b) {
          if (!b || b.size >= file.size) { resolve(file); return; }
          var name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
          resolve(new File([b], name, { type: 'image/jpeg' }));
        }, 'image/jpeg', QUALITY);
      };
      img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
      img.src = url;
    });
  }

  function init(input) {
    var form = input.form;
    var say = form && form.querySelector('[data-cn-say]');
    var max = parseInt(input.dataset.max || '5', 10);
    function kept() { return form ? form.querySelectorAll('input[name="keep[]"]:checked').length : 0; }
    function tell(text, bad) {
      if (!say) return;
      say.textContent = text;
      say.classList.toggle('cn-bad', !!bad);
    }
    function check() {
      var n = input.files ? input.files.length : 0;
      var room = max - kept();
      if (n > room) {
        tell('At most ' + max + ' files on a class: ' + (room > 0 ? 'pick ' + room + ' or fewer, or take one off above.' : 'take one off above first.'), true);
        return false;
      }
      var names = n ? Array.prototype.map.call(input.files, function (f) { return f.name; }).join(', ') : '';
      tell(n ? n + ' file' + (n === 1 ? '' : 's') + ' picked: ' + names : '', false);
      return true;
    }
    input.addEventListener('change', function () {
      if (!check() || !window.DataTransfer || !input.files || !input.files.length) return;
      var picked = Array.prototype.slice.call(input.files);
      tell('Making photos smaller…', false);
      Promise.all(picked.map(shrink)).then(function (out) {
        try {
          var dt = new DataTransfer();
          out.forEach(function (f) { dt.items.add(f); });
          input.files = dt.files;
        } catch (e) { /* an older browser: the files go as they are */ }
        check();
      });
    });
    if (form) {
      form.querySelectorAll('input[name="keep[]"]').forEach(function (b) { b.addEventListener('change', check); });
      form.addEventListener('submit', function (ev) { if (!check()) ev.preventDefault(); });
    }
  }

  function start() { document.querySelectorAll('input[data-cn-files]').forEach(init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
