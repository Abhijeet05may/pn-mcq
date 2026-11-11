<?php

/**
 * .docx -> questions.
 *
 * Word numbers the questions itself, so there is no literal "1." in
 * the text to match on — a question is any paragraph carrying a
 * <w:numPr>. Everything after it belongs to that question until the
 * next numbered paragraph.
 *
 * Measured against a real 441-question chapter: 441/441 questions and
 * 441/441 answers parsed cleanly.
 */

declare(strict_types=1);

final class DocxParser
{
    public const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    public const M_NS = OmmlToLatex::NS;

    private const IMG_MARK = "\x02IMG\x03";

    /** A problem found while reading a table, carried in the text to its question. */
    private const NOTE_MARK = "\x02NOTE\x03";

    private ?ImageExtractor $images = null;
    /** @var array<int,array{path:string,note:?string}> */
    private array $imageBag = [];
    /** @var string[] */
    private array $noteBag = [];

    public function __construct(private string $stageToken) {}

    // =================================================================
    //  public entry points
    // =================================================================

    /**
     * Parse the question paper.
     * @return array<int,array> one entry per question
     */
    public function parseQuestions(string $file, string $difficulty = 'medium'): array
    {
        $blocks = $this->readBlocks($file, true);
        // Not a single Word-numbered question: perhaps a paper laid out as
        // one table instead (see "DPP table layout" below). Tried only
        // here, so a file the reader above can read is never read that way.
        if ($blocks === []) {
            $dpp = $this->parseDppQuestions($file, $difficulty);
            if ($dpp !== null) {
                return $dpp;
            }
        }
        $out = [];

        foreach ($blocks as $i => $block) {
            $out[] = $this->buildQuestion($block, $i + 1, $difficulty);
        }
        return $out;
    }

    /**
     * Parse the answer key.
     * @return array<int,array{option:?int,solution:string}> keyed 1..n
     */
    public function parseAnswers(string $file): array
    {
        // Question images have all been claimed by now, so the bag can
        // start again for the key. Solutions carry figures of their own
        // and they belong to solution_image, not to the question.
        $this->imageBag = [];

        $blocks = $this->readBlocks($file, true);
        if ($blocks === []) {
            $dpp = $this->parseDppAnswers($file);
            if ($dpp !== null) {
                return $dpp;
            }
        }
        $out = [];

        foreach ($blocks as $i => $block) {
            $first = $this->stripImageMarks(ltrim($this->stripNoteMarks($block[0] ?? '')));

            $options = [];
            $numeric = null;

            // One or more letters: "(c)", "c.", "**(a**)", "(a, c)",
            // "(b) and (d)", "a,b,d" — all appear in real answer keys.
            if (preg_match(
                '/^[\*_\s]*\(?\s*([a-dA-D](?:\s*(?:,|and|&|\/|\s)\s*[a-dA-D])*)\s*\)?(?=[\s.):]|$)/u',
                $first,
                $m
            )) {
                foreach (preg_split('/[^a-dA-D]+/', $m[1], -1, PREG_SPLIT_NO_EMPTY) as $letter) {
                    $n = letter_to_option($letter);
                    if ($n !== null) {
                        $options[] = $n;
                    }
                }
                $first = ltrim(substr($first, strlen($m[0])), ' .):');
            }

            // A bare number is a numerical-value answer. Checked only
            // when no letters were found, so "(c) 25 m/s" stays a
            // multiple-choice answer with a number in its explanation.
            elseif (preg_match('/^[\*_\s]*(-?\d+(?:\.\d+)?)(?=[\s.,)]|$)/u', $first, $m)) {
                $numeric = (float)$m[1];
                $first   = ltrim(substr($first, strlen($m[0])), ' .):');
            }

            // The first line keeps its pictures and table notes; only the
            // answer letters were read off its front.
            $lines = $block;
            $lines[0] = $this->keepMarksBefore($block[0] ?? '', $first);
            $joined = implode("\n", array_filter(
                array_map('trim', $lines),
                static fn($l) => $l !== ''
            ));

            [$joined, $tableNotes] = $this->takeNotes($joined);
            [, $images] = $this->takeImages($joined);
            // Pictures stay where they are in the solution, between its
            // lines, as [[img:...]] markers.
            $solution = $this->inlineImages($joined);

            sort($options);
            $out[$i + 1] = [
                'options'  => array_values(array_unique($options)),
                'numeric'  => $numeric,
                'solution' => normalize_latex(trim($solution)),
                'image'    => null,
                'notes'    => array_values(array_filter(array_map(
                    static fn(array $im): ?string => $im['note'],
                    $images
                ))),
                'table_issues' => $tableNotes,
                'extra_images' => 0,
            ];
        }
        return $out;
    }

    /**
     * Fold an answer key into a parsed question list, by position.
     * Both files come from the same source and carry the same count,
     * so index alignment is the reliable join — there is no shared id.
     */
    /**
     * Fold an answer key into a parsed question list, by position, and
     * work out what kind of question each one is.
     *
     * The type is readable from the two files together, so nobody has
     * to tag 400 questions by hand:
     *
     *   four options + one letter   -> single
     *   four options + two letters  -> multiple
     *   no options   + a number     -> numerical
     *
     * Anything that does not fit one of those is flagged rather than
     * guessed at. A wrongly typed question marks wrongly for every
     * student who ever sees it.
     */
    public static function mergeAnswers(
        array $questions,
        array $answers,
        float $defaultTolerance = 0.01
    ): array {
        foreach ($questions as $i => &$q) {
            $a = $answers[$i + 1] ?? null;

            if ($a === null) {
                $q['issues'][] = 'No answer found at this position in the key.';
                continue;
            }

            if ($a['solution'] !== '') {
                $q['solution'] = $a['solution'];
            }
            if (!empty($a['image'])) {
                $q['solution_image'] = $a['image'];
            }
            foreach ($a['notes'] ?? [] as $note) {
                $q['notes'][] = 'Solution figure: ' . $note;
            }
            foreach ($a['table_issues'] ?? [] as $issue) {
                $q['issues'][] = 'Solution: ' . $issue;
            }
            if (($a['extra_images'] ?? 0) > 0) {
                $q['notes'][] = 'The answer key has more than one picture '
                    . 'here; only the first was kept as the '
                    . 'solution figure.';
            }

            // Labels invented from a figure are a guess made before the
            // key was read. A bare number in the key means the question
            // never had options at all — a numerical question with a
            // diagram looks identical up to this point — so take them
            // back out before the type is worked out.
            if (
                !empty($q['options_in_figure'])
                && $a['numeric'] !== null && $a['options'] === []
            ) {
                for ($n = 1; $n <= MAX_OPTIONS; $n++) {
                    $q['option' . $n] = '';
                }
                $q['options_in_figure'] = false;
            }

            $hasOptions = count(question_options($q)) >= MIN_OPTIONS;
            $letters    = $a['options'];
            $numeric    = $a['numeric'];

            if ($hasOptions && $letters !== []) {
                $q['question_type']   = count($letters) > 1 ? 'multiple' : 'single';
                $q['correct_options'] = implode(',', $letters);
            } elseif (!$hasOptions && $numeric !== null) {
                $q['question_type']       = 'numerical';
                $q['numerical_answer']    = $numeric;
                $q['numerical_tolerance'] = $defaultTolerance;
                // The "could not read four options" complaint was raised
                // before we knew this was a numerical question.
                $q['issues'] = array_values(array_filter(
                    $q['issues'],
                    static fn(string $x): bool => !str_contains($x, 'four options')
                ));
            } elseif ($hasOptions && $numeric !== null) {
                $q['issues'][] = 'The key gives a number but this question '
                    . 'has four options. Pick the right answer below, '
                    . 'or switch the type to numerical.';
            } elseif (!$hasOptions && $letters !== []) {
                $q['question_type']   = 'single';
                $q['correct_options'] = implode(',', $letters);
                $q['issues'][] = 'The key gives a letter but the options could '
                    . 'not be read. Type them in below.';
            } else {
                $q['issues'][] = 'The answer key entry here is neither a letter '
                    . 'nor a number.';
            }
        }
        unset($q);
        return $questions;
    }

    public function imageNotes(): array
    {
        return $this->imageBag;
    }

    // =================================================================
    //  reading
    // =================================================================

    /**
     * Split the document into blocks, one per numbered paragraph.
     * @return array<int,string[]>
     */
    private function readBlocks(string $file, bool $withImages): array
    {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('That file could not be opened as a .docx.');
        }

        $xml = $zip->getFromName('word/document.xml');
        if ($xml === false) {
            $zip->close();
            throw new RuntimeException(
                'No document.xml inside — is this really a Word file?'
            );
        }

        // Reset either way. Parsing the answer key runs straight after the
        // question paper, and a leftover extractor here would still be
        // holding the previous file's archive — closed, and fatal the
        // moment the answer key turns out to contain a picture.
        $this->images = $withImages
            ? new ImageExtractor($zip, $this->stageToken)
            : null;

        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            $zip->close();
            throw new RuntimeException('The document XML is malformed.');
        }

        $body = $doc->getElementsByTagNameNS(self::W_NS, 'body')->item(0);
        if (!$body instanceof DOMElement) {
            $zip->close();
            throw new RuntimeException('The document has no body.');
        }

        $blocks  = [];
        $current = null;

        foreach ($body->childNodes as $node) {
            // A table belongs to the question it sits under, in its place
            // among the paragraphs. One before the first question is a
            // page header and is skipped.
            if ($node instanceof DOMElement && $node->localName === 'tbl') {
                if ($current !== null) {
                    $line = $this->tableLine($node);
                    if (trim($line) !== '') {
                        $current[] = $line;
                    }
                }
                continue;
            }
            if (!$node instanceof DOMElement || $node->localName !== 'p') {
                continue;
            }

            $text = $this->paragraphText($node);
            $text = trim(preg_replace('/[ \t]+/u', ' ', $text));

            if ($this->isNumbered($node)) {
                if ($current !== null) {
                    $blocks[] = $current;
                }
                $current = [$text];
            } elseif ($current !== null && $text !== '') {
                $current[] = $text;
            }
        }
        if ($current !== null) {
            $blocks[] = $current;
        }

        // Everything that needed the archive has happened by now. Drop
        // the extractor with it, so nothing can reach a closed handle.
        $zip->close();
        $this->images = null;

        return $blocks;
    }

    private function isNumbered(DOMElement $p): bool
    {
        foreach ($p->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'pPr') {
                foreach ($child->childNodes as $pr) {
                    if ($pr instanceof DOMElement && $pr->localName === 'numPr') {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Flatten one paragraph, turning equations into $...$ and pictures
     * into a marker we can swap for a real path later.
     */
    private function paragraphText(DOMNode $node): string
    {
        $out = '';

        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }

            if ($child->namespaceURI === self::M_NS) {
                if (in_array($child->localName, ['oMath', 'oMathPara'], true)) {
                    $tex = trim(OmmlToLatex::convert($child));
                    if ($tex !== '') {
                        $out .= '$' . $tex . '$';
                    }
                }
                continue;
            }

            $out .= match ($child->localName) {
                'r'       => $this->runText($child),
                't'       => $child->textContent,
                'tab'     => ' ',
                'br', 'cr' => "\n",
                'sym'     => $this->symbolChar($child),
                'drawing' => $this->grabImage($child),

                // Word stores a figure twice: a modern drawing and an
                // older fallback for previous versions. Reading both
                // pulls every label in the picture into the text twice.
                'AlternateContent' => $this->alternateContent($child),

                // A VML picture — the fallback format some paste
                // paths and older editors produce. It carries its own
                // image the same way a modern drawing does, just via
                // v:imagedata instead of a:blip. This used to be
                // dropped here with no note at all: the figure would
                // simply vanish and nothing would say one had ever
                // been there.
                'pict'    => $this->grabVmlImage($child),

                // Labels inside a diagram belong to the picture, not to
                // the question. Left in, they arrive glued onto the end
                // of the sentence as "0oC90oCABC".
                'txbxContent' => '',
                'textbox'     => '',

                default   => $this->paragraphText($child),
            };
        }
        return $out;
    }

    /**
     * Take the modern branch of an AlternateContent block and ignore
     * the fallback, so a figure is never read twice.
     */
    private function alternateContent(DOMElement $node): string
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'Choice') {
                return $this->paragraphText($child);
            }
        }
        // No modern branch: fall back to the old one rather than
        // dropping the content entirely.
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'Fallback') {
                return $this->paragraphText($child);
            }
        }
        return '';
    }

    /**
     * One run of text, honouring superscript and subscript.
     *
     * Word keeps that formatting in the run's properties, not in the
     * text, so reading the text alone turns 10 with a raised 7 into
     * "107" — which is not obviously wrong, just wrong. The same
     * flattening turns 10 with a raised -7 into "10-7".
     *
     * Unicode has raised forms for digits and signs, which read
     * cleanly and need no maths renderer. Anything without one falls
     * back to LaTeX, where {} gives the empty base that a bare ^ needs.
     */
    private function runText(DOMElement $run): string
    {
        $text = $this->paragraphText($run);
        if ($text === '') {
            return '';
        }

        $align = $this->verticalAlign($run);
        if ($align === null) {
            return $text;
        }

        // A raised "o" or "O" is somebody typing a degree sign; there
        // is no other reason to raise that letter on its own.
        $raised = trim($text);
        if ($align === 'superscript' && ($raised === 'o' || $raised === 'O')) {
            return '°';
        }

        $map = $align === 'superscript'
            ? [
                '0' => '⁰',
                '1' => '¹',
                '2' => '²',
                '3' => '³',
                '4' => '⁴',
                '5' => '⁵',
                '6' => '⁶',
                '7' => '⁷',
                '8' => '⁸',
                '9' => '⁹',
                '+' => '⁺',
                '-' => '⁻',
                '−' => '⁻',
                '=' => '⁼',
                '(' => '⁽',
                ')' => '⁾',
                'n' => 'ⁿ',
                'i' => 'ⁱ',
                ' ' => ''
            ]
            : [
                '0' => '₀',
                '1' => '₁',
                '2' => '₂',
                '3' => '₃',
                '4' => '₄',
                '5' => '₅',
                '6' => '₆',
                '7' => '₇',
                '8' => '₈',
                '9' => '₉',
                '+' => '₊',
                '-' => '₋',
                '−' => '₋',
                '=' => '₌',
                '(' => '₍',
                ')' => '₎',
                ' ' => ''
            ];

        $out    = '';
        $mapped = true;

        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            if (!isset($map[$ch])) {
                $mapped = false;
                break;
            }
            $out .= $map[$ch];
        }

        if ($mapped) {
            return $out;
        }

        $marker = $align === 'superscript' ? '^' : '_';
        return '${}' . $marker . '{' . trim($text) . '}$';
    }

    /** 'superscript', 'subscript', or null for ordinary text. */
    private function verticalAlign(DOMElement $run): ?string
    {
        foreach ($run->childNodes as $child) {
            if (!$child instanceof DOMElement || $child->localName !== 'rPr') {
                continue;
            }
            foreach ($child->childNodes as $pr) {
                if ($pr instanceof DOMElement && $pr->localName === 'vertAlign') {
                    $val = $pr->getAttributeNS(self::W_NS, 'val');
                    if ($val === 'superscript' || $val === 'subscript') {
                        return $val;
                    }
                }
            }
        }
        return null;
    }

    /**
     * <w:sym w:font="Symbol" w:char="F071"/> holds a character with no
     * text node of its own, so it would otherwise vanish entirely.
     */
    private function symbolChar(DOMElement $sym): string
    {
        $hex = $sym->getAttributeNS(self::W_NS, 'char');
        if ($hex === '') {
            return '';
        }
        $code = hexdec($hex);
        return SYMBOL_FONT_MAP[$code & 0xFF] ?? '';
    }

    private function grabImage(DOMElement $drawing): string
    {
        if ($this->images === null) {
            return '';
        }
        foreach ($drawing->getElementsByTagName('*') as $el) {
            if ($el->localName !== 'blip') {
                continue;
            }
            foreach (['embed', 'link'] as $attr) {
                $id = $el->getAttributeNS(
                    'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                    $attr
                );
                if ($id === '') {
                    continue;
                }
                $got = $this->images->extract($id);
                if ($got !== null) {
                    $this->imageBag[] = $got;
                    return self::IMG_MARK . (count($this->imageBag) - 1) . self::IMG_MARK;
                }
            }
        }
        return '';
    }

    /**
     * A picture reached through the older VML branch (<w:pict>) rather
     * than a modern drawing.
     *
     * Deliberately narrow: only a plain VML picture is extracted. A
     * <v:group> — several shapes making up a drawing, occasionally
     * with one or two of them carrying a real image fragment inside a
     * mostly hand-drawn figure — is left untouched. Pulling isolated
     * fragments out of a group like that has produced confusing partial
     * pictures before; a group has to be turned into one picture by
     * hand (Save as Picture in Word) or attached from the import
     * preview, the same as a figure with no image at all.
     */
    private function grabVmlImage(DOMElement $pict): string
    {
        if ($this->images === null) {
            return '';
        }

        foreach ($pict->getElementsByTagName('*') as $el) {
            if ($el->localName === 'group') {
                return '';
            }
        }

        foreach ($pict->getElementsByTagName('*') as $el) {
            if ($el->localName !== 'imagedata') {
                continue;
            }
            // VML uses r:id; a couple of older variants use r:embed or
            // r:href for the same purpose.
            foreach (['id', 'embed', 'href'] as $attr) {
                $rid = $el->getAttributeNS(
                    'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                    $attr
                );
                if ($rid === '') {
                    continue;
                }
                $got = $this->images->extract($rid);
                if ($got !== null) {
                    $this->imageBag[] = $got;
                    return self::IMG_MARK . (count($this->imageBag) - 1) . self::IMG_MARK;
                }
            }
        }
        return '';
    }

    // =================================================================
    //  tables
    // =================================================================

    /**
     * One Word table as a line of the question.
     *
     * Usually a [[table]] block (lib/RichText.php). A table that is the
     * options laid out in a grid — four cells starting (a) to (d), A to
     * D or 1 to 4 — comes back as an ordinary "(a) … (b) …" line instead,
     * so the options are read the same way as when they are typed out.
     */
    private function tableLine(DOMElement $tbl): string
    {
        $rows = [];
        $nested = false;
        foreach ($this->childElements($tbl, 'tr') as $r => $tr) {
            $isHeader = false;
            foreach ($this->childElements($tr, 'trPr') as $trPr) {
                $isHeader = $isHeader || $this->childElements($trPr, 'tblHeader') !== [];
            }
            $cells = [];
            foreach ($this->childElements($tr, 'tc') as $tc) {
                $span = 1;
                $vMerge = null;
                foreach ($this->childElements($tc, 'tcPr') as $pr) {
                    foreach ($pr->childNodes as $x) {
                        if (!$x instanceof DOMElement) continue;
                        if ($x->localName === 'gridSpan') {
                            $span = max(1, min(20, (int)$x->getAttributeNS(self::W_NS, 'val')));
                        } elseif ($x->localName === 'vMerge') {
                            $vMerge = $x->getAttributeNS(self::W_NS, 'val') === 'restart' ? 'restart' : 'continue';
                        }
                    }
                }
                $parts = [];
                foreach ($tc->childNodes as $x) {
                    if (!$x instanceof DOMElement) continue;
                    if ($x->localName === 'p') {
                        $t = trim(preg_replace('/[ \t]+/u', ' ', $this->paragraphText($x)));
                        if ($t !== '') $parts[] = $t;
                    } elseif ($x->localName === 'tbl') {
                        // A table inside a cell: its words are kept, its shape is not.
                        $nested = true;
                        $inner = [];
                        foreach ($x->getElementsByTagNameNS(self::W_NS, 'p') as $p) {
                            $t = trim(preg_replace('/[ \t]+/u', ' ', $this->paragraphText($p)));
                            if ($t !== '') $inner[] = $t;
                        }
                        if ($inner) $parts[] = implode(' ', $inner);
                    }
                }
                $cells[] = ['text' => implode("\n", $parts), 'span' => $span, 'vmerge' => $vMerge, 'bold' => $this->allBold($tc)];
            }
            $rows[] = ['header' => $isHeader, 'cells' => $cells];
        }
        if (!$rows) {
            return '';
        }

        $options = $this->optionsFromTable($rows);
        if ($options !== null) {
            return $options;
        }

        // First row as a header: marked so in Word, or bold all through.
        if (!$rows[0]['header']) {
            $filled = array_filter($rows[0]['cells'], static fn($c) => trim($c['text']) !== '');
            $rows[0]['header'] = count($rows) > 1 && $filled && count(array_filter($filled, static fn($c) => $c['bold'])) === count($filled);
        }

        // Cells merged downwards: the first one gets the rowspan, the
        // ones under it go. Columns are counted across merged cells.
        $html = '<table>';
        $open = [];          // grid column => [row, cell] carrying the rowspan
        $out = [];
        foreach ($rows as $r => $row) {
            $col = 0;
            foreach ($row['cells'] as $c => $cell) {
                if ($cell['vmerge'] === 'continue' && isset($open[$col])) {
                    [$rr, $cc] = $open[$col];
                    $out[$rr][$cc]['rowspan']++;
                    $col += $cell['span'];
                    continue;
                }
                for ($k = 0; $k < $cell['span']; $k++) {
                    unset($open[$col + $k]);
                }
                if ($cell['vmerge'] === 'restart') {
                    $open[$col] = [$r, $c];
                }
                $out[$r][$c] = $cell + ['rowspan' => 1];
                $col += $cell['span'];
            }
        }
        foreach ($rows as $r => $row) {
            $tag = $row['header'] ? 'th' : 'td';
            $html .= '<tr>';
            foreach ($out[$r] ?? [] as $cell) {
                $html .= '<' . $tag
                    . ($cell['span'] > 1 ? ' colspan="' . $cell['span'] . '"' : '')
                    . ($cell['rowspan'] > 1 ? ' rowspan="' . $cell['rowspan'] . '"' : '')
                    . '>' . $this->cellHtml($cell['text']) . '</' . $tag . '>';
            }
            $html .= '</tr>';
        }
        $html .= '</table>';

        $clean = RichText::sanitizeTable($html);
        if ($clean === null) {
            // Too big or too odd to keep as a table: its words stay, in
            // order, and somebody is asked to look.
            $words = [];
            foreach ($rows as $row) {
                $words[] = implode(' | ', array_map(static fn($c) => str_replace("\n", ' ', $c['text']), $row['cells']));
            }
            return implode("\n", $words) . $this->note('A table could not be kept as a table (over ' . RichText::MAX_ROWS
                . ' rows or ' . RichText::MAX_COLS . ' columns, or unreadable); its text was kept in order. Check it.');
        }
        return "\n[[table]]\n" . $clean . "\n[[/table]]\n"
            . ($nested ? $this->note('A table inside a table was flattened into one cell. Check it.') : '');
    }

    /** Cell text as HTML: escaped, line breaks as <br>, pictures as markers. */
    private function cellHtml(string $text): string
    {
        $h = nl2br(htmlspecialchars(normalize_latex($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'), false);
        $mark = preg_quote(self::IMG_MARK, '/');
        return preg_replace_callback('/' . $mark . '(\d+)' . $mark . '/', function (array $m): string {
            $img = $this->imageBag[(int)$m[1]] ?? null;
            return $img !== null ? '[[img:' . $img['path'] . ']]' : '';
        }, $h) ?? $h;
    }

    /**
     * Four to six cells, read row by row, each starting with the next
     * label (a, b, c… or A, B, C… or 1, 2, 3…): the options, laid out in
     * a grid. Anything else is a real table.
     */
    private function optionsFromTable(array $rows): ?string
    {
        $cells = [];
        foreach ($rows as $row) {
            foreach ($row['cells'] as $c) {
                if (trim($this->stripImageMarks($c['text'])) !== '' || str_contains($c['text'], self::IMG_MARK)) {
                    $cells[] = $c['text'];
                }
            }
        }
        if (count($cells) < MIN_OPTIONS || count($cells) > MAX_OPTIONS) {
            return null;
        }
        $style = null;
        $out = '';
        foreach ($cells as $i => $text) {
            $probe = ltrim($this->stripImageMarks($text));
            if (!preg_match('/^(?:\(\s*([a-fA-F1-6])\s*\)|([a-fA-F1-6])\s*[).:])\s*/u', $probe, $m)) {
                return null;
            }
            $label = $m[1] !== '' ? $m[1] : $m[2];
            $kind = ctype_digit($label) ? '1' : (ctype_upper($label) ? 'A' : 'a');
            $style ??= $kind;
            $want = $style === '1' ? (string)($i + 1) : chr(ord($style) + $i);
            if ($kind !== $style || $label !== $want) {
                return null;
            }
            // The label goes, the rest of the cell (pictures included) stays.
            $rest = substr($text, strpos($text, $m[0]) + strlen($m[0]));
            $out .= ' (' . chr(ord('a') + $i) . ') ' . str_replace("\n", ' ', trim($rest));
        }
        return trim($out);
    }

    private function allBold(DOMElement $tc): bool
    {
        $any = false;
        foreach ($tc->getElementsByTagNameNS(self::W_NS, 'r') as $run) {
            if (trim($run->textContent) === '') continue;
            $any = true;
            $bold = false;
            foreach ($this->childElements($run, 'rPr') as $rPr) {
                foreach ($this->childElements($rPr, 'b') as $b) {
                    $v = $b->getAttributeNS(self::W_NS, 'val');
                    $bold = $v === '' || !in_array($v, ['0', 'false', 'off'], true);
                }
            }
            if (!$bold) return false;
        }
        return $any;
    }

    /** @return DOMElement[] direct children with this local name */
    private function childElements(DOMElement $el, string $name): array
    {
        $out = [];
        foreach ($el->childNodes as $c) {
            if ($c instanceof DOMElement && $c->localName === $name) {
                $out[] = $c;
            }
        }
        return $out;
    }

    private function note(string $text): string
    {
        $this->noteBag[] = $text;
        return self::NOTE_MARK . (count($this->noteBag) - 1) . self::NOTE_MARK;
    }

    /** @return array{0:string,1:string[]} text without note marks, and the notes */
    private function takeNotes(string $s): array
    {
        $found = [];
        $mark = preg_quote(self::NOTE_MARK, '/');
        $clean = preg_replace_callback('/' . $mark . '(\d+)' . $mark . '/', function (array $m) use (&$found): string {
            if (isset($this->noteBag[(int)$m[1]])) {
                $found[] = $this->noteBag[(int)$m[1]];
            }
            return '';
        }, $s);
        return [$clean ?? $s, $found];
    }

    private function stripNoteMarks(string $s): string
    {
        return $this->takeNotes($s)[0];
    }

    /** Put back the picture and note marks of $original that $stripped lost. */
    private function keepMarksBefore(string $original, string $stripped): string
    {
        preg_match_all('/(?:' . preg_quote(self::IMG_MARK, '/') . '\d+' . preg_quote(self::IMG_MARK, '/')
            . '|' . preg_quote(self::NOTE_MARK, '/') . '\d+' . preg_quote(self::NOTE_MARK, '/') . ')/', $original, $m);
        return $m[0] ? $stripped . ' ' . implode(' ', $m[0]) : $stripped;
    }

    /** Picture marks as [[img:...]] markers on lines of their own. */
    private function inlineImages(string $s): string
    {
        $mark = preg_quote(self::IMG_MARK, '/');
        $out = preg_replace_callback('/\s*' . $mark . '(\d+)' . $mark . '\s*/', function (array $m): string {
            $img = $this->imageBag[(int)$m[1]] ?? null;
            return $img !== null ? "\n[[img:" . $img['path'] . "]]\n" : ' ';
        }, $s) ?? $s;
        return preg_replace("/\n{2,}/", "\n", $out) ?? $out;
    }

    // =================================================================
    //  turning one block into a question
    // =================================================================

    private function buildQuestion(array $lines, int $position, string $difficulty): array
    {
        $q = [
            'position'        => $position,
            'difficulty'      => $difficulty,
            'question'        => '',
            'option1' => '',
            'option2' => '',
            'option3' => '',
            'option4' => '',
            'option5' => '',
            'option6' => '',
            'question_type'   => 'single',
            'correct_options' => '',
            'numerical_answer'    => null,
            'numerical_tolerance' => 0,
            'solution'        => '',
            'image'           => null,
            'solution_image'  => null,
            'options_in_figure' => false,
            'issues'          => [],
            'notes'           => [],
        ];

        // Problems found while reading a table travel in the text; they
        // become this question's issues here.
        foreach ($lines as $k => $line) {
            [$lines[$k], $found] = $this->takeNotes($line);
            foreach ($found as $note) {
                $q['issues'][] = $note;
            }
        }

        $stem = array_shift($lines) ?? '';
        $opts = '';
        $sol  = '';

        foreach ($lines as $line) {
            $probe = ltrim($this->stripImageMarks($line));
            // A table block stays on its own line, the way RichText
            // expects it; everything else is run together with a space.
            $glue = str_contains($line, '[[table]]') ? "\n" : ' ';

            // Some papers keep the worked solution with the question.
            // Everything past that marker, pictures and tables included,
            // belongs to the solution rather than to the question.
            if ($sol === '' && preg_match('/^Solution\s*[:.\-]\s*(.*)$/ui', $probe, $m)) {
                $sol = ' ' . ($m[1] !== '' ? $m[1] : $line);
                continue;
            }
            if ($sol !== '') {
                $sol .= $glue . $line;
                continue;
            }

            // A picture or a table before the "(a)" must not hide the
            // option block; once the options have started, anything
            // more — a table included — belongs with them, by the same
            // position a picture already follows. A table defaults to
            // the question only because that is where one usually sits
            // (a truth table the question asks about); once an option
            // has genuinely started, a table found after it is one
            // option's content, not the question's.
            if ($opts !== '' || preg_match('/^\(\s*a\s*\)/u', $probe)) {
                $opts .= $glue . $line;
            } else {
                $stem .= $glue . $line;
            }
        }

        // Some questions keep their options on the same line as the stem.
        if (trim($opts) === '') {
            $at = $this->findLabel($stem, 'a', 0);
            if ($at !== null) {
                $opts = substr($stem, $at[0]);
                $stem = substr($stem, 0, $at[0]);
            }
        }

        // Pictures follow the part of the question they sat in. In the
        // question and the solution they stay where they were, as
        // [[img:...]] markers, so text-picture-text keeps its order.
        $stemMarked = $this->inlineImages($stem);
        [$stem, $stemImages] = $this->takeImages($stem);
        $optsRaw = $opts;
        [$opts, $optImages]  = $this->takeImages($opts);
        [, $solImages]       = $this->takeImages($sol);
        $sol = $this->inlineImages($sol);

        $questionImages = array_merge($stemImages, $optImages);

        // The separate figure column is used only where the picture is
        // the options themselves (one composite figure); set below.
        $q['image']          = null;
        $q['solution_image'] = null;

        foreach ($questionImages as $img) {
            if ($img['note']) {
                if ($img['blocking'] ?? false) {
                    $q['issues'][] = $img['note'];
                } else {
                    $q['notes'][] = $img['note'];
                }
            }
        }
        foreach ($solImages as $img) {
            if ($img['note']) {
                $q['notes'][] = 'Solution figure: ' . $img['note'];
            }
        }

        // The question with its pictures in place; the branches below
        // that need the old single-figure shape set it again.
        $q['question'] = normalize_latex(trim($stemMarked));
        if (trim($sol) !== '') {
            $q['solution'] = normalize_latex(trim($sol));
        }

        // Whether a picture or a table sits anywhere among the options,
        // decided on the raw blob, before anything is stripped out of
        // it. Once true, the split has to happen by label position:
        // splitOptions() works on text with every picture already taken
        // out, so a picture that sits beside real option text (not the
        // whole of it) would otherwise just be lost.
        $hasMediaInOpts = $optsRaw !== ''
            && (str_contains($optsRaw, self::IMG_MARK) || str_contains($optsRaw, '[[table]]'));

        if (!$hasMediaInOpts && ($split = $this->splitOptions($opts)) !== null) {
            // Ordinary text options: unchanged from before pictures and
            // tables inside the options existed.
            foreach ($split as $index => $text) {
                $q['option' . ($index + 1)] = normalize_latex($text);
            }
        } elseif ($hasMediaInOpts && ($slices = $this->splitOptionsByPosition($optsRaw)) !== null) {
            // Each option is whatever sat between its label and the
            // next. A picture alone keeps the established option_image
            // shape; a table, plain text, several pictures, or any mix
            // of them becomes the option's own text, carrying
            // [[img:...]] and [[table]]...[[/table]] markers the same
            // way the question and solution already do. The label
            // position decides this — not a guess about which option
            // "looks like" it has a picture.
            foreach ($slices as $index => $raw) {
                $n = $index + 1;
                $one = $this->classifyOption($raw);
                if ($one['image'] !== null) {
                    $q['option' . $n . '_image'] = $one['image']['path'];
                } else {
                    $q['option' . $n] = $one['text'];
                }
                if ($one['issue'] !== null) {
                    $q['issues'][] = 'Option (' . chr(ord('a') + $index) . ') has '
                        . $one['issue'] . ' — keep one.';
                }
            }
        } elseif ($hasMediaInOpts) {
            // A picture or a table sits among the options, but not all
            // four (a) to (d) labels could be found in the text to
            // place it against.
            $q['issues'][] = 'Found a picture or a table near the options, but '
                . 'could not find all four (a) to (d) labels. Check this one by hand.';
        } elseif (count($questionImages) === 1) {
            // Kept as the separate figure: it is what the student picks from.
            $q['image'] = $questionImages[0]['path'];
            $q['question'] = normalize_latex(trim($stem));
            // One figure carrying all the choices, labelled (a) to (d)
            // inside the picture itself. There is no option text in the
            // document to find, so the labels stand in for it and the
            // student picks against the figure.
            //
            // Held to exactly one picture on purpose: with two, the first
            // may be the question's own diagram and the choices the one
            // that got dropped, and inventing labels would hide that.
            $q['options_in_figure'] = true;
            $letters = ['a', 'b', 'c', 'd', 'e', 'f'];
            for ($n = 1; $n <= MIN_OPTIONS; $n++) {
                $q['option' . $n] = '(' . $letters[$n - 1] . ')';
            }
        } else {
            $q['issues'][] = 'Could not read four options (a) to (d). '
                . 'Type them in below.';
        }

        if ($q['question'] === '') {
            $q['issues'][] = 'The question text came out empty.';
        }

        return $q;
    }

    /**
     * Pull out (a)(b)(c)(d) in order.
     *
     * Markers are matched left to right rather than all at once, so an
     * option whose own text reads "(a) and (b) both" does not derail
     * the split. Equation spans are masked first, because a formula
     * like $(d)-1,-1,1$ contains a marker that isn't one — and if
     * masking leaves us short, the unmasked pass catches the reverse
     * case where a genuine marker was absorbed into an equation.
     */
    private function splitOptions(string $blob): ?array
    {
        return $this->sequentialSplit($blob, $this->maskMath($blob))
            ?? $this->sequentialSplit($blob, $blob);
    }

    /**
     * Where each option starts and ends, by label position alone — used
     * when a picture or a table sits among the options, so splitOptions()
     * (which works on text with every picture already taken out, and
     * refuses an option that comes out empty) cannot be used: taking a
     * picture out first would either strip it from an option that is
     * more than just that picture, or leave a now-empty slice that
     * splitOptions() would then wrongly reject.
     *
     * @return string[]|null raw (unstripped) slices, one per option found
     */
    private function splitOptionsByPosition(string $blob): ?array
    {
        $marks = $this->labelOffsets($this->maskMath($blob)) ?? $this->labelOffsets($blob);
        if ($marks === null) {
            return null;
        }

        $out = [];
        foreach ($marks as $i => [, $end]) {
            $stop = $marks[$i + 1][0] ?? strlen($blob);
            $out[] = trim(substr($blob, $end, $stop - $end), " \t.:;");
        }
        return $out;
    }

    /** @return array{0:int,1:int}[]|null byte offsets of each "(x)" found, in order */
    private function labelOffsets(string $searchIn): ?array
    {
        $letters = array_slice(['a', 'b', 'c', 'd', 'e', 'f'], 0, MAX_OPTIONS);
        $marks   = [];
        $from    = 0;

        foreach ($letters as $index => $letter) {
            $hit = $this->findLabel($searchIn, $letter, $from);
            if ($hit === null) {
                if ($index < MIN_OPTIONS) {
                    return null;
                }
                break;
            }
            $marks[] = $hit;
            $from = $hit[1];
        }
        return $marks;
    }

    /**
     * What one option's raw slice (marks and all) turns out to be: a
     * single picture — the established option_image shape — a few
     * pictures with nothing else, which a person has to pick between, or
     * text that may itself carry [[img:...]] and [[table]]...[[/table]]
     * markers, the same convention the question and solution text
     * already use.
     *
     * @return array{image:?array,text:string,issue:?string}
     */
    private function classifyOption(string $raw): array
    {
        [$stripped, $imgs] = $this->takeImages($raw);
        $hasTable = str_contains($raw, '[[table]]');
        $bare = trim($stripped, " \t.:;\n");

        if (count($imgs) === 1 && $bare === '' && !$hasTable) {
            return ['image' => $imgs[0], 'text' => '', 'issue' => null];
        }

        $issue = (count($imgs) >= 2 && $bare === '' && !$hasTable)
            ? (count($imgs) . ' pictures')
            : null;
        return [
            'image' => null,
            'text'  => normalize_latex(trim($this->inlineImages($raw))),
            'issue' => $issue,
        ];
    }

    /**
     * Pull the options out in order.
     *
     * Four are required; a fifth and sixth are taken when present,
     * because some multiple-correct questions carry them. Stopping at
     * the first letter that is missing means a stray "(f)" elsewhere in
     * the text cannot invent an option out of nowhere.
     *
     * @return string[]|null values indexed from 0, one per option found
     */
    private function sequentialSplit(string $blob, string $searchIn): ?array
    {
        $letters = array_slice(['a', 'b', 'c', 'd', 'e', 'f'], 0, MAX_OPTIONS);
        $marks   = [];
        $from    = 0;

        foreach ($letters as $index => $letter) {
            $hit = $this->findLabel($searchIn, $letter, $from);

            if ($hit === null) {
                // The first four are compulsory; anything past that is a
                // bonus and its absence just ends the list.
                if ($index < MIN_OPTIONS) {
                    return null;
                }
                break;
            }

            $marks[] = $hit;
            $from = $hit[1];
        }

        $out = [];
        foreach ($marks as $i => [$start, $end]) {
            $stop = $marks[$i + 1][0] ?? strlen($blob);
            $out[] = trim(substr($blob, $end, $stop - $end), " \t.:;");
        }

        // A trailing option that came out empty was a false match, not a
        // real option — drop it rather than failing the whole question.
        while (count($out) > MIN_OPTIONS && end($out) === '') {
            array_pop($out);
        }

        foreach ($out as $text) {
            if ($text === '') {
                return null;
            }
        }
        return $out;
    }

    /** @return array{0:int,1:int}|null byte offsets of "(x)" */
    private function findLabel(string $haystack, string $letter, int $from): ?array
    {
        if (!preg_match(
            '/\(\s*' . $letter . '\s*\)/ui',
            $haystack,
            $m,
            PREG_OFFSET_CAPTURE,
            $from
        )) {
            return null;
        }
        return [$m[0][1], $m[0][1] + strlen($m[0][0])];
    }

    /**
     * Replace $...$ spans and [[table]]...[[/table]] blocks with filler,
     * so a label-shaped "(a)" inside a formula or a table cell's own text
     * cannot be mistaken for an option marker. Length-preserving, so an
     * offset found in the masked string is still valid in the original.
     */
    private function maskMath(string $s): string
    {
        $out = $this->maskSpans($s, '$', '$');
        return $this->maskSpans($out, '[[table]]', '[[/table]]');
    }

    private function maskSpans(string $s, string $open, string $close): string
    {
        $out = $s;
        $i = 0;
        while (($a = strpos($out, $open, $i)) !== false) {
            $b = strpos($out, $close, $a + strlen($open));
            if ($b === false) {
                break;
            }
            $end = $b + strlen($close);
            $out = substr($out, 0, $a)
                . str_repeat("\x01", $end - $a)
                . substr($out, $end);
            $i = $end;
        }
        return $out;
    }

    private function stripImageMarks(string $s): string
    {
        return preg_replace(
            '/' . preg_quote(self::IMG_MARK, '/') . '\d+'
                . preg_quote(self::IMG_MARK, '/') . '/',
            '',
            $s
        ) ?? $s;
    }

    /** @return array{0:string,1:array} text without markers, plus the images */
    private function takeImages(string $s): array
    {
        $found = [];
        $mark  = preg_quote(self::IMG_MARK, '/');

        $clean = preg_replace_callback(
            '/' . $mark . '(\d+)' . $mark . '/',
            function (array $m) use (&$found): string {
                $img = $this->imageBag[(int)$m[1]] ?? null;
                if ($img !== null) {
                    $found[] = $img;
                }
                return '';
            },
            $s
        );
        return [$clean ?? $s, $found];
    }

    // =================================================================
    //  DPP table layout
    // =================================================================
    //
    // Some question banks export a paper as one big table instead of
    // Word-numbered paragraphs: a row "1. | the question", then rows of
    // label cells "a)" "b)" … each followed by its option — four to a
    // row, two to a row, or one per row — and blank rows in between.
    // The key comes as a table of worked solutions ("1 | (d) …") and an
    // ANSWER-KEY grid ("Q. 1 2 3 …" above "A. D B C …"). Nothing in such
    // a file is Word-numbered, so readBlocks() finds no question at all;
    // only then is this reader tried.
    //
    // It turns each question into the same lines readBlocks() would
    // give, so buildQuestion() does the rest exactly as for the old
    // layout: options, picture options, tables, maths.

    /** @var array<int,int> question index => the number printed in the paper */
    private array $dppNumbers = [];

    /** @return array<int,array>|null null when the file is not in this layout */
    private function parseDppQuestions(string $file, string $difficulty): ?array
    {
        $found = $this->readDppQuestionBlocks($file);
        if ($found === null) {
            return null;
        }

        $out = [];
        $this->dppNumbers = [];
        $expect = 1;
        foreach ($found as $i => [$number, $lines]) {
            $q = $this->buildQuestion($lines, $number, $difficulty);
            // The key is matched by the printed number, so a gap here is
            // harmless — but worth saying, in case the gap is a lost question.
            if ($number !== $expect) {
                $q['notes'][] = 'This is question ' . $number . ' in the paper, where ' . $expect
                    . ' was expected next. Its answer is read from number ' . $number . ' in the key.';
            }
            $expect = $number + 1;
            $this->dppNumbers[$i] = $number;
            $out[] = $q;
        }
        return $out;
    }

    /**
     * @return array<int,array{0:int,1:string[]}>|null each question's
     *         printed number and its lines, or null when no table in the
     *         file looks like a DPP question table
     */
    private function readDppQuestionBlocks(string $file): ?array
    {
        [$zip, $body] = $this->openBody($file);

        try {
            // Decided on the plain text alone, before any picture is pulled
            // out, so a file that is not in this layout leaves nothing staged.
            $tables = [];
            foreach ($this->childElements($body, 'tbl') as $tbl) {
                if ($this->looksLikeDppPaper($tbl)) {
                    $tables[] = $tbl;
                }
            }
            if ($tables === []) {
                return null;
            }

            $this->images = new ImageExtractor($zip, $this->stageToken);
            $blocks = [];
            $current = null;

            foreach ($tables as $tbl) {
                foreach ($this->childElements($tbl, 'tr') as $tr) {
                    $cells = $this->childElements($tr, 'tc');
                    if ($cells === []) {
                        continue;
                    }

                    $number = $this->dppQuestionNumber($cells);
                    if ($number !== null) {
                        if ($current !== null) {
                            $blocks[] = $current;
                        }
                        $lines = [];
                        foreach (array_slice($cells, 1) as $tc) {
                            array_push($lines, ...$this->dppCellLines($tc));
                        }
                        $current = [$number, $lines !== [] ? $lines : ['']];
                        continue;
                    }

                    // Rows above the first question are the paper's own header.
                    if ($current === null) {
                        continue;
                    }

                    $options = $this->dppOptionLines($cells);
                    if ($options !== null) {
                        array_push($current[1], ...$options);
                        continue;
                    }

                    // Anything else in a question's rows (a figure on a row
                    // of its own, a second paragraph) stays with it, in place.
                    foreach ($cells as $tc) {
                        array_push($current[1], ...$this->dppCellLines($tc));
                    }
                }
            }
            if ($current !== null) {
                $blocks[] = $current;
            }
            return $blocks;
        } finally {
            $zip->close();
            $this->images = null;
        }
    }

    /** A question table: at least two "N. | text" rows and a set of option labels. */
    private function looksLikeDppPaper(DOMElement $tbl): bool
    {
        $questions = 0;
        $labels = 0;
        foreach ($this->childElements($tbl, 'tr') as $tr) {
            $cells = $this->childElements($tr, 'tc');
            if ($cells === []) {
                continue;
            }
            if ($this->dppQuestionNumber($cells) !== null) {
                $questions++;
            }
            foreach ($cells as $tc) {
                if ($this->dppLabel($tc) !== null) {
                    $labels++;
                }
            }
        }
        return $questions >= 2 && $labels >= MIN_OPTIONS;
    }

    /**
     * The printed number of a question row — a first cell holding only
     * "12", "12." or "12)" with text beside it — or null for any other row.
     *
     * @param DOMElement[] $cells
     */
    private function dppQuestionNumber(array $cells): ?int
    {
        if (count($cells) < 2) {
            return null;
        }
        if (!preg_match('/^(\d{1,3})\s*[.)]?$/u', $this->cellPlain($cells[0]), $m)) {
            return null;
        }
        foreach (array_slice($cells, 1) as $tc) {
            if ($this->cellPlain($tc) !== '' || $this->hasPicture($tc)) {
                return (int)$m[1];
            }
        }
        return null;
    }

    /** "a)", "(a)", "a." or "A)" alone in a cell: the option it labels, 'a'…'f'. */
    private function dppLabel(DOMElement $tc): ?string
    {
        if ($this->hasPicture($tc)) {
            return null;
        }
        if (preg_match('/^(?:\(\s*([a-f])\s*\)|([a-f])\s*[).])$/ui', $this->cellPlain($tc), $m)) {
            return strtolower($m[1] !== '' ? $m[1] : $m[2]);
        }
        return null;
    }

    /**
     * An option row as "(a) …" lines, one per option, the label's
     * content being every cell after it up to the next label. Null when
     * the row holds no label at all.
     *
     * @param DOMElement[] $cells
     * @return string[]|null
     */
    private function dppOptionLines(array $cells): ?array
    {
        $options = [];
        $letter = null;
        foreach ($cells as $tc) {
            $label = $this->dppLabel($tc);
            if ($label !== null) {
                $letter = $label;
                $options[$letter] = [];
                continue;
            }
            if ($letter !== null) {
                array_push($options[$letter], ...$this->dppCellLines($tc));
            } elseif ($this->cellPlain($tc) !== '' || $this->hasPicture($tc)) {
                // Content before any label: not an option row.
                return null;
            }
        }
        if ($options === []) {
            return null;
        }
        $out = [];
        foreach ($options as $l => $parts) {
            $out[] = '(' . $l . ') ' . implode(' ', $parts);
        }
        return $out;
    }

    /** A cell's paragraphs as lines: maths as $…$, pictures as marks, a table as a block. */
    private function dppCellLines(DOMElement $tc): array
    {
        $lines = [];
        foreach ($tc->childNodes as $x) {
            if (!$x instanceof DOMElement) {
                continue;
            }
            if ($x->localName === 'p') {
                $t = trim(preg_replace('/[ \t]+/u', ' ', $this->paragraphText($x)));
                if ($t !== '') {
                    $lines[] = $t;
                }
            } elseif ($x->localName === 'tbl') {
                $t = $this->tableLine($x);
                if (trim($t) !== '') {
                    $lines[] = $t;
                }
            }
        }
        return $lines;
    }

    /**
     * The key: letters from the ANSWER-KEY grid, worked solutions from
     * the solutions table, both joined by question number — never by
     * position, because a solution row can be missing (DPP-10 has none
     * for question 11) and every answer after it would then be shifted.
     *
     * @return array<int,array>|null keyed 1..n like parseAnswers(), or
     *         null when the file is not in this layout
     */
    private function parseDppAnswers(string $file): ?array
    {
        [$zip, $body] = $this->openBody($file);

        try {
            $gridTables = [];
            $solutionTables = [];
            foreach ($this->childElements($body, 'tbl') as $tbl) {
                if ($this->looksLikeAnswerGrid($tbl)) {
                    $gridTables[] = $tbl;
                } elseif ($this->looksLikeDppSolutions($tbl)) {
                    $solutionTables[] = $tbl;
                }
            }
            if ($gridTables === [] && $solutionTables === []) {
                return null;
            }

            $grid = [];
            foreach ($gridTables as $tbl) {
                $grid += $this->readAnswerGrid($tbl);
            }

            $this->images = new ImageExtractor($zip, $this->stageToken);
            $solutions = [];
            foreach ($solutionTables as $tbl) {
                foreach ($this->childElements($tbl, 'tr') as $tr) {
                    $cells = $this->childElements($tr, 'tc');
                    $number = $this->dppQuestionNumber($cells);
                    if ($number === null || isset($solutions[$number])) {
                        continue;
                    }
                    $lines = [];
                    foreach (array_slice($cells, 1) as $tc) {
                        array_push($lines, ...$this->dppCellLines($tc));
                    }
                    $solutions[$number] = $lines;
                }
            }
        } finally {
            $zip->close();
            $this->images = null;
        }

        $byNumber = [];
        $numbers = array_unique(array_merge(array_keys($grid), array_keys($solutions)));
        sort($numbers);
        foreach ($numbers as $n) {
            $byNumber[$n] = $this->dppAnswer($n, $grid[$n] ?? null, $solutions[$n] ?? []);
        }

        // Keyed the way mergeAnswers() reads it: by the question's place
        // in the paper, using the numbers the paper printed. Without a
        // paper read first, by number.
        $out = [];
        if ($this->dppNumbers !== []) {
            foreach ($this->dppNumbers as $i => $number) {
                if (isset($byNumber[$number])) {
                    $out[$i + 1] = $byNumber[$number];
                }
            }
        } else {
            foreach ($byNumber as $n => $a) {
                $out[$n] = $a;
            }
        }
        return $out;
    }

    /** One answer in the shape parseAnswers() gives. */
    private function dppAnswer(int $number, ?string $gridValue, array $lines): array
    {
        $issues = [];

        // The worked solution opens with its own letter, "(d)", on a line
        // of its own or in front of the first sentence.
        $solLetters = [];
        if ($lines !== []) {
            $first = $this->stripImageMarks(ltrim($this->stripNoteMarks($lines[0])));
            if (preg_match('/^\(\s*([a-d](?:\s*,\s*[a-d])*)\s*\)/ui', $first, $m)) {
                foreach (preg_split('/[^a-dA-D]+/', $m[1], -1, PREG_SPLIT_NO_EMPTY) as $letter) {
                    $n = letter_to_option($letter);
                    if ($n !== null) {
                        $solLetters[] = $n;
                    }
                }
                $rest = ltrim(substr($first, strlen($m[0])), ' .):');
                $lines[0] = $this->keepMarksBefore($lines[0], $rest);
            }
        }
        $solLetters = array_values(array_unique($solLetters));
        sort($solLetters);

        [$options, $numeric] = $gridValue !== null ? $this->dppGridValue($gridValue) : [[], null];

        if ($options === [] && $numeric === null && $gridValue !== null && trim($gridValue) !== '') {
            $issues[] = 'The answer-key table gives "' . trim($gridValue) . '" for question ' . $number
                . ', which is neither a letter nor a number.';
        }
        if ($options === [] && $numeric === null) {
            $options = $solLetters;
        } elseif ($options !== [] && $solLetters !== [] && $options !== $solLetters) {
            $issues[] = 'The answer-key table gives ' . $this->dppLetters($options) . ' for question ' . $number
                . ' but its worked solution starts with ' . $this->dppLetters($solLetters)
                . '. The table was used; check which one is right.';
        }

        $joined = implode("\n", array_filter(array_map('trim', $lines), static fn($l) => $l !== ''));
        [$joined, $tableNotes] = $this->takeNotes($joined);
        [, $images] = $this->takeImages($joined);
        $solution = $this->inlineImages($joined);

        return [
            'options'  => $options,
            'numeric'  => $numeric,
            'solution' => normalize_latex(trim($solution)),
            'image'    => null,
            'notes'    => array_values(array_filter(array_map(
                static fn(array $im): ?string => $im['note'],
                $images
            ))),
            'table_issues' => array_merge($tableNotes, $issues),
            'extra_images' => 0,
        ];
    }

    /** @return array{0:int[],1:?float} the letters, or a number, in a grid cell */
    private function dppGridValue(string $value): array
    {
        $v = trim($value);
        if (preg_match('/^\(?\s*[a-d](?:\s*[,&\/]?\s*[a-d])*\s*\)?$/ui', $v)) {
            $options = [];
            foreach (preg_split('//u', preg_replace('/[^a-dA-D]/', '', $v), -1, PREG_SPLIT_NO_EMPTY) as $letter) {
                $n = letter_to_option($letter);
                if ($n !== null) {
                    $options[] = $n;
                }
            }
            $options = array_values(array_unique($options));
            sort($options);
            return [$options, null];
        }
        if (preg_match('/^-?\d+(?:\.\d+)?$/', $v)) {
            return [[], (float)$v];
        }
        return [[], null];
    }

    private function dppLetters(array $options): string
    {
        return implode(', ', array_map(static fn(int $n): string => '(' . option_letter($n) . ')', $options));
    }

    /** Rows "Q. | 1 | 2 | …" each with an "A. | D | B | …" row below. */
    private function looksLikeAnswerGrid(DOMElement $tbl): bool
    {
        return $this->readAnswerGrid($tbl) !== [];
    }

    /** @return array<int,string> question number => the cell under it */
    private function readAnswerGrid(DOMElement $tbl): array
    {
        $out = [];
        $numbers = null;
        foreach ($this->childElements($tbl, 'tr') as $tr) {
            $cells = array_map(fn(DOMElement $tc): string => $this->cellPlain($tc), $this->childElements($tr, 'tc'));
            if ($cells === []) {
                continue;
            }
            $head = strtolower(rtrim($cells[0], '.: '));
            if (in_array($head, ['q', 'que', 'ques', 'q no', 'q.no', 'question'], true)) {
                $numbers = array_slice($cells, 1);
                continue;
            }
            if ($numbers !== null && in_array($head, ['a', 'ans', 'answer', 'key'], true)) {
                foreach (array_slice($cells, 1) as $k => $value) {
                    if (isset($numbers[$k]) && preg_match('/^\d{1,3}$/', $numbers[$k])) {
                        $out[(int)$numbers[$k]] = $value;
                    }
                }
                $numbers = null;
            }
        }
        return $out;
    }

    /** A solutions table: at least two "N | (x) …" rows. */
    private function looksLikeDppSolutions(DOMElement $tbl): bool
    {
        $rows = 0;
        foreach ($this->childElements($tbl, 'tr') as $tr) {
            $cells = $this->childElements($tr, 'tc');
            if ($this->dppQuestionNumber($cells) !== null
                && preg_match('/^\(\s*[a-d](?:\s*,\s*[a-d])*\s*\)/ui', $this->cellPlain($cells[1]))) {
                $rows++;
            }
        }
        return $rows >= 2;
    }

    /** A cell's words, maths included, with runs of space made one. */
    private function cellPlain(DOMElement $tc): string
    {
        return trim(preg_replace('/\s+/u', ' ', $tc->textContent));
    }

    private function hasPicture(DOMElement $tc): bool
    {
        foreach (['drawing', 'pict', 'object'] as $name) {
            if ($tc->getElementsByTagNameNS(self::W_NS, $name)->length > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The archive and the document body, opened the same way
     * readBlocks() opens them. The caller closes the archive.
     *
     * @return array{0:ZipArchive,1:DOMElement}
     */
    private function openBody(string $file): array
    {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('That file could not be opened as a .docx.');
        }
        $xml = $zip->getFromName('word/document.xml');
        if ($xml === false) {
            $zip->close();
            throw new RuntimeException('No document.xml inside — is this really a Word file?');
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $body = $loaded ? $doc->getElementsByTagNameNS(self::W_NS, 'body')->item(0) : null;
        if (!$body instanceof DOMElement) {
            $zip->close();
            throw new RuntimeException('The document XML is malformed.');
        }
        return [$zip, $body];
    }
}
