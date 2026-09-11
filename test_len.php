<?php
require 'config/config.php';
require 'lib/Db.php';
$c = Db::all('SELECT id, category, LENGTH(category) as len FROM chapters');
var_dump($c);
