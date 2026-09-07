<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/ImageExtractor.php';

Auth::require(AREA_QBANK);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!empty($_SESSION['bulk_import']['stageToken'])) {
        ImageExtractor::discard($_SESSION['bulk_import']['stageToken']);
        unset($_SESSION['bulk_import']);
    }
    flash('Import cancelled.', 'info');
}
redirect('qbank/questions.php');
