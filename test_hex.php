<?php
require 'config/config.php';
require 'lib/Db.php';
$res = Db::all('SELECT id, name, HEX(category) as h, LENGTH(category) as l FROM chapters');
print_r($res);
