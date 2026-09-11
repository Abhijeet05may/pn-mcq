<?php
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SESSION = ['admin' => 1];
require 'config/config.php';
require 'lib/Helpers.php';
require 'lib/Question.php';
require 'lib/Chapter.php';
$chaptersList = Db::all('SELECT id, name, category FROM chapters ORDER BY sort_order, name');
ob_start();
require 'qbank/questions.php';
$out = ob_get_clean();
file_put_contents('test_q.html', $out);
