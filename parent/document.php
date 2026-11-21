<?php
/**
 * A document of one of the parent's own children (lib/StudentDocs.php,
 * migration 069). Only a child of this parent (Guardian::child()).
 */
require_once __DIR__ . '/../config/config.php';

$parent = Guardian::requireParent();
$d = StudentDocs::find((int)($_GET['id'] ?? 0));
if (!$d || !Guardian::child((int)$parent['id'], (int)$d['student_id'])) {
    http_response_code(404);
    exit('No such document.');
}
StudentDocs::send($d, empty($_GET['dl']));
