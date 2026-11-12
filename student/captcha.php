<?php
/**
 * A new CAPTCHA picture for one form ("New picture"): a fresh answer in
 * the session and its SVG, which the page puts in place of the old one.
 */
require_once __DIR__ . '/../config/config.php';

$form = (string)($_GET['f'] ?? '');
if (!in_array($form, Captcha::FORMS, true)) {
    http_response_code(404);
    exit;
}
Captcha::fresh($form);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo Captcha::svg($form);
