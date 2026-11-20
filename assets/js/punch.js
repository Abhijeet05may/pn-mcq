/*
 * The teacher's punch (teacher/punch.php): asks the phone for its location
 * once, when a punch button is pressed, puts it in the form and sends it.
 * Refused, unavailable or too slow, the punch is still sent, without a
 * location and with the reason, so a phone never stops a teacher punching.
 * Without this script the form posts as it is: no location.
 */
(function () {
    'use strict';
    var form = document.getElementById('punch-form');
    if (!form) { return; }
    var status = document.getElementById('punch-status');
    var sending = false;

    function field(name, value) {
        var input = form.querySelector('input[name="' + name + '"]');
        if (input) { input.value = value; }
    }

    form.addEventListener('submit', function (ev) {
        if (sending) { return; }
        ev.preventDefault();
        var btn = ev.submitter || form.querySelector('button[name="kind"]');
        if (btn && btn.name === 'kind') { field('kind', btn.value); }
        form.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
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
})();
