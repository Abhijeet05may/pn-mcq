<?php
/**
 * Moved: the AI checker is qbank/ai_fix_run.php since 038, open to editors
 * and admins (owner's choice). Kept so an old bookmark still lands.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);
redirect('qbank/ai_fix_run.php');
