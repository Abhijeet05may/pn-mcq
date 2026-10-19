<?php
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/home.php');
}
csrf_check();

Student::logout();
redirect(Student::loginMode() === Student::LOGIN_OFF ? 'student/info.php' : 'student/login.php');
