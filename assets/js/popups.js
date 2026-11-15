/*
 * Forms in a window (includes/popup.php). A [data-pp] button opens its
 * window as a modal; a window the page printed open (asked for, or a form
 * that came back with an error) becomes a modal too. Close, Cancel, Escape
 * and a click outside close it. A [data-confirm] form asks first.
 * Without script every window is a plain part of the page.
 */
(function () {
    'use strict';
    var can = typeof HTMLDialogElement === 'function' && typeof document.createElement('dialog').showModal === 'function';

    function open(d) {
        if (!can || !d) return false;
        if (d.open) d.close();
        d.showModal();
        var first = d.querySelector('.pp-body input:not([type=hidden]):not([disabled]), .pp-body select, .pp-body textarea, .pp-body button');
        if (first) first.focus();
        return true;
    }

    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-pp]');
        if (b && !e.ctrlKey && !e.metaKey && !e.shiftKey) {
            if (open(document.getElementById(b.getAttribute('data-pp')))) e.preventDefault();
            return;
        }
        var c = e.target.closest('.pp-close');
        if (c && can) {
            var d = c.closest('dialog.pp');
            if (d && d.matches(':modal')) { e.preventDefault(); d.close(); }
        }
    });

    document.querySelectorAll('dialog.pp').forEach(function (d) {
        d.addEventListener('click', function (e) { if (e.target === d) d.close(); });
        if (d.hasAttribute('open')) open(d);
    });

    document.addEventListener('submit', function (e) {
        var ask = e.target.getAttribute && e.target.getAttribute('data-confirm');
        if (ask && !window.confirm(ask)) e.preventDefault();
    });
})();
