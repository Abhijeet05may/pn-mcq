<?php
/**
 * The bell's data (lib/Notices.php), as JSON for assets/js/notices.js.
 * GET: the items and how many are unread. POST (with the token): mark
 * them read. Under qbank/ because every staff role may open it; what each
 * role is shown is decided in Notices::forStaff().
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/nav_icons.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// A signed-out browser gets an answer the script understands, not the
// sign-in page.
if (!Auth::check()) {
    http_response_code(401);
    exit(json_encode(['error' => 'signed_out']));
}
Auth::require(AREA_QBANK);
// Asked from the teacher panel by an admin who teaches (2.7.0): the teacher's news.
if (($_GET['as'] ?? '') === 'teacher') {
    Auth::teachAs();
}
$staff = Auth::user() ?? [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    Notices::markSeen((int)($staff['id'] ?? 0));
    exit(json_encode(['ok' => true, 'unread' => 0]));
}

$items = Notices::forStaff($staff);
echo json_encode([
    'unread' => count(array_filter($items, static fn($i) => $i['unread'])),
    'items'  => array_map(static fn(array $i): array => [
        'icon'   => Notices::icon($i['key']),
        'title'  => $i['title'],
        'text'   => $i['text'],
        'ago'    => Notices::ago($i['at']),
        'when'   => fmt_datetime($i['at']),
        'link'   => url($i['link']),
        'unread' => $i['unread'],
    ], $items),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
