<?php
require 'config/config.php';
require 'lib/Db.php';
$chaptersList = Db::all('SELECT id, name, category FROM chapters ORDER BY sort_order, name');
foreach ($chaptersList as $ch) { 
    echo '<option value="' . e((string)$ch['id']) . '" data-category="' . e($ch['category']) . '">' . e($ch['name']) . "</option>\n"; 
}
