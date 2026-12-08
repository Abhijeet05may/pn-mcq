/*
 * File boxes that take a dropped file (includes/drop_field.php, 1.100.0).
 *
 * A file dropped on a box, or chosen in it, is put into the box's own
 * <input type="file">, so the form posts as it always did and the server
 * checks the file as it always did. Here the box shows the file's name and
 * size, and refuses a file of the wrong kind or larger than the server takes
 * before it is sent. While a file is dragged over the page every box lights
 * up; a file let go anywhere else on the page is ignored, so the browser does
 * not open it and lose the form.
 *
 * Boxes of one group share a drop of several files: each file goes to the box
 * whose data-drop-match its name matches, the rest in order (Word's paper and
 * key). [data-drop-swap="group"] swaps the two files of a group.
 */
(function () {
    'use strict';

    var boxes = Array.prototype.slice.call(document.querySelectorAll('[data-drop]'));
    if (!boxes.length) return;

    function size(b) {
        if (b >= 1048576) return (b / 1048576).toFixed(1).replace(/\.0$/, '') + ' MB';
        return Math.max(1, Math.round(b / 1024)) + ' KB';
    }
    function ext(name) {
        var m = /\.([a-z0-9]+)$/i.exec(name || '');
        return m ? '.' + m[1].toLowerCase() : '';
    }
    function input(box) { return box.querySelector('.drop-input'); }
    function file(box) { var i = input(box); return i.files && i.files[0] ? i.files[0] : null; }

    function note(box, text, bad) {
        var n = box.querySelector('.drop-note');
        if (!n) return;
        n.textContent = text || '';
        n.hidden = !text;
        n.classList.toggle('is-bad', !!bad);
    }

    /** Why the file cannot go in this box, or ''. */
    function refuse(box, f) {
        // Only the extensions: a type such as application/pdf beside them is for the picker.
        var accept = (box.dataset.accept || '').split(',').map(function (s) { return s.trim().toLowerCase(); })
            .filter(function (s) { return s.charAt(0) === '.'; });
        if (accept.length && accept.indexOf(ext(f.name)) < 0) {
            return '"' + f.name + '" is not ' + accept.join(' or ') + '. Choose ' + (accept.length > 1 ? 'one of those' : 'a ' + accept[0] + ' file') + '.';
        }
        var max = parseInt(box.dataset.max || '0', 10);
        if (max > 0 && f.size > max) {
            // Not the file's own size: rounded, "40 MB" may read the same as the limit.
            return '"' + f.name + '" is too large: this server takes files up to ' + size(max) + '. Split it into smaller files.';
        }
        return '';
    }

    function draw(box) {
        var f = file(box);
        var empty = box.querySelector('.drop-empty');
        var chosen = box.querySelector('.drop-chosen');
        box.classList.toggle('has-file', !!f);
        if (empty) empty.hidden = !!f;
        if (chosen) chosen.hidden = !f;
        if (f) {
            box.querySelector('.drop-name').textContent = f.name;
            box.querySelector('.drop-meta').textContent = size(f.size);
        }
        syncSwaps();
    }

    /** Put a file in a box (null empties it). False when it was refused. */
    function put(box, f) {
        var i = input(box);
        if (f) {
            var why = refuse(box, f);
            if (why) { note(box, why, true); return false; }
        }
        try {
            var dt = new DataTransfer();
            if (f) dt.items.add(f);
            i.files = dt.files;
        } catch (e) {
            if (f) { note(box, 'This browser cannot take a dropped file here. Press "choose a file" instead.', true); return false; }
            i.value = '';
        }
        note(box, '');
        // Other scripts (the PDF tab) listen to the input's own change.
        i.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
    }

    function group(box) {
        var g = box.dataset.dropGroup;
        return g ? boxes.filter(function (b) { return b.dataset.dropGroup === g; }) : [box];
    }

    /** Several files on one box: shared out among its group, by name first. */
    function share(box, files) {
        var list = group(box);
        if (list.length < 2) {
            if (put(box, files[0])) note(box, 'Only one file goes here; the first one was taken.');
            return;
        }
        var left = files.slice();
        var given = [];
        list.forEach(function (b) {
            var m = b.dataset.dropMatch;
            if (!m) return;
            var re = new RegExp(m, 'i');
            var hits = left.filter(function (f) { return re.test(f.name); });
            // Only a name that says which it is: two that both match say nothing.
            if (hits.length === 1 && left.length > 1) {
                given.push([b, hits[0]]);
                left.splice(left.indexOf(hits[0]), 1);
            }
        });
        var guessed = given.length === 0;
        list.forEach(function (b) {
            if (given.some(function (p) { return p[0] === b; })) return;
            if (left.length) given.push([b, left.shift()]);
        });
        given.forEach(function (p) { put(p[0], p[1]); });
        var last = list[list.length - 1];
        // Said only when every box took its file: a refused file's own message stays.
        if (!list.every(function (b) { return file(b); })) return;
        if (left.length) {
            note(last, list.length + ' files go here; ' + left.map(function (f) { return '"' + f.name + '"'; }).join(', ') + (left.length > 1 ? ' were' : ' was') + ' left out.');
        } else if (guessed) {
            note(last, 'The names did not say which file is which: check them, and press Swap if they are the wrong way round.');
        }
    }

    function syncSwaps() {
        document.querySelectorAll('[data-drop-swap]').forEach(function (btn) {
            var list = boxes.filter(function (b) { return b.dataset.dropGroup === btn.dataset.dropSwap; });
            btn.hidden = !(list.length === 2 && file(list[0]) && file(list[1]));
        });
    }

    boxes.forEach(function (box) {
        var i = input(box);
        box.classList.add('is-ready');

        i.addEventListener('change', function () {
            var f = file(box);
            // A file picked with "All files" in the window is checked too.
            if (f) {
                var why = refuse(box, f);
                if (why) { i.value = ''; note(box, why, true); }
            }
            draw(box);
        });

        var change = box.querySelector('[data-drop-change]');
        if (change) change.addEventListener('click', function () { i.click(); });
        var clear = box.querySelector('[data-drop-clear]');
        if (clear) clear.addEventListener('click', function () { put(box, null); i.focus(); });

        var zone = box.querySelector('.drop-zone');
        var depth = 0;
        zone.addEventListener('dragenter', function (ev) { ev.preventDefault(); depth++; box.classList.add('is-over'); });
        zone.addEventListener('dragover', function (ev) { ev.preventDefault(); if (ev.dataTransfer) ev.dataTransfer.dropEffect = 'copy'; });
        zone.addEventListener('dragleave', function () { if (--depth <= 0) { depth = 0; box.classList.remove('is-over'); } });
        zone.addEventListener('drop', function (ev) {
            ev.preventDefault();
            depth = 0;
            box.classList.remove('is-over');
            document.body.classList.remove('drop-dragging');
            var files = ev.dataTransfer && ev.dataTransfer.files ? Array.prototype.slice.call(ev.dataTransfer.files) : [];
            if (!files.length) return;
            if (files.length > 1) share(box, files); else put(box, files[0]);
        });

        draw(box);
    });

    document.querySelectorAll('[data-drop-swap]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var list = boxes.filter(function (b) { return b.dataset.dropGroup === btn.dataset.dropSwap; });
            if (list.length !== 2) return;
            var a = file(list[0]), b = file(list[1]);
            put(list[0], b);
            put(list[1], a);
            note(list[list.length - 1], '');
        });
    });

    // The whole page: light the boxes while a file is over it, and never let a
    // file let go outside a box open in the browser.
    function hasFiles(ev) {
        var t = ev.dataTransfer && ev.dataTransfer.types;
        return !!t && Array.prototype.indexOf.call(t, 'Files') >= 0;
    }
    var pageDepth = 0;
    window.addEventListener('dragenter', function (ev) {
        if (!hasFiles(ev)) return;
        pageDepth++;
        document.body.classList.add('drop-dragging');
    });
    window.addEventListener('dragleave', function (ev) {
        if (!hasFiles(ev)) return;
        if (--pageDepth <= 0) { pageDepth = 0; document.body.classList.remove('drop-dragging'); }
    });
    window.addEventListener('dragover', function (ev) {
        if (!hasFiles(ev)) return;
        if (!ev.target.closest || !ev.target.closest('.drop-zone')) {
            ev.preventDefault();
            if (ev.dataTransfer) ev.dataTransfer.dropEffect = 'none';
        }
    });
    window.addEventListener('drop', function (ev) {
        pageDepth = 0;
        document.body.classList.remove('drop-dragging');
        if (!ev.target.closest || !ev.target.closest('.drop-zone')) ev.preventDefault();
    });

    // A form whose files together pass what the server takes would arrive
    // empty: say so before sending (data-post-max on the form).
    document.querySelectorAll('form[data-post-max]').forEach(function (form) {
        form.addEventListener('submit', function (ev) {
            var max = parseInt(form.dataset.postMax || '0', 10);
            if (!max) return;
            var total = 0;
            form.querySelectorAll('input[type="file"]').forEach(function (i) {
                Array.prototype.forEach.call(i.files || [], function (f) { total += f.size; });
            });
            if (total > max) {
                ev.preventDefault();
                ev.stopImmediatePropagation();
                var box = form.querySelector('[data-drop]');
                if (box) note(box, 'The files together are too large: this server takes up to ' + size(max) + ' at a time. Send smaller files.', true);
            }
        }, true);
    });
})();
