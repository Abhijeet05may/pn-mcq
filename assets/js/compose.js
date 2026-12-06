/* Forms where a student writes and attaches (Doubts, Tickets): a count of
   what is typed (data-count-for) and the names of the files picked
   (data-picked-for, chips styled by data-chip), and a form folded on a
   phone shown open where the page has room beside the list
   (details[data-open-wide]). Pages work without it. */
(function () {
    'use strict';
    if (window.matchMedia && window.matchMedia('(min-width: 1100px)').matches) {
        document.querySelectorAll('details[data-open-wide]').forEach(function (d) { d.open = true; });
    }
    document.querySelectorAll('[data-count-for]').forEach(function (out) {
        var box = document.getElementById(out.getAttribute('data-count-for'));
        if (!box) { return; }
        var max = parseInt(box.getAttribute('maxlength'), 10) || 0;
        var show = function () { out.textContent = box.value.length + (max ? ' / ' + max : ''); };
        box.addEventListener('input', show);
        show();
    });
    document.querySelectorAll('[data-picked-for]').forEach(function (out) {
        var input = document.getElementById(out.getAttribute('data-picked-for'));
        if (!input) { return; }
        input.addEventListener('change', function () {
            out.textContent = '';
            Array.prototype.forEach.call(input.files || [], function (f) {
                var chip = document.createElement('span');
                chip.className = out.getAttribute('data-chip') || 'dt-file';
                var name = document.createElement('span');
                name.textContent = f.name;
                chip.appendChild(name);
                out.appendChild(chip);
            });
        });
    });
}());
