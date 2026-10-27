<?php

/**
 * After a publish: what does this server hold for the chapter?
 *
 * Counts and fingerprints only. No question text, option, answer or
 * solution ever travels back — the bridge is one-way.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib_sync.php';

header('Content-Type: application/json');

$payload = sync_read_request();
$chapter = sync_chapter($payload);

$count          = 0;
$fingerprints   = [];
$missingFigures = 0;
// Origin => hash of each published question, so the publishing machine
// can tell which are up to date. Hashes only, never content.
$origins        = [];
$unlinked       = 0;

if ($chapter) {
    $rows = Db::all(
        'SELECT fingerprint, origin_id, origin_hash, is_active, image, option1_image, option2_image, option3_image,
                option4_image, option5_image, option6_image
           FROM questions WHERE chapter_id = ?',
        [(int)$chapter['id']]
    );
    $count = count($rows);

    foreach ($rows as $r) {
        if (!empty($r['fingerprint'])) {
            $fingerprints[$r['fingerprint']] = true;
        }
        if ($r['origin_id'] !== null) {
            $origins[(int)$r['origin_id']] = (string)$r['origin_hash'];
        } elseif ((int)$r['is_active'] === 1) {
            // Published before origins existed and never matched since,
            // or made on this site: left as they are.
            $unlinked++;
        }

        // A question whose figure is not on disk shows the student a
        // broken picture. The solution figure is left out on purpose:
        // it is only seen after the paper is closed.
        foreach (['image', 'option1_image', 'option2_image', 'option3_image',
                  'option4_image', 'option5_image', 'option6_image'] as $f) {
            if (!empty($r[$f]) && !is_file(APP_ROOT . '/' . ltrim((string)$r[$f], '/'))) {
                $missingFigures++;
                break;
            }
        }
    }
}

echo json_encode([
    'protocol'        => PublishSync::PROTOCOL,
    'origins'         => (object)$origins,
    'unlinked'        => $unlinked,
    'count'           => $count,
    'fingerprints'    => array_keys($fingerprints),
    'missing_figures' => $missingFigures,
    // A chapter that is not here yet is not visible either.
    'is_visible'      => $chapter ? (bool)$chapter['is_visible'] : false,
]);
