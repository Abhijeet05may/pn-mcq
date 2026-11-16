<?php
/**
 * "Write it better with AI" on the plan form: returns a description for
 * the box, JSON. Saves nothing; the admin reads it and presses Save.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('plans');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['ok' => false, 'error' => 'Use the button on the plan form.']));
}
csrf_check();

try {
    if (!Ai::enabled()) {
        throw new RuntimeException('The AI helpers are switched off. A super admin can switch them on under AI helpers.');
    }
    $id = (int)($_POST['id'] ?? 0);
    $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 80);
    if ($name === '') {
        throw new RuntimeException('Give the plan a name first.');
    }
    $days = max(1, (int)($_POST['days'] ?? 28));
    $paise = Plans::paise((string)($_POST['price'] ?? '')) ?? 0;
    // What the plan includes, as the student's card will say it; a new
    // plan has what an institute student has until its column is set.
    $features = $id > 0 ? Plans::features($id, false) : ['Everything an institute student has, until the plan\'s column on Feature access is set'];
    // The courses ticked on the form, so the text never claims more of them.
    $ticked = array_map('intval', (array)($_POST['course_ids'] ?? []));
    $names = array_values(array_filter(array_map(static fn($c) => in_array((int)$c['id'], $ticked, true) ? (string)$c['short_name'] : null, Course::all())));
    if (count(Course::all()) > 1) {
        $features[] = $names ? 'For these courses only: ' . SiteProfile::listWords($names) : 'For every course';
    }
    $text = Ai::planDescription((int)Auth::user()['id'], $name, mb_substr(trim((string)($_POST['description'] ?? '')), 0, 2000),
        $features, $days, Plans::money($paise));
    echo json_encode(['ok' => true, 'text' => mb_substr($text, 0, 2000)]);
} catch (RuntimeException $e) {
    echo json_encode(['ok' => false, 'error' => error_text($e)]);
}
