<?php

/**
 * Question and solution text with pictures and tables in their place.
 *
 * The text columns stay plain text. Two kinds of block live inside them,
 * each on lines of their own:
 *
 *     [[img:uploads/solutions/20261025_ab12cd34ef56.png]]
 *     [[img:uploads/solutions/20261025_ab12cd34ef56.png|w=60]]
 *
 *     [[table]]
 *     <table><tr><th>Quantity</th><th>Value</th></tr> ... </table>
 *     [[/table]]
 *
 * so "text, picture, text, picture" in a Word file stays in that order.
 * Everything else in the text is escaped; a table is rebuilt from an
 * allowlist on the way in and again on the way out, so no HTML a person
 * or a model typed is ever printed as it arrived.
 *
 * Every page that shows a question goes through html(). The browser has
 * a twin in assets/js/rich-text.js for live previews; keep them in step.
 */

declare(strict_types=1);

final class RichText
{
    /** [[img:path]] or [[img:path|w=60]]. The path is checked separately. */
    public const IMG_RE = '/\[\[img:([^\]|\s]{1,255})(?:\|w=(\d{1,3}))?\]\]/';

    public const TABLE_RE = '/\[\[table\]\](.*?)\[\[\/table\]\]/s';

    private const TABLE_TAGS  = ['table', 'thead', 'tbody', 'tr', 'th', 'td', 'br', 'b', 'i', 'sub', 'sup'];
    private const DROP_WHOLE  = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript', 'textarea', 'select', 'button', 'form', 'input', 'link', 'meta', 'title', 'head'];
    public const MAX_ROWS     = 30;
    public const MAX_COLS     = 10;
    public const MAX_TABLE    = 20480;

    /** Folders a marker may point into. */
    private const IMG_DIRS = '(?:questions|solutions|options|passages|ai|temp\/[a-f0-9]{8,32})';

    // ---- reading -----------------------------------------------------------

    /** True when the text uses markers or tables at all. */
    public static function isRich(?string $text): bool
    {
        return $text !== null && (str_contains($text, '[[img:') || str_contains($text, '[[table]]'));
    }

    /** A marker path that is well formed: inside uploads/, no "..", plain characters. */
    public static function pathShapeOk(string $path): bool
    {
        return !str_contains($path, '..')
            && preg_match('#^uploads/' . self::IMG_DIRS . '/[A-Za-z0-9_\-]{1,120}\.(?:png|jpe?g|gif|webp|svg)$#i', $path) === 1;
    }

    public static function pathOk(string $path): bool
    {
        return self::pathShapeOk($path) && is_file(APP_ROOT . '/' . $path);
    }

    /** @return array<int,array{path:string,w:?int}> in order, tables included */
    public static function images(?string $text): array
    {
        if ($text === null || !preg_match_all(self::IMG_RE, $text, $m, PREG_SET_ORDER)) {
            return [];
        }
        return array_map(static fn($x) => ['path' => $x[1], 'w' => isset($x[2]) && $x[2] !== '' ? (int)$x[2] : null], $m);
    }

    /**
     * The tables in a text, as rows of cell texts, for comparing shape.
     *
     * @return array<int,?array<int,array<int,string>>> null for a table that cannot be read
     */
    public static function tables(?string $text): array
    {
        if ($text === null || !preg_match_all(self::TABLE_RE, $text, $m)) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $inner) {
            $clean = self::sanitizeTable($inner);
            if ($clean === null) {
                $out[] = null;
                continue;
            }
            $doc = self::loadFragment($clean);
            $rows = [];
            foreach ($doc->getElementsByTagName('tr') as $tr) {
                $cells = [];
                foreach ($tr->childNodes as $c) {
                    if ($c instanceof DOMElement && ($c->tagName === 'td' || $c->tagName === 'th')) {
                        $cells[] = trim($c->textContent);
                    }
                }
                $rows[] = $cells;
            }
            $out[] = $rows;
        }
        return $out;
    }

    /**
     * Text without markers or table tags: for lists, search, fingerprints
     * and anything that wants the words only. Table cells are kept,
     * separated by " | ".
     */
    public static function plain(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        $s = preg_replace(self::IMG_RE, ' ', $text);
        $s = preg_replace_callback(self::TABLE_RE, static function (array $m): string {
            $t = preg_replace('#</t[dh]>#i', ' | ', $m[1]);
            $t = preg_replace('#</tr>#i', "\n", $t);
            return "\n" . html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8') . "\n";
        }, $s);
        return trim(preg_replace('/[ \t]+/', ' ', preg_replace("/\n{2,}/", "\n", $s)));
    }

    /**
     * The text as a model should read it: each picture marker becomes
     * "[Figure n]", counting on from $n so a passage, question and
     * solution share one numbering that matches the image parts sent
     * alongside. Tables stay as their clean HTML.
     */
    public static function forAi(?string $text, int &$n = 0): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        $s = preg_replace_callback(self::IMG_RE, static function () use (&$n): string {
            $n++;
            return "[Figure $n]";
        }, $text);
        return self::cleanForSave((string)$s);
    }

    /**
     * What is wrong with the markers and tables in a text, for "Has
     * problem" and the fixer's free checks.
     *
     * @return string[]
     */
    public static function problems(?string $text): array
    {
        $out = [];
        foreach (self::images($text) as $img) {
            if (!self::pathShapeOk($img['path'])) {
                $out[] = 'Picture marker with a path that is not allowed: ' . $img['path'];
            } elseif (!is_file(APP_ROOT . '/' . $img['path'])) {
                $out[] = 'Picture missing from disk: ' . $img['path'];
            }
            if ($img['w'] !== null && ($img['w'] < 10 || $img['w'] > 100)) {
                $out[] = 'Picture width must be between 10 and 100.';
            }
        }
        foreach (self::tables($text) as $i => $t) {
            if ($t === null) {
                $out[] = 'Table ' . ($i + 1) . ' cannot be read, or is larger than ' . self::MAX_ROWS . ' rows by ' . self::MAX_COLS . ' columns.';
            }
        }
        if ($text !== null && substr_count($text, '[[table]]') !== substr_count($text, '[[/table]]')) {
            $out[] = 'A table is opened with [[table]] and not closed with [[/table]].';
        }
        return $out;
    }

    // ---- writing ---------------------------------------------------------------

    /**
     * Clean the tables inside a text before it is stored. A table that
     * cannot be made safe is replaced by its own words, so nothing typed
     * is lost and nothing unsafe is kept.
     */
    public static function cleanForSave(string $text): string
    {
        return preg_replace_callback(self::TABLE_RE, static function (array $m): string {
            $clean = self::sanitizeTable($m[1]);
            if ($clean === null) {
                return trim(html_entity_decode(strip_tags(preg_replace('#</t[dh]>#i', ' | ', $m[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            return "[[table]]\n" . $clean . "\n[[/table]]";
        }, $text) ?? $text;
    }

    /**
     * Rebuild a table from the allowlist: table thead tbody tr th td br b
     * i sub sup, and only colspan/rowspan (1 to 20). Text in cells,
     * including $...$ and [[img:...]] markers, is kept as text.
     *
     * @return string|null the clean <table>, or null when it is not a usable table
     */
    public static function sanitizeTable(string $html): ?string
    {
        if (strlen($html) > self::MAX_TABLE || !class_exists('DOMDocument')) {
            return null;
        }
        $src = self::loadFragment($html);
        $table = $src->getElementsByTagName('table')->item(0);
        if (!$table instanceof DOMElement) {
            return null;
        }

        $out = new DOMDocument('1.0', 'UTF-8');
        $newTable = $out->createElement('table');
        $out->appendChild($newTable);
        self::copyAllowed($table, $newTable, $out);

        // Rows and columns, counting merged cells by their span.
        $rows = $newTable->getElementsByTagName('tr');
        if ($rows->length === 0 || $rows->length > self::MAX_ROWS) {
            return null;
        }
        foreach ($rows as $tr) {
            $cols = 0;
            foreach ($tr->childNodes as $c) {
                if ($c instanceof DOMElement && ($c->tagName === 'td' || $c->tagName === 'th')) {
                    $cols += max(1, (int)$c->getAttribute('colspan'));
                }
            }
            if ($cols === 0 || $cols > self::MAX_COLS) {
                return null;
            }
        }
        $xml = $out->saveHTML($newTable);
        if ($xml === false || strlen($xml) > self::MAX_TABLE) {
            return null;
        }
        return $xml;
    }

    private static function copyAllowed(DOMNode $from, DOMElement $to, DOMDocument $doc): void
    {
        foreach ($from->childNodes as $child) {
            if ($child instanceof DOMText) {
                // Whitespace between rows is noise; text inside a cell is kept.
                if (in_array($to->tagName, ['td', 'th', 'b', 'i', 'sub', 'sup'], true) || trim($child->data) !== '') {
                    if (in_array($to->tagName, ['table', 'thead', 'tbody', 'tr'], true)) {
                        continue;
                    }
                    $to->appendChild($doc->createTextNode($child->data));
                }
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP_WHOLE, true)) {
                continue;
            }
            if (!in_array($tag, self::TABLE_TAGS, true) || ($tag === 'table')) {
                // Not allowed (or a table inside a table): keep the words,
                // lose the element.
                if ($tag === 'table' || $tag === 'p' || $tag === 'div') {
                    $to->appendChild($doc->createTextNode(' '));
                }
                self::copyAllowed($child, $to, $doc);
                continue;
            }
            $el = $doc->createElement($tag);
            if ($tag === 'td' || $tag === 'th') {
                foreach (['colspan', 'rowspan'] as $a) {
                    $v = $child->getAttribute($a);
                    if ($v !== '' && ctype_digit($v) && (int)$v >= 1 && (int)$v <= 20 && (int)$v > 1) {
                        $el->setAttribute($a, (string)(int)$v);
                    }
                }
            }
            $to->appendChild($el);
            if ($tag !== 'br') {
                self::copyAllowed($child, $el, $doc);
            }
        }
    }

    private static function loadFragment(string $html): DOMDocument
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $doc;
    }

    // ---- showing ----------------------------------------------------------------

    /**
     * Safe HTML for a question, option or solution text. $...$ is left
     * as it is for KaTeX's auto-render in the page.
     *
     * @param array{staff?:bool} $opts staff: show a box where a picture is
     *        missing (students see nothing there)
     */
    public static function html(?string $text, array $opts = []): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        $staff = !empty($opts['staff']);
        $out = '';
        $pos = 0;
        if (preg_match_all(self::TABLE_RE, $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $i => [$whole, $at]) {
                $out .= self::inline(substr($text, $pos, $at - $pos), $staff);
                $out .= self::tableHtml($m[1][$i][0], $staff);
                $pos = $at + strlen($whole);
            }
        }
        $out .= self::inline(substr($text, $pos), $staff);
        return $out;
    }

    /** Text with picture markers: escaped, line breaks kept, figures as blocks. */
    private static function inline(string $s, bool $staff): string
    {
        // A marker or table sits on its own line; the line breaks around
        // it are layout, not text, and would add empty lines.
        $s = preg_replace('/\n*(\[\[img:[^\]]*\]\])\n*/', "\x01$1\x01", $s);
        $s = trim($s, "\n");
        $html = nl2br(e($s), false);
        $html = preg_replace_callback('/\x01?' . substr(self::IMG_RE, 1, -1) . '\x01?/', static fn(array $m) =>
            self::figure($m[1], isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null, $staff), $html);
        return str_replace("\x01", '', $html);
    }

    private static function figure(string $path, ?int $w, bool $staff): string
    {
        // e() has already run over the text, so an & in a path would be
        // &amp; here; allowed paths cannot contain one.
        if (!self::pathOk($path)) {
            return $staff ? '<span class="rt-missing">Image missing: ' . e($path) . '</span>' : '';
        }
        $url = e((string)image_url($path));
        $style = $w !== null ? ' style="width:' . max(10, min(100, $w)) . '%"' : '';
        return '<figure class="rt-fig"><a href="' . $url . '" target="_blank" rel="noopener"><img src="' . $url
            . '" alt="Figure" loading="lazy"' . $style . '></a></figure>';
    }

    private static function tableHtml(string $inner, bool $staff): string
    {
        $clean = self::sanitizeTable($inner);
        if ($clean === null) {
            $words = e(trim(html_entity_decode(strip_tags(preg_replace('#</t[dh]>#i', ' | ', $inner)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            return $staff
                ? '<div class="rt-missing">This table cannot be shown. Its text: ' . $words . '</div>'
                : '<p>' . $words . '</p>';
        }
        // The sanitizer kept cell text as text, so a marker inside a cell
        // is still the literal [[img:...]] and is swapped for its figure.
        $clean = preg_replace_callback(self::IMG_RE, static fn(array $m) =>
            self::figure($m[1], isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null, $staff), $clean);
        return '<div class="rt-table-wrap"><table class="rt-table">' . substr($clean, 7) . '</div>';
    }
}
