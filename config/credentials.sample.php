<?php

/**
 * Copy this file to credentials.php (live) or credentials.local.php
 * (this machine) and fill it in. Neither copy is ever committed.
 *
 * credentials.local.php wins when present, so a local database config
 * can sit beside the live one and simply never get uploaded.
 */

return [
    'db' => [
        'host'    => '127.0.0.1',
        'name'    => 'pn_quiz',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],

    // Long random string. Used for signing; changing it invalidates
    // anything already signed, so set it once and leave it.
    'app_key' => 'change-me-to-something-long-and-random',

    // Shared secret for the publish bridge (Phase 7). The same value
    // has to be set on both machines. Leave as null until then.
    'sync_secret' => null,

    // Address of the live server's sync/ folder, for the machine that
    // publishes. Leave as null on the live server itself.
    //   'sync_url' => 'https://example.com/quiz/sync/',
    'sync_url' => null,

    // Optional. The super admin can instead paste a key on super/ai.php,
    // where it is stored encrypted. A key here wins over that one, for
    // the provider named: 'claude', 'openai' or 'gemini'.
    'ai' => [
        'provider' => 'claude',
        'api_key'  => null,
    ],

    // Optional. Outgoing email for sign-in codes; the super admin can
    // instead fill it in on super/signin.php. Set here, it wins.
    //   'mail' => [
    //       'host' => 'smtp.hostinger.com', 'port' => 465, 'secure' => 'ssl',
    //       'user' => 'noreply@example.com', 'pass' => '...',
    //       'from' => 'noreply@example.com', 'from_name' => 'Physics Navigator',
    //   ],

    // Optional. Sign in with Google; the super admin can instead paste
    // these on super/signin.php. Switching it on is still done there.
    //   'google' => ['client_id' => '....apps.googleusercontent.com', 'client_secret' => '...'],
];
