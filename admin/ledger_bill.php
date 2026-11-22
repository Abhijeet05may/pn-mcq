<?php
/**
 * A bill on the income and expense book (lib/Ledger.php, migration 076),
 * for an admin who may see its entry. The folder denies everything; this is
 * the only way in.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('ledger');

$e = Ledger::find((int)($_GET['id'] ?? 0));
if (!$e || !Ledger::allows($e)) {
    http_response_code(404);
    exit('That bill is not there.');
}
Ledger::sendBill($e, ($_GET['dl'] ?? '') === '1');
