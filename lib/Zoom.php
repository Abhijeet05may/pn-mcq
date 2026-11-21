<?php

/**
 * Zoom for classes (Phase 8, decision F3): a meeting made for a class from
 * the teacher's My classes, its join link on the class, and its cloud
 * recording sent to the video host by itself (hooks/zoom.php).
 *
 * Needs the owner's Zoom account on a paid plan with cloud recording, and a
 * "Server-to-Server OAuth" app in Zoom's marketplace: its account id,
 * client id and secret, and the app's webhook secret token. Saved by the
 * super admin (super/integrations.php) through Secret; INTEG_CRED may only
 * point the addresses at a test stand-in. Formats follow Zoom's
 * documentation as of Nov 2026; re-test with the real account.
 */

declare(strict_types=1);

final class Zoom
{
    /** How old a webhook's timestamp may be, against replays. */
    public const WEBHOOK_SKEW = 300;

    public static function configured(): bool
    {
        return trim((string)get_setting('zoom_account_id')) !== '' && trim((string)get_setting('zoom_client_id')) !== ''
            && (string)Secret::setting('zoom_client_secret') !== '';
    }

    public static function on(): bool
    {
        return Features::on('zoom') && self::configured();
    }

    /** A short-lived API token (Server-to-Server OAuth). */
    public static function token(): string
    {
        $r = HttpJson::send('POST', HttpJson::base('zoom_oauth', 'https://zoom.us/oauth/token') . '?grant_type=account_credentials&account_id='
            . rawurlencode(trim((string)get_setting('zoom_account_id'))),
            ['Authorization' => 'Basic ' . base64_encode(trim((string)get_setting('zoom_client_id')) . ':' . Secret::setting('zoom_client_secret'))], '');
        $t = (string)($r['json']['access_token'] ?? '');
        if ($t === '') {
            error_log('Zoom token: HTTP ' . $r['code']);
            throw new RuntimeException('Zoom did not accept the account details. Check them on Integrations.');
        }
        return $t;
    }

    /**
     * Make a meeting, recorded to the cloud.
     *
     * @return array{id:string, join_url:string}
     */
    public static function createMeeting(string $topic, string $start, int $minutes): array
    {
        $r = HttpJson::send('POST', HttpJson::base('zoom_api', 'https://api.zoom.us/v2') . '/users/me/meetings', ['Authorization' => 'Bearer ' . self::token()], [
            'topic' => mb_substr($topic, 0, 190), 'type' => 2, 'start_time' => date('Y-m-d\TH:i:s', (int)strtotime($start)), 'timezone' => date_default_timezone_get(),
            'duration' => max(15, $minutes),
            'settings' => ['join_before_host' => false, 'waiting_room' => true, 'auto_recording' => 'cloud', 'mute_upon_entry' => true],
        ]);
        $id = (string)($r['json']['id'] ?? '');
        $url = (string)($r['json']['join_url'] ?? '');
        if ($id === '' || !preg_match('~^https://~', $url)) {
            error_log('Zoom meeting: HTTP ' . $r['code']);
            throw new RuntimeException('Zoom did not make the meeting. Please try again.');
        }
        return ['id' => $id, 'join_url' => $url];
    }

    /** Make the meeting for one class the staff member runs, and put its link on the class. */
    public static function forClass(array $staff, string $key): string
    {
        if (!self::on()) {
            throw new InvalidArgumentException('Zoom is not switched on.');
        }
        $c = Timetable::byKey($key);
        if (!$c || !Timetable::mayRun((int)$staff['id'], $c)) {
            throw new InvalidArgumentException('That class is not yours to run.');
        }
        if ($c['status'] === 'cancelled') {
            throw new InvalidArgumentException('That class is cancelled.');
        }
        if (!empty($c['zoom_meeting_id'])) {
            throw new InvalidArgumentException('This class already has a Zoom meeting.');
        }
        if ($c['date'] < date('Y-m-d')) {
            throw new InvalidArgumentException('That class is over.');
        }
        $start = $c['date'] . ' ' . $c['starts_at'];
        $minutes = (int)round((strtotime($c['date'] . ' ' . $c['ends_at']) - strtotime($start)) / 60);
        $m = self::createMeeting(trim(($c['subject_name'] ?? 'Class') . ' — ' . $c['batch_name']), $start, $minutes);
        Timetable::setZoom($c, $m['id'], $m['join_url']);
        return $m['join_url'];
    }

    /** Whether a webhook really came from Zoom: its signature over the timestamp and body, fresh. */
    public static function verify(string $body, string $timestamp, string $signature, ?int $now = null): bool
    {
        $secret = (string)Secret::setting('zoom_webhook_secret');
        if ($secret === '' || !ctype_digit($timestamp) || abs(($now ?? time()) - (int)$timestamp) > self::WEBHOOK_SKEW) {
            return false;
        }
        return hash_equals('v0=' . hash_hmac('sha256', 'v0:' . $timestamp . ':' . $body, $secret), $signature);
    }

    /** The answer Zoom asks for when the webhook address is first saved. */
    public static function urlValidation(string $plainToken): array
    {
        return ['plainToken' => $plainToken, 'encryptedToken' => hash_hmac('sha256', $plainToken, (string)Secret::setting('zoom_webhook_secret'))];
    }

    /**
     * A finished cloud recording: the class it belongs to sends its MP4 to
     * the video host and becomes a lecture, once. Returns what happened.
     */
    public static function recordingCompleted(array $event): string
    {
        $obj = $event['payload']['object'] ?? [];
        $meeting = (string)($obj['id'] ?? '');
        $uuid = (string)($obj['uuid'] ?? '');
        $session = $meeting !== '' ? Timetable::byZoomMeeting($meeting) : null;
        if (!$session) {
            return 'no class';
        }
        if (!Features::on('videos') || !VideoHost::configured('bunny')) {
            return 'no video host';
        }
        if ($uuid !== '' && Lectures::hasSource('zoom:' . $uuid)) {
            return 'already';
        }
        $file = null;
        foreach ((array)($obj['recording_files'] ?? []) as $f) {
            if (($f['file_type'] ?? '') === 'MP4' && ($f['status'] ?? 'completed') === 'completed') {
                $file = $f;
                break;
            }
        }
        if (!$file || empty($file['download_url'])) {
            return 'no video file';
        }
        $url = (string)$file['download_url'];
        $token = (string)($event['download_token'] ?? '');
        if ($token !== '') {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'access_token=' . rawurlencode($token);
        }
        $title = trim(($session['subject_name'] ?? 'Class') . ' — ' . $session['batch_name'] . ', ' . date('j M Y', (int)strtotime((string)$session['class_date'])));
        $guid = VideoHost::fetch($url, $title);
        Lectures::fromRecording($session, $guid, 'zoom:' . ($uuid !== '' ? $uuid : $meeting), $title);
        return 'lecture';
    }
}
