<?php

/**
 * Questions, key and solutions from one Excel sheet (.xlsx), one row a
 * question, for the bulk import.
 *
 * It returns the array DocxParser + mergeAnswers() would give, so the
 * preview and the commit are the same for both. Nothing is mended: what
 * cannot be read faithfully (a formula, a date Excel made out of 16/13, a
 * drawing the sanitiser had to cut) is flagged on that question.
 *
 * An .xlsx is a zip of XML and needs no library. Only the parts named below
 * are read, each up to MAX_PART; a DTD is refused; nothing outside the file
 * is ever fetched.
 */

declare(strict_types=1);

final class SheetImport
{
    public const MAX_BYTES = 10485760;
    public const MAX_ROWS = 1000;
    /** One unpacked part of the zip. A thousand rows with figures is a few MB. */
    private const MAX_PART = 31457280;
    private const HEADER_WITHIN = 10;
    private const MAX_COLS = 200;

    private const FIGURE_WORD = '(?:image|figure|diagram|fig|img|svg|imagesvg|figuresvg|diagramsvg)';

    private const TYPES = [
        'single' => 'single', 'singlecorrect' => 'single', 'singlechoice' => 'single', 'mcq' => 'single', 'scq' => 'single',
        'multiple' => 'multiple', 'multiplecorrect' => 'multiple', 'multicorrect' => 'multiple', 'msq' => 'multiple', 'oneormorecorrect' => 'multiple',
        'numerical' => 'numerical', 'numeric' => 'numerical', 'integer' => 'numerical', 'integertype' => 'numerical', 'nat' => 'numerical',
    ];

    private const LEVELS = ['easy' => 'easy', 'medium' => 'medium', 'moderate' => 'medium', 'hard' => 'hard', 'difficult' => 'hard'];

    /** About the file as a whole, shown above the preview. @var string[] */
    private array $notes = [];
    private int $found = 0;
    /** A CSV has no sheets and no Excel row numbers of its own. */
    private bool $csv = false;

    public function __construct(private string $stageToken) {}

    /**
     * @param array<int,array{id:int|string,name:string}> $topics the chapter's own topics
     * @return array{questions:array<int,array>,notes:string[]}
     * @throws RuntimeException with a message safe to show
     */
    public function parse(string $file, string $difficulty = 'medium', float $tolerance = 0.01, ?array $topics = []): array
    {
        if (!is_file($file) || filesize($file) === 0) {
            throw new RuntimeException('That file is empty.');
        }
        if (filesize($file) > self::MAX_BYTES) {
            throw new RuntimeException('That file is larger than 10 MB. Split it into smaller files.');
        }
        $head = (string)file_get_contents($file, false, null, 0, 4);
        if ($head === "\xD0\xCF\x11\xE0") {
            throw new RuntimeException('This is an old .xls file or a password-protected one. Save it in Excel as "Excel Workbook (.xlsx)" without a password.');
        }
        // What the file is comes from its content, never its name.
        if (!str_starts_with($head, "PK\x03\x04")) {
            return $this->readCsv($file, $difficulty, $tolerance, $topics);
        }
        if (!class_exists('ZipArchive') || !class_exists('XMLReader')) {
            throw new RuntimeException('This server cannot read Excel files: PHP lacks zip or xmlreader. Save the sheet as "CSV UTF-8" and upload that.');
        }
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('That file could not be opened as an .xlsx file.');
        }
        try {
            if ($zip->locateName('xl/workbook.xml') === false) {
                throw new RuntimeException($zip->locateName('word/document.xml') !== false
                    ? 'This is a Word file. Use "Word: paper and key" for it.'
                    : 'This is not an Excel .xlsx file.');
            }
            return $this->readWorkbook($zip, $difficulty, $tolerance, $topics);
        } finally {
            $zip->close();
        }
    }

    // ---- the workbook ---------------------------------------------------------

    /** @return array<string,int> a topic's name in lower case => its id */
    private static function topicIds(?array $topics): ?array
    {
        if ($topics === null) {
            return null;
        }
        $topicIds = [];
        foreach ($topics as $t) {
            $topicIds[mb_strtolower(Topic::cleanName((string)$t['name']))] = (int)$t['id'];
        }
        return $topicIds;
    }

    // ---- a CSV file -------------------------------------------------------------

    /**
     * The same columns as a sheet, from a CSV. Excel's "CSV UTF-8" keeps every
     * symbol; its plain "CSV" writes the Windows code page and is refused, as
     * √ and ° would arrive garbled. Comma, semicolon or tab between cells:
     * whichever gives the Question and Answer columns.
     */
    private function readCsv(string $file, string $difficulty, float $tolerance, ?array $topics): array
    {
        $this->csv = true;
        $raw = (string)file_get_contents($file);
        if (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
            // Excel's "Unicode Text": UTF-16, cells split by tabs.
            $raw = (string)mb_convert_encoding(substr($raw, 2), 'UTF-8', str_starts_with($raw, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        } elseif (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (str_contains($raw, "\0")) {
            throw new RuntimeException('This is not an Excel .xlsx or a CSV file.');
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            throw new RuntimeException('This CSV is not saved as UTF-8, so symbols such as √ and ° would be garbled. In Excel use Save As, "CSV UTF-8 (Comma delimited)".');
        }
        $topicIds = self::topicIds($topics);
        foreach ([',', ';', "\t"] as $sep) {
            $data = $this->csvRows($raw, $sep);
            if ($data['rows'] === []) {
                break;
            }
            $header = $this->findHeader($data['rows']);
            if ($header === null) {
                continue;
            }
            $questions = [];
            $this->readQuestions('the file', false, $data, $header, $difficulty, $tolerance, $topicIds, $questions);
            if ($questions === []) {
                throw new RuntimeException('The file has its column names but no questions under them.');
            }
            return ['questions' => $questions, 'notes' => array_values(array_unique($this->notes))];
        }
        throw new RuntimeException('No Question and Answer columns were found. The first row must name the columns: Question, Option (a) to Option (d), Correct Option, Solution. The format is on this page under "The format for the AI".');
    }

    /** The CSV's records as a sheet's rows: record number => column => cell. */
    private function csvRows(string $raw, string $sep): array
    {
        $h = fopen('php://temp', 'w+b');
        fwrite($h, $raw);
        rewind($h);
        $rows = [];
        $rowNo = 0;
        try {
            // No escape character: a backslash is LaTeX, never an escape.
            while (($record = fgetcsv($h, 0, $sep, '"', '')) !== false) {
                $rowNo++;
                $cells = [];
                foreach ($record as $i => $text) {
                    if ($i >= self::MAX_COLS) {
                        break;
                    }
                    $text = str_replace(["\r\n", "\r"], "\n", (string)$text);
                    if (trim($text) !== '') {
                        $cells[$i + 1] = ['text' => $text, 'problems' => self::csvProblems(trim($text))];
                    }
                }
                if (!$cells) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS * 2) {
                    throw new RuntimeException('That file is too long. One file may hold ' . self::MAX_ROWS . ' questions; split it.');
                }
                $rows[$rowNo] = $cells;
            }
        } finally {
            fclose($h);
        }
        return ['rows' => $rows, 'hidden' => [], 'merged' => [], 'pictures' => []];
    }

    /**
     * What Excel did to a value before writing the CSV, as far as the text
     * shows it: 1/2 saved as a date, a long number as 1.02E+15.
     *
     * @return string[]
     */
    private static function csvProblems(string $s): array
    {
        $month = '(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*';
        if (preg_match('/^\d{1,2}[-\/ .]' . $month . '(?:[-\/ .]\d{2,4})?$/i', $s) || preg_match('/^' . $month . '[-\/ .]\d{1,4}$/i', $s)
            || preg_match('/^\d{1,2}[\/.-]\d{1,2}[\/.-]\d{4}$/', $s)) {
            return ['looks like a date Excel made (1/2 and 1-2 become dates); type it again as text'];
        }
        if (preg_match('/^-?\d+(?:\.\d+)?E[+-]\d+$/i', $s)) {
            return ["is in Excel's short form ($s); type the number in full"];
        }
        return [];
    }

    private function readWorkbook(ZipArchive $zip, string $difficulty, float $tolerance, ?array $topics): array
    {
        $topicIds = self::topicIds($topics);
        $rels = $this->relationships($zip, 'xl/workbook.xml');
        $shared = $styles = null;
        foreach ($rels as $r) {
            if ($r['type'] === 'sharedStrings') $shared = $r['path'];
            if ($r['type'] === 'styles') $styles = $r['path'];
        }
        $strings = $shared !== null ? $this->sharedStrings($this->part($zip, $shared)) : [];
        $formats = $styles !== null ? $this->numberFormats($this->part($zip, $styles)) : [];

        $sheets = [];
        $this->each($this->part($zip, 'xl/workbook.xml'), ['sheet'], static function (DOMElement $el) use (&$sheets, $rels): void {
            $id = '';
            foreach ($el->attributes as $a) {
                if ($a->localName === 'id') $id = $a->value;
            }
            if (isset($rels[$id]) && $rels[$id]['type'] === 'worksheet') {
                $sheets[] = ['name' => $el->getAttribute('name'), 'path' => $rels[$id]['path'],
                    'hidden' => in_array($el->getAttribute('state'), ['hidden', 'veryHidden'], true)];
            }
        });

        $questions = [];
        $read = 0;
        foreach ($sheets as $sheet) {
            if ($sheet['hidden']) {
                $this->notes[] = 'The hidden sheet "' . $sheet['name'] . '" was not read.';
                continue;
            }
            $data = $this->readSheet($zip, $sheet['path'], $strings, $formats);
            if ($data['rows'] === []) {
                continue;
            }
            $header = $this->findHeader($data['rows']);
            if ($header === null) {
                $this->notes[] = 'The sheet "' . $sheet['name'] . '" was not read: no Question and Answer (or Correct Option) columns in its first rows.';
                continue;
            }
            $read++;
            $this->readQuestions($sheet['name'], count($sheets) > 1, $data, $header, $difficulty, $tolerance, $topicIds, $questions);
        }
        if ($read === 0) {
            throw new RuntimeException('No Question and Answer columns were found. The first row must name the columns: Question, Option (a) to Option (d), Correct Option, Solution. The format is on this page under "The format for the AI".');
        }
        if ($questions === []) {
            throw new RuntimeException('The sheet has its column names but no questions under them.');
        }
        return ['questions' => $questions, 'notes' => array_values(array_unique($this->notes))];
    }

    /**
     * The sheet's filled cells, row by row.
     *
     * @return array{rows:array<int,array<int,array{text:string,problems:string[]}>>,hidden:array<int,bool>,merged:array<int,array{0:int,1:int,2:int,3:int}>,pictures:array<int,array{0:int,1:int}>}
     */
    private function readSheet(ZipArchive $zip, string $path, array $strings, array $formats): array
    {
        $rows = $hidden = $merged = [];
        $rowNo = 0;
        $this->each($this->part($zip, $path), ['row', 'mergeCell'], function (DOMElement $el) use (&$rows, &$hidden, &$merged, &$rowNo, $strings, $formats): void {
            if ($el->localName === 'mergeCell') {
                [$from, $to] = array_pad(explode(':', $el->getAttribute('ref')), 2, '');
                if (($a = self::cellAt($from)) && ($b = self::cellAt($to))) {
                    $merged[] = [$a[0], $b[0], $a[1], $b[1]];
                }
                return;
            }
            $rowNo = (int)$el->getAttribute('r') ?: $rowNo + 1;
            $cells = [];
            $col = 0;
            foreach (self::children($el, 'c') as $c) {
                $at = self::cellAt($c->getAttribute('r'));
                $col = $at ? $at[1] : $col + 1;
                if ($col > self::MAX_COLS) {
                    break;
                }
                $cell = $this->cell($c, $strings, $formats);
                if (trim($cell['text']) !== '' || $cell['problems']) {
                    $cells[$col] = $cell;
                }
            }
            if (!$cells) {
                return;
            }
            if (count($rows) >= self::MAX_ROWS * 2) {
                throw new RuntimeException('That sheet is too long. One file may hold ' . self::MAX_ROWS . ' questions; split it.');
            }
            $rows[$rowNo] = $cells;
            if (in_array($el->getAttribute('hidden'), ['1', 'true'], true)) {
                $hidden[$rowNo] = true;
            }
        });

        // Pictures and shapes float over the cells; all we can know is where they sit.
        $pictures = [];
        foreach ($this->relationships($zip, $path) as $r) {
            if ($r['type'] !== 'drawing') {
                continue;
            }
            $this->each($this->part($zip, $r['path']), ['from'], static function (DOMElement $el) use (&$pictures): void {
                $row = self::children($el, 'row');
                $col = self::children($el, 'col');
                if ($row && $col) {
                    $pictures[] = [(int)$row[0]->textContent + 1, (int)$col[0]->textContent + 1];
                }
            });
        }
        return ['rows' => $rows, 'hidden' => $hidden, 'merged' => $merged, 'pictures' => $pictures];
    }

    /** @return array{text:string,problems:string[]} */
    private function cell(DOMElement $c, array $strings, array $formats): array
    {
        $v = self::children($c, 'v');
        $raw = $v ? $v[0]->textContent : '';
        $problems = [];
        $text = '';
        switch ($c->getAttribute('t') ?: 'n') {
            case 's':
                [$text, $problems] = $strings[(int)$raw] ?? ['', ['has text that is missing from the file']];
                break;
            case 'inlineStr':
                $is = self::children($c, 'is');
                [$text, $problems] = $is ? $this->stringItem($is[0]) : ['', []];
                break;
            case 'str':
                $text = self::unescape($raw);
                break;
            case 'b':
                if ($raw !== '') {
                    $text = $raw === '1' ? 'TRUE' : 'FALSE';
                    $problems[] = 'holds TRUE or FALSE, not text';
                }
                break;
            case 'e':
                $problems[] = 'shows an Excel error (' . mb_substr($raw, 0, 20) . ')';
                break;
            case 'd':
                $problems[] = 'holds a date; type it again as text';
                break;
            default:
                if ($raw === '') {
                    break;
                }
                $kind = $formats[(int)$c->getAttribute('s')] ?? null;
                if ($kind === 'date') {
                    $problems[] = 'was turned into a date by Excel (16/13 and 1-2 become dates); type it again as text';
                    break;
                }
                $text = self::number($raw);
                if ($kind === 'changed') {
                    $problems[] = "holds $text but Excel shows it differently (a per cent, a fraction or a unit); type it as text";
                }
        }
        if (self::children($c, 'f')) {
            array_unshift($problems, 'is a formula, so only its last saved value was read; check it');
        }
        return ['text' => str_replace(["\r\n", "\r"], "\n", $text), 'problems' => $problems];
    }

    /** A number as it was typed: 0.30000000000000004 was 0.3. */
    private static function number(string $raw): string
    {
        if (preg_match('/^-?\d{1,18}$/', $raw) || !is_numeric($raw)) {
            return $raw;
        }
        $s = sprintf('%.15g', (float)$raw);
        return preg_replace('/\.0+(?=e)/i', '', $s) ?? $s;
    }

    /** A shared or inline string. @return array{0:string,1:string[]} */
    private function stringItem(DOMElement $item): array
    {
        $text = '';
        $problems = [];
        foreach ($item->childNodes as $n) {
            if (!$n instanceof DOMElement) {
                continue;
            }
            if ($n->localName === 't') {
                $text .= $n->textContent;
            } elseif ($n->localName === 'r') {
                $part = '';
                foreach (self::children($n, 't') as $t) {
                    $part .= $t->textContent;
                }
                foreach (self::children($n, 'rPr') as $pr) {
                    foreach (self::children($pr, 'vertAlign') as $va) {
                        if (trim($part) !== '' && in_array($va->getAttribute('val'), ['superscript', 'subscript'], true)) {
                            $problems[] = 'has "' . mb_substr($part, 0, 20) . '" raised or lowered by Excel formatting, which is lost; write it as $x^{2}$ or $x_{1}$';
                        }
                    }
                }
                $text .= $part;
            }
        }
        return [self::unescape($text), $problems];
    }

    /** Excel writes characters XML dislikes as _x000D_. Control characters go. */
    private static function unescape(string $s): string
    {
        $s = preg_replace_callback('/_x([0-9A-Fa-f]{4})_/', static function (array $m): string {
            $n = hexdec($m[1]);
            return $n >= 0xD800 && $n <= 0xDFFF ? '' : (string)mb_chr($n, 'UTF-8');
        }, $s) ?? $s;
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? $s;
    }

    /** @return array<int,array{0:string,1:string[]}> */
    private function sharedStrings(string $xml): array
    {
        $out = [];
        $this->each($xml, ['si'], function (DOMElement $el) use (&$out): void {
            $out[] = $this->stringItem($el);
        });
        return $out;
    }

    /** Cell style => 'date', 'changed' (shown unlike its value) or null. @return array<int,?string> */
    private function numberFormats(string $xml): array
    {
        $codes = [];
        $ids = [];
        $this->each($xml, ['numFmts', 'cellXfs'], static function (DOMElement $el) use (&$codes, &$ids): void {
            if ($el->localName === 'numFmts') {
                foreach (self::children($el, 'numFmt') as $f) {
                    $codes[(int)$f->getAttribute('numFmtId')] = $f->getAttribute('formatCode');
                }
            } else {
                foreach (self::children($el, 'xf') as $x) {
                    $ids[] = (int)$x->getAttribute('numFmtId');
                }
            }
        });
        return array_map(static function (int $id) use ($codes): ?string {
            if (isset($codes[$id])) {
                // Only the first section (positive numbers) says what is shown.
                $code = explode(';', $codes[$id])[0];
                $bare = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\.|[_*]./', '', $code);
                if (preg_match('/[dmyhs]/i', str_ireplace('general', '', $bare))) {
                    return 'date';
                }
                return preg_match('/%|\/|"[^"]*[^\s"][^"]*"|\\\\[A-Za-z°%]/u', $code) ? 'changed' : null;
            }
            if (($id >= 14 && $id <= 22) || ($id >= 27 && $id <= 36) || ($id >= 45 && $id <= 47) || ($id >= 50 && $id <= 58)) {
                return 'date';
            }
            return in_array($id, [9, 10, 12, 13], true) ? 'changed' : null;
        }, $ids);
    }

    // ---- the columns ----------------------------------------------------------

    /** @return array{row:int,cols:array<int,string>,names:array<int,string>,unknown:array<int,string>}|null */
    private function findHeader(array $rows): ?array
    {
        foreach (array_slice($rows, 0, self::HEADER_WITHIN, true) as $rowNo => $cells) {
            $cols = $names = $unknown = [];
            foreach ($cells as $col => $cell) {
                $name = trim(preg_replace('/\s+/u', ' ', $cell['text']));
                if ($name === '') {
                    continue;
                }
                $names[$col] = $name;
                $role = self::role($name);
                $role === null ? $unknown[$col] = $name : $cols[$col] = $role;
            }
            if (!in_array('question', $cols, true) || !in_array('answer', $cols, true)) {
                continue;
            }
            foreach (array_count_values($cols) as $role => $n) {
                if ($n > 1 && $role !== 'no') {
                    $both = array_map(static fn(int $c): string => '"' . $names[$c] . '"', array_keys($cols, $role, true));
                    throw new RuntimeException('The columns ' . implode(' and ', $both) . ' mean the same thing. Keep one of them.');
                }
            }
            return ['row' => $rowNo, 'cols' => $cols, 'names' => $names, 'unknown' => $unknown];
        }
        return null;
    }

    /** What a column is, from its name. */
    private static function role(string $name): ?string
    {
        $s = preg_replace('/[^a-z0-9]/', '', strtolower($name));
        $fig = self::FIGURE_WORD;
        if (preg_match('/^(?:questiontype|qtype|type)$/', $s)) return 'type';
        if (preg_match('/^(?:difficulty|difficultylevel|level)$/', $s)) return 'difficulty';
        if (preg_match('/^(?:topic|topicname)$/', $s)) return 'topic';
        if (preg_match('/^(?:tolerance|numericaltolerance)$/', $s)) return 'tolerance';
        if (preg_match('/^(?:sno|srno|slno|sn|serialno|serialnumber|no|number|qno|questionno|questionnumber|qnumber|id)$/', $s)) return 'no';
        if (preg_match('/^(?:questions?|questiontext|questionstatement|questionlatex|problem|problemstatement)$/', $s)) return 'question';
        if (preg_match("/^(?:(?:question|q)$fig|(?:image|figure|diagram)(?:svg)?)$/", $s)) return 'image';
        if (preg_match("/^(?:solution|explanation)(?:text)?$fig$/", $s)) return 'solution_image';
        if (preg_match('/^(?:(?:detailed)?solutions?|solutiontext|solutionlatex|explanation|solutionexplanation)$/', $s)) return 'solution';
        if (preg_match('/^(?:correct(?:options?|answers?|choice)?|rightanswer|answers?|answerkey|ans|key)(?:abcd|abcdef|ad|af|letter)?$/', $s)) return 'answer';
        if (preg_match("/^(?:option|opt|choice)([a-f1-6])($fig)?$/", $s, $m) || preg_match('/^([a-f])$/', $s, $m)) {
            $n = ctype_digit($m[1]) ? (int)$m[1] : (int)letter_to_option($m[1]);
            return 'option' . $n . (empty($m[2]) ? '' : '_image');
        }
        return null;
    }

    // ---- the questions --------------------------------------------------------

    private function readQuestions(string $sheet, bool $nameSheet, array $data, array $header, string $difficulty, float $tolerance, ?array $topicIds, array &$questions): void
    {
        $colOf = array_flip($header['cols']);
        $unread = $header['unknown'];
        foreach ($data['rows'] as $rowNo => $cells) {
            if ($rowNo <= $header['row']) {
                continue;
            }
            $get = static fn(string $role): array => isset($colOf[$role], $cells[$colOf[$role]])
                ? $cells[$colOf[$role]] : ['text' => '', 'problems' => []];

            foreach ($cells as $col => $cell) {
                if (!isset($header['cols'][$col]) && !isset($unread[$col])) {
                    $unread[$col] = 'column ' . self::colName($col) . ' (no name)';
                }
            }
            if (self::role($get('question')['text']) === 'question' && self::role($get('answer')['text']) === 'answer') {
                continue; // the column names, repeated further down
            }
            $content = array_filter($header['cols'], static fn(string $r): bool => !in_array($r, ['no', 'type', 'difficulty', 'topic', 'tolerance'], true));
            if (!array_intersect_key($cells, $content)) {
                continue;
            }
            if (++$this->found > self::MAX_ROWS) {
                throw new RuntimeException('One file may hold ' . self::MAX_ROWS . ' questions. Split this one.');
            }
            $q = $this->question($get, $header, $cells, $difficulty, $tolerance, $topicIds);
            $q['position'] = count($questions) + 1;
            $sno = trim($get('no')['text']);
            $q['sheet_ref'] = ($nameSheet ? "$sheet, " : '') . ($this->csv ? 'Row' : 'Excel row') . " $rowNo" . ($sno !== '' ? ', S.No ' . mb_substr($sno, 0, 20) : '');
            $this->placeProblems($q, $rowNo, $data, $header['cols']);
            $q['issues'] = array_values(array_unique($q['issues']));
            $q['notes'] = array_values(array_unique($q['notes']));
            $questions[] = $q;
        }
        if ($unread) {
            $this->notes[] = 'Not read in ' . ($this->csv ? $sheet : '"' . $sheet . '"') . ', because the column name is not one this page knows: '
                . implode(', ', array_map(static fn($n): string => mb_substr((string)$n, 0, 40), $unread)) . '.';
        }
    }

    private function question(callable $get, array $header, array $cells, string $difficulty, float $tolerance, ?array $topicIds): array
    {
        $q = [
            'position' => 0, 'difficulty' => $difficulty, 'question' => '',
            'option1' => '', 'option2' => '', 'option3' => '', 'option4' => '', 'option5' => '', 'option6' => '',
            'option1_image' => null, 'option2_image' => null, 'option3_image' => null,
            'option4_image' => null, 'option5_image' => null, 'option6_image' => null,
            'question_type' => 'single', 'correct_options' => '',
            'numerical_answer' => null, 'numerical_tolerance' => $tolerance,
            'solution' => '', 'image' => null, 'solution_image' => null,
            'options_in_figure' => false, 'figure_missing' => [],
            'issues' => [], 'notes' => [],
        ];
        foreach ($header['cols'] as $col => $role) {
            if ($role === 'no') continue;
            foreach ($cells[$col]['problems'] ?? [] as $p) {
                $q['issues'][] = 'The ' . $header['names'][$col] . " cell $p.";
            }
        }

        $typed = [];
        $q['question'] = $this->text($get('question')['text'], 'Question', $q, $typed);
        $q['solution'] = $this->text($get('solution')['text'], 'Solution', $q, $typed);
        if ($q['question'] === '') {
            $q['issues'][] = 'The Question cell is empty.';
        }
        $this->figure($get('image')['text'], 'image', 'Question figure', $q);
        $this->figure($get('solution_image')['text'], 'solution_image', 'Solution figure', $q);

        $opts = [];
        $onlyBlanks = true;
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            $opts[$i] = trim($get("option$i")['text']);
            $onlyBlanks = $onlyBlanks && self::isBlank($opts[$i]);
        }
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            $label = 'Option (' . option_letter($i) . ')';
            // "N/A" in every option is how a numerical question arrives.
            $q["option$i"] = $onlyBlanks ? '' : $this->text($opts[$i], $label, $q, $typed);
            $this->figure($get("option{$i}_image")['text'], "option{$i}_image", "$label figure", $q);
        }
        if ($typed) {
            $q['notes'][] = implode(', ', array_unique($typed)) . ': an _ or ^ shows as typed. For a lowered or raised letter write $r_{P}$ or $x^{2}$.';
        }

        $this->answer($q, $get('type')['text'], $get('answer')['text']);

        $t = trim($get('tolerance')['text']);
        if ($t !== '') {
            if (is_numeric($t) && (float)$t >= 0) {
                $q['numerical_tolerance'] = (float)$t;
            } elseif ($q['question_type'] === 'numerical') {
                $q['issues'][] = "The Tolerance \"$t\" is not a positive number.";
            }
        }
        $level = strtolower(trim($get('difficulty')['text']));
        if ($level !== '') {
            if (isset(self::LEVELS[$level])) {
                $q['difficulty'] = self::LEVELS[$level];
            } else {
                $q['issues'][] = 'The level "' . mb_substr($level, 0, 30) . '" is not easy, medium or hard.';
            }
        }
        $topic = Topic::cleanName($get('topic')['text']);
        // As written, for a reader with no chapter of its own (an uploaded
        // mock paper, lib/MockPaper.php), which matches it to a chapter.
        $q['topic_name'] = $topic;
        if ($topic !== '' && $topicIds !== null) {
            if (isset($topicIds[mb_strtolower($topic)])) {
                $q['topic_id'] = $topicIds[mb_strtolower($topic)];
            } else {
                $q['notes'][] = "The topic \"$topic\" is not one of this chapter's, so none is set.";
            }
        }

        $anyOptionFigure = false;
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            $anyOptionFigure = $anyOptionFigure || $q["option{$i}_image"] !== null;
        }
        if ($q['image'] === null && !$anyOptionFigure && !in_array('image', $q['figure_missing'], true)
            && preg_match('/\b(?:shown|given|drawn|depicted) (?:below )?in (?:the |this )?(?:adjoining |adjacent |following |given )?(?:figure|fig\b|diagram)|\b(?:figure|diagram) (?:shows|shown|below)\b|\badjoining (?:figure|diagram|graph)\b/i', $q['question'])) {
            $q['issues'][] = 'Question figure: the text refers to a figure and the sheet has none.';
            $q['figure_missing'][] = 'image';
        }
        return $q;
    }

    /** One text cell, normalised as a save would, with whatever is wrong in it noted. */
    private function text(string $raw, string $label, array &$q, array &$typed): string
    {
        $s = trim($raw);
        // A marker names a file of the bank; a sheet has no business naming one.
        if (str_contains($s, '[[img:')) {
            $q['issues'][] = "$label: a picture marker in the sheet was taken out. Attach the picture here.";
            $s = preg_replace(RichText::IMG_RE, '', $s) ?? '';
            while (str_contains($s, '[[img:')) {
                $s = str_replace('[[img:', '', $s);
            }
        }
        $s = normalize_latex($s);
        if ($s === '') {
            return '';
        }
        if (stripos($s, '<svg') !== false) {
            $q['issues'][] = "$label: SVG code is in a text column. Put it in that part's image column.";
        }
        $noTables = preg_replace(RichText::TABLE_RE, '', $s) ?? $s;
        if (preg_match('/<\/?(?:sup|sub|br|b|i|u|p|div|span|strong|em)\s*\/?>/i', $noTables, $m)) {
            $q['issues'][] = "$label: {$m[0]} would show as typed, HTML is not read.";
        }
        foreach (AiFixer::latexProblems($s) as $p) {
            $q['issues'][] = "$label: $p";
        }
        $outside = AiFixer::mathParts($s)['outside'];
        if (preg_match('/\\\\[A-Za-z]{2,}/', $outside, $m)) {
            $q['issues'][] = "$label: {$m[0]} is outside \$ … \$, so it would show as typed.";
        } elseif (preg_match('/\\\\n(?![A-Za-z])/', $outside)) {
            $q['issues'][] = "$label: a \\n was typed where a new line was meant.";
        }
        // "a/3√2" is a/(3√2) to the writer and (a/3)√2 to whoever reads left to right.
        if (preg_match('/\/\s*(\d+(?:\.\d+)?)\s*(√\s*(?:\d+|\([^)]*\))?|π|\\\\sqrt\s*(?:\{[^{}]*\})?|\\\\pi(?![A-Za-z]))/u', $s, $m)) {
            $below = $m[1] . trim($m[2]);
            $q['issues'][] = "$label: \"/$below\" can be read two ways. If all of $below is below the line, write /($below).";
        }
        if (preg_match('/(?<=[\p{L}\p{N})])[_^](?=[\p{L}\p{N}{(+\-])/u', $outside)) {
            $typed[] = $label;
        }
        return $s;
    }

    /** SVG code in a cell: cleaned, staged, and flagged when cleaning cost it anything. */
    private function figure(string $raw, string $field, string $label, array &$q): void
    {
        $svg = trim($raw, " \t\n\r\0\x0B\u{FEFF}");
        if (self::isBlank($svg)) {
            return;
        }
        $fail = static function (string $why) use (&$q, $field, $label): void {
            $q['issues'][] = "$label: $why Attach a picture here instead.";
            if ($field !== 'solution_image') {
                $q['figure_missing'][] = $field;
            }
        };
        if (!preg_match('/^(?:<\?xml[^>]*>\s*)?<svg[\s>]/i', $svg)) {
            $fail('the cell must hold SVG code; a file name, a link or a description cannot be used.');
            return;
        }
        if (strlen($svg) > SvgSanitizer::MAX_BYTES) {
            $fail('the SVG is larger than 20 KB.');
            return;
        }
        $clean = SvgSanitizer::clean($svg);
        if ($clean === null) {
            $fail('the SVG is broken or unsafe, so it was not used.');
            return;
        }
        if (!preg_match('/<(?:path|line|polyline|polygon|rect|circle|ellipse|text)[\s>\/]/i', $clean)) {
            $fail('nothing is drawn in this SVG.');
            return;
        }
        $tags = static function (string $x): array {
            preg_match_all('/<([A-Za-z][\w:.-]*)/', $x, $m);
            return array_diff_key(array_count_values($m[1]), ['tspan' => 0, 'title' => 0]);
        };
        $after = $tags($clean);
        $cut = [];
        foreach ($tags($svg) as $tag => $n) {
            if (($after[$tag] ?? 0) < $n) $cut[] = $tag;
        }
        if (preg_match_all('/\s(style|class|href|xlink:href)\s*=/i', $svg, $m)) {
            $cut = array_merge($cut, $m[1]);
        }
        $path = ImageExtractor::stageSvg($this->stageToken, $clean);
        if ($path === null) {
            $fail('it could not be stored on the server.');
            return;
        }
        $q[$field] = $path;
        if ($cut) {
            $q['issues'][] = "$label: parts of the SVG were taken out for safety (" . implode(', ', array_unique($cut)) . '). Look at the drawing.';
        }
    }

    /** Type and key from the Type and Answer cells. */
    private function answer(array &$q, string $typeCell, string $answerCell): void
    {
        $said = null;
        if (trim($typeCell) !== '') {
            $said = self::TYPES[preg_replace('/[^a-z]/', '', strtolower($typeCell))] ?? null;
            if ($said === null) {
                $q['issues'][] = 'The type "' . mb_substr(trim($typeCell), 0, 30) . '" is not single, multiple or numerical.';
            }
        }
        $answer = trim(normalize_latex($answerCell));
        $letters = self::letters($answer);
        $numeric = preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:e[+-]?\d{1,2})?$/i', $answer) === 1;

        $filled = [];
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            if ($q["option$i"] !== '' || $q["option{$i}_image"] !== null || in_array("option{$i}_image", $q['figure_missing'], true)) {
                $filled[] = $i;
            }
        }

        if (!$filled) {
            if ($numeric && ($said === null || $said === 'numerical')) {
                $q['question_type'] = 'numerical';
                // The column is DECIMAL(18,6): more would be rounded without a word.
                if (abs((float)$answer) >= 1e12 || abs(round((float)$answer, 6) - (float)$answer) > 1e-12) {
                    $q['issues'][] = "The answer $answer cannot be stored exactly: six decimal places and twelve digits at most.";
                }
                $q['numerical_answer'] = sprintf('%.15g', (float)$answer);
                return;
            }
            if ($said === 'numerical') {
                $q['question_type'] = 'numerical';
                $q['issues'][] = $answer === ''
                    ? 'No answer found in the Answer column.'
                    : 'The answer key entry here is neither a letter nor a number.';
                return;
            }
            if ($letters && max($letters) <= 4 && $q['image'] !== null) {
                $q['options_in_figure'] = true;
                for ($i = 1; $i <= 4; $i++) {
                    $q["option$i"] = '(' . option_letter($i) . ')';
                }
                $filled = [1, 2, 3, 4];
                $q['notes'][] = 'The option cells are empty, so the choices are taken to be inside the question figure.';
            }
        }

        $q['question_type'] = count($letters) > 1 || $said === 'multiple' ? 'multiple' : 'single';
        if ($said === 'numerical' && $filled) {
            $q['issues'][] = 'The type says numerical but options are given.';
        }
        if (count($filled) < MIN_OPTIONS) {
            $q['issues'][] = 'Could not read four options: fill the Option (a) to Option (d) cells, or type them below.';
        } elseif ($filled !== range(1, count($filled))) {
            $q['issues'][] = 'An option in the middle is empty. Options run in order with no gaps.';
        }
        $seen = [];
        foreach ($filled as $i) {
            $o = preg_replace('/\s+/u', '', $q["option$i"]);
            if ($o === '' || $q["option{$i}_image"] !== null) continue;
            if (isset($seen[$o])) {
                $q['issues'][] = 'Options (' . option_letter($seen[$o]) . ') and (' . option_letter($i) . ') are the same.';
            }
            $seen[$o] = $i;
        }

        if ($letters) {
            if ($said === 'single' && count($letters) > 1) {
                $q['issues'][] = 'The type says single but the key gives more than one letter.';
            }
            $there = array_values(array_intersect($letters, $filled));
            if ($filled && $there !== $letters) {
                $q['issues'][] = 'The answer key entry here is neither a letter nor a number of an option this question has: "' . mb_substr($answer, 0, 30) . '".';
                return;
            }
            $q['correct_options'] = implode(',', $letters);
        } elseif ($answer === '') {
            $q['issues'][] = 'No answer found in the Answer column.';
        } elseif ($numeric) {
            // "2" may be option 2 or the value 2. A person decides.
            $q['issues'][] = "The key gives a number ($answer) but this question has options. Tick the right option below, and use letters in the sheet.";
        } else {
            $q['issues'][] = 'The answer key entry here is neither a letter nor a number: "' . mb_substr($answer, 0, 30) . '".';
        }
    }

    /** "(b)", "B", "a, c", "(A) and (D)", "Option c". @return int[] */
    private static function letters(string $answer): array
    {
        $s = strtolower($answer);
        $s = preg_replace('/\b(?:options?|and)\b|&|\./', ' ', $s);
        $s = str_replace(['(', ')', '[', ']', '{', '}'], ' ', $s);
        $out = [];
        foreach (preg_split('/[\s,;\/]+/', $s, -1, PREG_SPLIT_NO_EMPTY) as $t) {
            if (strlen($t) !== 1 || ($n = letter_to_option($t)) === null) {
                return [];
            }
            $out[] = $n;
        }
        sort($out);
        return array_values(array_unique($out));
    }

    /** Merged cells, hidden rows and floating pictures, pinned to their question. */
    private function placeProblems(array &$q, int $rowNo, array $data, array $cols): void
    {
        if (!empty($data['hidden'][$rowNo])) {
            $q['notes'][] = 'This row is hidden in Excel; it was read all the same.';
        }
        foreach ($data['merged'] as [$r1, $r2, $c1, $c2]) {
            if ($rowNo < $r1 || $rowNo > $r2) continue;
            foreach ($cols as $col => $role) {
                if ($role !== 'no' && $col >= $c1 && $col <= $c2) {
                    $q['issues'][] = 'Merged cells on this row: only the first holds the text. Check every box below.';
                    break;
                }
            }
        }
        foreach ($data['pictures'] as [$r, $c]) {
            if ($r !== $rowNo) continue;
            $role = $cols[$c] ?? '';
            $label = str_starts_with($role, 'solution') ? 'Solution figure' : 'Question figure';
            $q['issues'][] = "$label: a picture or shape placed on this row in Excel cannot be read. Attach it here.";
            if ($label === 'Question figure') {
                $q['figure_missing'][] = preg_match('/^option[1-6]/', $role) ? substr($role, 0, 7) . '_image' : 'image';
            }
        }
    }

    private static function isBlank(string $s): bool
    {
        return preg_match('/^(?:-+|—|–|nil|none|null|n\/?a|no (?:image|figure))?$/iu', trim($s)) === 1;
    }

    // ---- zip and xml ----------------------------------------------------------

    private function part(ZipArchive $zip, string $name): string
    {
        $data = $zip->getFromName($name, self::MAX_PART + 1);
        if ($data === false) {
            throw new RuntimeException('A part of that Excel file is missing. Open it in Excel and save it again.');
        }
        if (strlen($data) > self::MAX_PART) {
            throw new RuntimeException('That Excel file is too large once unpacked. Split it into smaller files.');
        }
        // The zip's own stated size is not trusted, and no sheet needs a DTD
        // (entity tricks). A NUL byte means UTF-16, where the check would miss it.
        if (preg_match('/<!DOCTYPE|<!ENTITY|\x00/i', $data)) {
            throw new RuntimeException('That Excel file holds XML this page will not read. Save it again from Excel.');
        }
        return $data;
    }

    /** @return array<string,array{type:string,path:string}> */
    private function relationships(ZipArchive $zip, string $of): array
    {
        $dir = substr($of, 0, (int)strrpos($of, '/'));
        $rels = $dir . '/_rels/' . basename($of) . '.rels';
        if ($zip->locateName($rels) === false) {
            return [];
        }
        $out = [];
        $this->each($this->part($zip, $rels), ['Relationship'], static function (DOMElement $el) use (&$out, $dir): void {
            if ($el->getAttribute('TargetMode') === 'External') {
                return;
            }
            $target = $el->getAttribute('Target');
            $parts = [];
            foreach (explode('/', str_starts_with($target, '/') ? $target : "$dir/$target") as $p) {
                if ($p === '..') array_pop($parts);
                elseif ($p !== '' && $p !== '.') $parts[] = $p;
            }
            $type = $el->getAttribute('Type');
            $out[$el->getAttribute('Id')] = ['type' => substr($type, (int)strrpos($type, '/') + 1), 'path' => implode('/', $parts)];
        });
        return $out;
    }

    /** Each element of these names, one at a time, so a big sheet is never all in memory as a tree. */
    private function each(string $xml, array $names, callable $fn): void
    {
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $r = new XMLReader();
        try {
            if ($xml === '' || !$r->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new RuntimeException('That Excel file is damaged. Save it again from Excel.');
            }
            $more = @$r->read();
            while ($more) {
                if ($r->nodeType === XMLReader::ELEMENT && in_array($r->localName, $names, true)) {
                    // @: expand() warns about damage besides returning false.
                    $el = @$r->expand(new DOMDocument());
                    if (!$el instanceof DOMElement) {
                        throw new RuntimeException('That Excel file is damaged. Save it again from Excel.');
                    }
                    $fn($el);
                    $more = @$r->next();
                } else {
                    $more = @$r->read();
                }
            }
            foreach (libxml_get_errors() as $err) {
                if ($err->level >= LIBXML_ERR_ERROR) {
                    throw new RuntimeException('That Excel file is damaged. Save it again from Excel.');
                }
            }
        } finally {
            $r->close();
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    /** @return DOMElement[] */
    private static function children(DOMElement $el, string $name): array
    {
        $out = [];
        foreach ($el->childNodes as $n) {
            if ($n instanceof DOMElement && $n->localName === $name) $out[] = $n;
        }
        return $out;
    }

    /** "AB12" => [12, 28]. @return array{0:int,1:int}|null */
    private static function cellAt(string $ref): ?array
    {
        if (!preg_match('/^([A-Z]{1,3})(\d{1,7})$/', $ref, $m)) {
            return null;
        }
        $col = 0;
        foreach (str_split($m[1]) as $ch) {
            $col = $col * 26 + ord($ch) - 64;
        }
        return [(int)$m[2], $col];
    }

    private static function colName(int $col): string
    {
        $s = '';
        while ($col > 0) {
            $s = chr(65 + ($col - 1) % 26) . $s;
            $col = intdiv($col - 1, 26);
        }
        return $s;
    }
}
