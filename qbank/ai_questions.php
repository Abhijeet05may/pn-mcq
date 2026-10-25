<?php
/**
 * The questions the AI wrote that are in the bank: the Questions list,
 * limited to source = 'ai'. They stay in `questions`, so papers, marking
 * and publishing treat them like any other; this page only shows them
 * apart, with every feature of the main list.
 */

declare(strict_types=1);

$listSource = 'ai';
require __DIR__ . '/questions.php';
