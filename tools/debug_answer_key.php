<?php
/**
 * Temporary. Delete after use.
 *
 * Shows every "answer" DocxParser would see in an uploaded answer key
 * file, in order, with its raw text — the whole file this time, not
 * just the first 45.
 *
 * Open at: /qbank/debug_answer_key.php?f=filename.docx
 */

declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_QBANK);

header('Content-Type: text/plain; charset=utf-8');

$name = basename((string)($_GET['f'] ?? ''));
$path = __DIR__ . '/' . $name;

if ($name === '' || !is_file($path)) {
    exit("Put the .docx next to this file and pass ?f=filename.docx\n");
}

echo "file: $name\n";
echo "size: " . filesize($path) . " bytes\n";
echo "modified: " . date('Y-m-d H:i:s', filemtime($path)) . "\n\n";

$zip = new ZipArchive();
if ($zip->open($path) !== true) {
    exit("Could not open as a .docx\n");
}
$xml = $zip->getFromName('word/document.xml');
$zip->close();

$doc = new DOMDocument();
$doc->loadXML($xml);

function hasNumPr(DOMElement $p): bool
{
    foreach ($p->getElementsByTagName('*') as $el) {
        if ($el->localName === 'numPr') {
            return true;
        }
    }
    return false;
}

function paraText(DOMElement $p): string
{
    $out = '';
    foreach ($p->getElementsByTagName('*') as $el) {
        if ($el->localName === 't') {
            $out .= $el->textContent;
        }
    }
    return trim($out);
}

$body = $doc->getElementsByTagName('body')->item(0);

$totalParas = 0;
$numbered   = 0;
$answers    = 0;
$strays     = 0;

foreach ($body->childNodes as $node) {
    if ($node->nodeType !== XML_ELEMENT_NODE || $node->localName !== 'p') {
        continue;
    }
    $totalParas++;

    if (!hasNumPr($node)) {
        continue;
    }
    $numbered++;

    $text = paraText($node);
    $looksLikeAnswer = (bool)preg_match('/^\(\s*[a-dA-D]\s*\)/u', $text);

    if ($looksLikeAnswer) {
        $answers++;
    } else {
        $strays++;
    }

    // No cap this time — every numbered paragraph in the file.
    printf("[%3d] %-7s %s\n",
        $numbered,
        $looksLikeAnswer ? 'ANSWER' : 'stray',
        mb_substr($text, 0, 90)
    );
}

echo "\n--- totals across the whole file ---\n";
echo "top-level <w:p> paragraphs : $totalParas\n";
echo "still carrying <w:numPr>  : $numbered\n";
echo "  look like an answer (start with a letter in brackets): $answers\n";
echo "  do not (stray continuation lines)                    : $strays\n";
