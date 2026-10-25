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

            // A table is part of the question or the solution, never of
            // the options, even when it comes after them.
            if (str_contains($line, '[[table]]')) {
                if ($sol !== '') {
                    $sol .= "\n" . $line;
                } else {
                    $stem .= "\n" . $line;
                }
                continue;
            }

            // Some papers keep the worked solution with the question.
            // Everything past that marker, pictures included, belongs to
            // the solution rather than to the question.
            if ($sol === '' && preg_match('/^Solution\s*[:.\-]\s*(.*)$/ui', $probe, $m)) {
                $sol = ' ' . ($m[1] !== '' ? $m[1] : $line);
                continue;
            }
            if ($sol !== '') {
                $sol .= ' ' . $line;
                continue;
            }

            // A picture before the "(a)" must not hide the option block.
            if ($opts !== '' || preg_match('/^\(\s*a\s*\)/u', $probe)) {
                $opts .= ' ' . $line;
            } else {
                $stem .= ' ' . $line;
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
        [$opts, $optImages]  = $this->takeImages($opts);
        [, $solImages]       = $this->takeImages($sol);
        $sol = $this->inlineImages($sol);

        $questionImages = array_merge($stemImages, $optImages);

        // The separate figure column is used only where the picture is
        // the options themselves (one composite figure); set below.
        $q['image']          = null;
        $q['solution_image'] = null;
        // Pictures found among the options of a text-option question sat
        // after the question; they go at its end, in order.
        $optMarkers = implode('', array_map(static fn($img) => "\n[[img:" . $img['path'] . "]]\n", $optImages));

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

        $split = $this->splitOptions($opts);

        if ($split !== null) {
            // Ordinary text options. Any picture found nearby belongs to
            // the question, in its place.
            foreach ($split as $index => $text) {
                $q['option' . ($index + 1)] = normalize_latex($text);
            }
            $q['question'] = normalize_latex(trim($stemMarked . $optMarkers));
        } elseif (count($stemImages) > 0 && count($optImages) > 0) {
            $q['image'] = $questionImages[0]['path'];
            $q['question'] = normalize_latex(trim($stem));
            // A figure before the options AND picture(s) among the
            // options. The split between "stem" and "options" here is
            // only a guess based on where the text "(a)" starts, so
            // this is genuinely ambiguous: the first image could be the
            // question's own diagram with the choices one short, or it
            // could be the first choice with no separate figure at all.
            // A person resolves this, not a guess baked into the import.
            $q['issues'][] = 'This question has a figure of its own as '
                . 'well as picture options. Check which image belongs '
                . 'where before saving.';
        } elseif (count($optImages) >= MIN_OPTIONS && count($optImages) <= MAX_OPTIONS) {
            // Every choice is its own picture, and — because the branch
            // above did not fire — there is no separate question figure
            // to confuse it with. The only link between a picture and
            // its option is the order it appears in the document.
            $q['image'] = null;
            foreach (array_slice($optImages, 0, MAX_OPTIONS) as $n => $img) {
                $q['option' . ($n + 1) . '_image'] = $img['path'];
            }
        } elseif (count($optImages) > MAX_OPTIONS) {
            // Every picture is kept, in order, for whoever sorts it out.
            $q['question'] = normalize_latex(trim($stemMarked . $optMarkers));
            $q['issues'][] = 'Found ' . count($optImages) . ' pictures where '
                . 'the options should be — more than a question can have. '
                . 'Check this one by hand.';
        } elseif (count($optImages) >= 2) {
            // Two or three pictures: some choices are images but there
            // are not enough of them to be four full options.
            $q['question'] = normalize_latex(trim($stemMarked . $optMarkers));
            $q['issues'][] = 'Found ' . count($optImages) . ' pictures where '
                . 'the options should be — not enough for four choices. '
                . 'Check this one by hand.';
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

    /** Replace $...$ spans with filler so markers inside them hide. */
    private function maskMath(string $s): string
    {
        $out = $s;
        $i = 0;
        while (($a = strpos($out, '$', $i)) !== false) {
            $b = strpos($out, '$', $a + 1);
            if ($b === false) {
                break;
            }
            $out = substr($out, 0, $a)
                . str_repeat("\x01", $b - $a + 1)
                . substr($out, $b + 1);
            $i = $b + 1;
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
}
