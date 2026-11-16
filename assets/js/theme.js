/* Theme, sidebar collapse and the mobile drawer.

   This file is loaded in the head, not deferred, on purpose. The
   server has already written data-theme through theme_attr(), so the
   page arrives in the right mode; setTheme() only has to keep the
   attribute and the cookie in step when the choice changes. Moving any
   of this into a load handler brings back the white flash on every
   page load, which is exactly what someone working at night does not
   want. */

(function () {
    'use strict';

    var THEME_COOKIE = 'pnq_theme';
    var SIDEBAR_COOKIE = 'pnq_sidebar';
    var YEAR = 60 * 60 * 24 * 365;

    function setCookie(name, value, maxAge) {
        // Scoped to the app folder so two installs on one host do not
        // overwrite each other's preferences.
        var path = (window.BASE_URL || '/');
        if (path.charAt(path.length - 1) !== '/') path += '/';
        document.cookie = name + '=' + encodeURIComponent(value)
            + '; path=' + path
            + '; max-age=' + maxAge
            + '; samesite=Lax';
    }

    // Called from the three theme buttons in the header.
    window.setTheme = function (value) {
        if (['light', 'dark', 'system'].indexOf(value) === -1) return;
        setCookie(THEME_COOKIE, value, YEAR);

        if (value === 'system') {
            document.documentElement.removeAttribute('data-theme');
        } else {
            document.documentElement.setAttribute('data-theme', value);
        }
        document.querySelectorAll('[data-theme-set]').forEach(function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-theme-set') === value ? 'true' : 'false');
        });
    };

    window.toggleSidebar = function () {
        var on = document.body.classList.toggle('sidebar-collapsed');
        setCookie(SIDEBAR_COOKIE, on ? '1' : '0', YEAR);

        var btn = document.getElementById('sidebar-toggle');
        if (btn) {
            btn.setAttribute('aria-expanded', on ? 'false' : 'true');
            btn.setAttribute('aria-label', on ? 'Expand sidebar' : 'Collapse sidebar');
        }
    };

    function openDrawer() { document.body.classList.add('drawer-open'); scrim(true); }
    function closeDrawer() { document.body.classList.remove('drawer-open'); scrim(false); }

    function scrim(show) {
        var el = document.getElementById('drawer-scrim');
        if (el) el.hidden = !show;
    }

    // The rest needs the elements to exist.
    document.addEventListener('DOMContentLoaded', function () {
        var toggle = document.getElementById('sidebar-toggle');
        if (toggle) toggle.addEventListener('click', window.toggleSidebar);

        var open = document.getElementById('drawer-open');
        if (open) open.addEventListener('click', openDrawer);

        var close = document.getElementById('drawer-close');
        if (close) close.addEventListener('click', closeDrawer);

        var sc = document.getElementById('drawer-scrim');
        if (sc) sc.addEventListener('click', closeDrawer);

        document.querySelectorAll('[data-theme-set]').forEach(function (b) {
            b.addEventListener('click', function () { window.setTheme(b.getAttribute('data-theme-set')); });
        });

        // The menu under the staff member's name: opens on click, closes on
        // a click elsewhere, on Escape, or when focus leaves it.
        var userBtn = document.getElementById('user-btn');
        var userPop = document.getElementById('user-pop');
        var userMenu = document.getElementById('user-menu');
        function userOpen(open) {
            if (!userBtn || !userPop) return;
            userPop.hidden = !open;
            userBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        if (userBtn && userPop) {
            userBtn.addEventListener('click', function () { userOpen(userPop.hidden); });
            document.addEventListener('click', function (ev) {
                if (!userMenu.contains(ev.target)) userOpen(false);
            });
            userMenu.addEventListener('focusout', function (ev) {
                if (ev.relatedTarget && !userMenu.contains(ev.relatedTarget)) userOpen(false);
            });
        }

        // Sign out asks first, in the panel's own window. Without script
        // the button simply signs out.
        var signBtn = document.getElementById('signout-btn');
        var signDlg = document.getElementById('signout-dialog');
        var signForm = document.getElementById('signout-form');
        if (signBtn && signDlg && signForm && typeof signDlg.showModal === 'function') {
            signBtn.addEventListener('click', function (ev) {
                ev.preventDefault();
                userOpen(false);
                signDlg.showModal();
                document.getElementById('signout-no').focus();
            });
            document.getElementById('signout-no').addEventListener('click', function () { signDlg.close(); userBtn && userBtn.focus(); });
            document.getElementById('signout-yes').addEventListener('click', function () {
                this.disabled = true;
                this.textContent = 'Signing out…';
                signForm.submit();
            });
            signDlg.addEventListener('click', function (ev) { if (ev.target === signDlg) signDlg.close(); });
        }

        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') {
                closeDrawer();
                if (userPop && !userPop.hidden) { userOpen(false); userBtn.focus(); }
            }
        });

        // Dragging the window back to desktop width with the drawer open
        // would otherwise leave the scrim covering the page.
        window.addEventListener('resize', function () {
            if (window.innerWidth >= 768) closeDrawer();
        });
    });
})();