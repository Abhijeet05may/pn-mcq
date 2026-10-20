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

    // Claude API key for the AI helpers (explanations, solution drafts
    // and the rest). Leave null and they stay off. The super admin
    // switches them on under super/ once a key is here.
    'ai' => [
        'api_key' => null,
    ],
];
