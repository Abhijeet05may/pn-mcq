<?php
require 'config/config.php';
require 'lib/Chapter.php';
$chapters = Chapter::all('IIT-JEE Advanced');
file_put_contents('test_all.json', json_encode($chapters));
