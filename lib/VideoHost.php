<?php

/**
 * The video hosts a recorded lecture may live on (Phase 8, decision F2):
 * Bunny Stream (cheap; a signed embed link that runs out) and VdoCipher
 * (real DRM; a one-time playback code per view, with the student's name
 * drawn on the video). A video is never stored or passed through this
 * server: staff upload it to the host, or the host fetches a Zoom recording
 * itself (fetch()).
 *
 * Keys are the super admin's (super/integrations.php), stored through
 * Secret; INTEG_CRED may only point the addresses at a test stand-in.
 * The request formats follow each host's documentation as of Nov 2026;
 * re-test with the real account when it is given.
 */

declare(strict_types=1);

final class VideoHost
{
    public const HOSTS = ['bunny' => 'Bunny Stream', 'vdocipher' => 'VdoCipher'];
    /** How long a signed Bunny link plays. */
    public const LINK_SECONDS = 7200;

    public static function configured(string $host): bool
    {
        return match ($host) {
            'bunny' => trim((string)get_setting('bunny_library_id')) !== '' && (string)Secret::setting('bunny_api_key') !== '',
            'vdocipher' => (string)Secret::setting('vdocipher_api_secret') !== '',
            default => false,
        };
    }

    /** A Bunny Stream video's player address, signed when a token key is saved. */
    public static function bunnyEmbed(string $guid, ?int $now = null): string
    {
        $lib = rawurlencode(trim((string)get_setting('bunny_library_id')));
        $url = 'https://iframe.mediadelivery.net/embed/' . $lib . '/' . rawurlencode($guid);
        $key = (string)Secret::setting('bunny_token_key');
        if ($key === '') {
            return $url;
        }
        $expires = ($now ?? time()) + self::LINK_SECONDS;
        return $url . '?token=' . hash('sha256', $key . $guid . $expires) . '&expires=' . $expires;
    }

    /**
     * A VdoCipher player address for one view, with $mark (the viewer's name
     * and roll number) drawn faintly across the video.
     *
     * @throws RuntimeException when VdoCipher does not answer with a code
     */
    public static function vdoPlayer(string $videoId, string $mark): string
    {
        $secret = (string)Secret::setting('vdocipher_api_secret');
        $annotate = json_encode([['type' => 'rtext', 'text' => $mark, 'alpha' => '0.45', 'color' => '0xFFFFFF', 'size' => '14', 'interval' => '5000']]);
        $r = HttpJson::send('POST', HttpJson::base('vdocipher_api', 'https://dev.vdocipher.com/api') . '/videos/' . rawurlencode($videoId) . '/otp',
            ['Authorization' => 'Apisecret ' . $secret], ['ttl' => 300, 'annotate' => $annotate]);
        $otp = (string)($r['json']['otp'] ?? '');
        $info = (string)($r['json']['playbackInfo'] ?? '');
        if ($otp === '' || $info === '') {
            error_log('VdoCipher OTP for ' . $videoId . ': HTTP ' . $r['code']);
            throw new RuntimeException('The video could not be opened just now. Please try again.');
        }
        return 'https://player.vdocipher.com/v2/?otp=' . rawurlencode($otp) . '&playbackInfo=' . rawurlencode($info);
    }

    /**
     * Ask Bunny Stream to fetch a video from an address itself (a Zoom
     * recording), so it never passes through this server.
     *
     * @return string the new video's id
     * @throws RuntimeException when Bunny does not accept it
     */
    public static function fetch(string $url, string $title): string
    {
        $lib = rawurlencode(trim((string)get_setting('bunny_library_id')));
        $r = HttpJson::send('POST', HttpJson::base('bunny_api', 'https://video.bunnycdn.com') . '/library/' . $lib . '/videos/fetch',
            ['AccessKey' => (string)Secret::setting('bunny_api_key')], ['url' => $url, 'title' => mb_substr($title, 0, 150)]);
        $guid = (string)($r['json']['id'] ?? $r['json']['guid'] ?? '');
        if ($r['code'] >= 300 || $guid === '') {
            error_log('Bunny fetch: HTTP ' . $r['code']);
            throw new RuntimeException('The video host did not take the recording.');
        }
        return $guid;
    }
}
