<?php
/**
 * The old My account page: since 1.81.0 its parts (a copy of the data,
 * deleting the account) are on Settings. Links and bookmarks land there.
 */
require_once __DIR__ . '/../config/config.php';

Tutor::requireTutor();
redirect('tutor/settings.php' . (($_GET['download'] ?? '') === '1' ? '?download=1' : '#data'));
