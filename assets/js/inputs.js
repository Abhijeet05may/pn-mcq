/*
 * The same rules as lib/Validate.php, applied while the student types:
 * a field with data-rule="name|phone|email" drops the characters it may
 * not hold, and a short mobile number or two different passwords show
 * a message under the field. The server checks everything again.
 */
(function () {
    'use strict';

    var NOT_NAME = /[^\p{L}\p{M} ]/gu;
    var NOT_EMAIL = /[^A-Za-z0-9._%+@-]/g;

    function message(el, text) {
        var box = el.parentNode.querySelector('.js-err[data-for="' + el.name + '"]');
        if (!box) {
            box = document.createElement('div');
            box.className = 'error js-err';
            box.setAttribute('data-for', el.name);
            box.setAttribute('aria-live', 'polite');
            el.parentNode.appendChild(box);
        }
        box.textContent = text;
        box.hidden = text === '';
        el.setCustomValidity(text);
    }

    function clean(el) {
        var r = el.getAttribute('data-rule');
        var v = el.value;
        if (r === 'name') v = v.replace(NOT_NAME, '').replace(/ {2,}/g, ' ').replace(/^ /, '');
        else if (r === 'phone') v = v.replace(/\D/g, '').slice(0, 10);
        else if (r === 'email') v = v.replace(NOT_EMAIL, '');
        if (v !== el.value) el.value = v;
    }

    // The strength bar under a new password: a guide, not a rule (the
    // only rule is the length, checked here and on the server).
    var STRENGTH = ['', 'Too short', 'Weak', 'Fair', 'Strong'];
    function meter(el) {
        var box = el.parentNode.querySelector('[data-meter]');
        if (!box) return;
        var v = el.value;
        var min = parseInt(el.getAttribute('minlength'), 10) || 8;
        var score = 0;
        if (v !== '') {
            var kinds = (/[a-z]/.test(v) ? 1 : 0) + (/[A-Z]/.test(v) ? 1 : 0) + (/\d/.test(v) ? 1 : 0) + (/[^A-Za-z0-9]/.test(v) ? 1 : 0);
            if (v.length < min) score = 1;
            else if (kinds >= 3 && v.length >= 12) score = 4;
            else if (kinds >= 3 || (kinds >= 2 && v.length >= 12)) score = 3;
            else score = 2;
        }
        box.setAttribute('data-score', String(score));
        box.classList.toggle('is-on', score > 0);
        box.querySelector('.pw-text').textContent = STRENGTH[score];
    }

    function check(el) {
        var r = el.getAttribute('data-rule');
        var v = el.value;
        if (r === 'phone') {
            if (v === '') message(el, el.required ? 'Please enter your mobile number.' : '');
            else if (v.length < 10) message(el, 'The mobile number needs all 10 digits.');
            else if (!/^[6-9]/.test(v)) message(el, 'An Indian mobile number starts with 6, 7, 8 or 9.');
            else message(el, '');
        } else if (r === 'name') {
            message(el, v.trim() !== '' && v.trim().length < 2 ? 'Your name should be at least 2 letters.' : '');
        } else if (r === 'email') {
            message(el, v !== '' && !/^[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}$/.test(v)
                ? 'That email address does not look right.' : '');
        } else if (r === 'confirm') {
            var first = el.form && el.form.querySelector('[data-rule="password"]');
            message(el, first && v !== '' && v !== first.value ? 'The two passwords are not the same.' : '');
        } else if (r === 'password') {
            meter(el);
            var min = parseInt(el.getAttribute('minlength'), 10) || 8;
            message(el, v !== '' && v.length < min ? 'At least ' + min + ' characters.' : '');
            var again = el.form && el.form.querySelector('[data-rule="confirm"]');
            if (again && again.value !== '') check(again);
        }
    }

    document.addEventListener('input', function (ev) {
        var el = ev.target;
        if (!el.getAttribute || !el.getAttribute('data-rule')) return;
        clean(el);
        // While typing, clear a message once the value is right; full
        // messages wait for the field to be left, so they do not nag.
        var box = el.parentNode.querySelector('.js-err[data-for="' + el.name + '"]');
        if (box && !box.hidden) check(el);
        else if (el.getAttribute('data-rule') === 'confirm' || el.getAttribute('data-rule') === 'password') check(el);
    });
    document.addEventListener('focusout', function (ev) {
        var el = ev.target;
        if (el.getAttribute && el.getAttribute('data-rule')) check(el);
    });
    // CAPTCHA "New picture": fetch a fresh one in place. Without this
    // script the button is a reload (see includes/captcha_field.php).
    document.addEventListener('click', function (ev) {
        // The eye beside a password shows it as text, and hides it again.
        var eye = ev.target.closest ? ev.target.closest('[data-eye]') : null;
        if (eye) {
            var field = document.getElementById(eye.getAttribute('data-eye'));
            if (!field) return;
            var show = field.type === 'password';
            field.type = show ? 'text' : 'password';
            eye.setAttribute('aria-pressed', show ? 'true' : 'false');
            eye.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            return;
        }
        var btn = ev.target.closest ? ev.target.closest('[data-captcha-new]') : null;
        if (!btn) return;
        ev.preventDefault();
        var box = btn.parentNode.querySelector('.captcha-img');
        btn.classList.add('spin');
        fetch(btn.getAttribute('data-captcha-new'), {credentials: 'same-origin', cache: 'no-store'})
            .then(function (r) { return r.ok ? r.text() : Promise.reject(); })
            .then(function (svg) {
                btn.classList.remove('spin');
                box.innerHTML = svg;
                // A link has no .form of its own.
                var form = btn.closest('form');
                var input = form && form.querySelector('[name="captcha"]');
                if (input) { input.value = ''; input.focus(); }
            })
            .catch(function () { location.reload(); });
    });

    // The agreement box: the guardian's contact only for "under 18", the
    // email or the mobile (the server asks for one of the two).
    function guardianBox(form) {
        var box = form.querySelector('[data-guardian]');
        if (!box) return;
        var picked = form.querySelector('input[name="age"]:checked');
        var under = picked && picked.value === 'guardian';
        box.classList.toggle('is-hidden', !under);
        var mail = box.querySelector('[name="guardian"]');
        var tel = box.querySelector('[name="guardian_phone"]');
        if (mail) mail.required = !!under && !(tel && tel.value.trim() !== '');
    }
    document.addEventListener('change', function (ev) {
        if (ev.target.name === 'age' && ev.target.form) guardianBox(ev.target.form);
    });
    document.addEventListener('input', function (ev) {
        if (ev.target.name === 'guardian_phone' && ev.target.form) guardianBox(ev.target.form);
    });

    // A pasted value that the browser filled before this script ran.
    document.addEventListener('DOMContentLoaded', function () {
        var forms = document.querySelectorAll('form');
        for (var f = 0; f < forms.length; f++) guardianBox(forms[f]);
        var all = document.querySelectorAll('[data-rule]');
        for (var i = 0; i < all.length; i++) clean(all[i]);
    });
})();
