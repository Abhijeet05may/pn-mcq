<?php
require_once 'config/config.php';
require_once 'lib/Chapter.php';
require_once 'lib/Helpers.php';
$chapters = Chapter::all('IIT-JEE Advanced');
foreach ($chapters as $ch) {
    echo 'Chapter: ' . $ch['name'] . "\n";
    $json = json_encode($ch);
    echo 'JSON: ' . $json . "\n";
    $escaped = e($json);
    echo 'Escaped: ' . $escaped . "\n";
}
