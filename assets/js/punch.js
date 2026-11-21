/*
 * The teacher's punches (teacher/punch.php): the day's punch and each
 * class's start and end (forms marked data-punch). Asks the phone for its
 * location once, when a punch button is pressed, puts it in that form and
 * sends it. Refused, unavailable or too slow, the punch is still sent,
 * without a location and with the reason, so a phone never stops a teacher
 * punching. Without this script a form posts as it is: no location.
 */
(function () {
    'use strict';
    var sending = false;

    document.querySelectorAll('form[data-punch]').forEach(function (form) {
        var status = form.querySelector('.punch-status');

        function field(name, value) {
            var input = form.querySelector('input[name="' + name + '"]');
            if (input) { input.value = value; }
        }

        form.addEventListener('submit', function (ev) {
            if (sending) { ev.preventDefault(); return; }
            ev.preventDefault();
            var btn = ev.submitter || form.querySelector('button[name="kind"]');
            if (btn && btn.name === 'kind') {
                // The button's own value is lost on form.submit(): carry it in a field.
                var kind = form.querySelector('input[type="hidden"][name="kind"]');
                if (!kind) {
                    kind = document.createElement('input');
                    kind.type = 'hidden';
                    kind.name = 'kind';
                    form.appendChild(kind);
                }
                kind.value = btn.value;
            }
            document.querySelectorAll('form[data-punch] button').forEach(function (b) { b.disabled = true; });
            var send = function () { sending = true; form.submit(); };
            if (!navigator.geolocation) {
                field('geo_error', 'This browser cannot give a location');
                send();
                return;
            }
            if (status) { status.textContent = 'Finding your location…'; }
            navigator.geolocation.getCurrentPosition(function (pos) {
                field('lat', String(pos.coords.latitude));
                field('lng', String(pos.coords.longitude));
                field('acc', String(Math.round(pos.coords.accuracy || 0)));
                send();
            }, function (err) {
                var why = { 1: 'Location permission refused', 2: 'Location not available', 3: 'Location took too long' };
                field('geo_error', why[err.code] || 'Location not available');
                send();
            }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
        });
    });
})();
