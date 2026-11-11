<?php
/**
 * Word equation XML (OMML) -> LaTeX.
 *
 * A scan of a real 441-question chapter found only nine structures in
 * use across 1,814 equations, so this covers the whole vocabulary that
 * physics MCQs actually reach for:
 *
 *   sSup 1584 · sSub 240 · f 218 · d 161 · acc 123
 *   rad 67 · func 38 · sSubSup 6 · plain runs
 *
 * Integrals, sums, limits and matrices are handled too. They were
 * absent from that chapter, not from physics, and falling through to
 * plain text turned an integral into its limits and integrand run
 * together with no sign that an integral had ever been there.
 *
 * Anything unrecognised falls through to its children rather than
 * being dropped, so a stray construct degrades to plain text instead
 * of vanishing.
 */

declare(strict_types=1);

final class OmmlToLatex
{
    public const NS = 'http://schemas.openxmlformats.org/officeDocument/2006/math';

    /** Property nodes carry formatting we don't want in the output. */
    private const SKIP = [
        'rPr', 'ctrlPr', 'dPr', 'fPr', 'radPr', 'sSupPr', 'sSubPr',
        'sSubSupPr', 'accPr', 'funcPr', 'argPr', 'naryPr', 'barPr',
        'mPr', 'groupChrPr', 'limLowPr', 'limUppPr', 'boxPr', 'phantPr',
    ];

    /**
     * The mark over a letter, by the character Word stores for it.
     * Both the combining form and the plain one turn up.
     */
    private const ACCENTS = [
        "\u{20D7}" => '\vec',   "\u{2192}" => '\vec',
        "\u{0302}" => '\hat',   '^'        => '\hat',
        "\u{0307}" => '\dot',   "\u{02D9}" => '\dot',
        "\u{0308}" => '\ddot',  "\u{00A8}" => '\ddot',
        "\u{0305}" => '\bar',   "\u{0304}" => '\bar',  "\u{00AF}" => '\bar',
        "\u{0303}" => '\tilde', '~'        => '\tilde',
        "\u{20D6}" => '\overleftarrow',
        "\u{030C}" => '\check',
        "\u{0306}" => '\breve',
    ];

    /** Big operators, by the character in naryPr. */
    private const NARY = [
        "\u{222B}" => '\int',    "\u{222C}" => '\iint', "\u{222D}" => '\iiint',
        "\u{222E}" => '\oint',
        "\u{2211}" => '\sum',    "\u{220F}" => '\prod',
        "\u{22C3}" => '\bigcup', "\u{22C2}" => '\bigcap',
    ];

    /**
     * Function names the KaTeX in assets/vendor has a command for,
     * checked against that copy. Anything else is spelled out.
     */
    private const FUNCTIONS = [
        'sin', 'cos', 'tan', 'cot', 'sec', 'csc', 'cosec',
        'arcsin', 'arccos', 'arctan',
        'sinh', 'cosh', 'tanh', 'coth',
        'log', 'ln', 'lg', 'exp', 'lim', 'max', 'min',
        'det', 'gcd', 'deg', 'dim', 'ker', 'arg', 'sup', 'inf',
    ];

    /**
     * Stands in for a space typed inside an equation until the whole
     * equation is known (a space often ends one run and the next
     * character starts another). A private-use character, never in text.
     */
    private const SPACE = "\u{E000}";

    /** How many equation arrays the walk is inside; & aligns only there. */
    private static int $eqArrDepth = 0;

    public static function convert(DOMElement $node): string
    {
        return normalize_latex(self::spaces(self::walk($node)));
    }

    /**
     * Keep the spaces Word shows between words and units.
     *
     * KaTeX ignores spaces in maths, so "700 g wt" drew as "700gwt" and
     * "F(r) versus r" as "F(r)versusr". A typed space between a letter,
     * digit or closing bracket and a following letter, digit or command
     * becomes a real space; every other one stays an ordinary space and
     * so changes nothing ("F = ma" draws as before). Never before an
     * opening bracket: options typed inside one equation, "2 m (b) 4 m",
     * would otherwise be cut by the option splitter just after a "\".
     */
    private static function spaces(string $s): string
    {
        $s = (string)preg_replace('/(?<=[A-Za-z0-9)\]}])' . self::SPACE . '+(?=[A-Za-z0-9\\\\])/u', '\\ ', $s);
        return str_replace(self::SPACE, ' ', $s);
    }

    private static function walk(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return $node->nodeValue ?? '';
        }
        if (!$node instanceof DOMElement) {
            return '';
        }

        $name = $node->localName;

        if (in_array($name, self::SKIP, true)) {
            return '';
        }

        switch ($name) {
            case 't':
                // % would start a LaTeX comment and hide the rest of the
                // equation. & is Word's alignment mark inside an equation
                // array; anywhere else it is the character itself.
                $t = str_replace('%', '\%', $node->textContent);
                if (self::$eqArrDepth === 0) {
                    $t = str_replace('&', '\&', $t);
                }
                return str_replace([' ', "\u{00A0}"], self::SPACE, $t);

            case 'eqArr':
                // Lines of one equation, stacked. Word ran them together
                // ("[&λ=300nm&λ=400nm]"), so each is its own row here.
                $rows = [];
                self::$eqArrDepth++;
                try {
                    foreach (self::children($node, 'e') as $e) {
                        $rows[] = self::childText($e);
                    }
                } finally {
                    self::$eqArrDepth--;
                }
                // Only an & of the array's own counts; a matrix in a row has its own.
                $own = static fn($r) => str_contains((string)preg_replace('/\\\\begin\{(\w+)\}.*?\\\\end\{\1\}/s', '', $r), '&');
                $env = array_filter($rows, $own) ? 'aligned' : 'gathered';
                return '\begin{' . $env . '}' . implode(' \\\\ ', $rows) . '\end{' . $env . '}';

            case 'r':
                return self::run($node);

            case 'f':
                return sprintf('\frac{%s}{%s}',
                    self::part($node, 'num'), self::part($node, 'den'));

            case 'sSup':
                return sprintf('%s^{%s}',
                    self::part($node, 'e'), self::part($node, 'sup'));

            case 'sSub':
                return sprintf('%s_{%s}',
                    self::part($node, 'e'), self::part($node, 'sub'));

            case 'sSubSup':
                return sprintf('%s_{%s}^{%s}',
                    self::part($node, 'e'),
                    self::part($node, 'sub'),
                    self::part($node, 'sup'));

            case 'rad':
                $deg  = self::part($node, 'deg');
                $body = self::part($node, 'e');
                return $deg === ''
                    ? sprintf('\sqrt{%s}', $body)
                    : sprintf('\sqrt[%s]{%s}', $deg, $body);

            case 'd':
                // Delimiters: brackets, and the chars are configurable.
                [$open, $close] = self::delimiters($node);
                $inner = '';
                foreach (self::children($node, 'e') as $e) {
                    $inner .= self::childText($e);
                }
                return $open . $inner . $close;

            case 'acc':
                return sprintf('%s{%s}', self::accent($node), self::part($node, 'e'));

            case 'bar':
                return sprintf('\overline{%s}', self::part($node, 'e'));

            case 'func':
                return self::func($node);

            case 'nary':
                // No character stored means an integral: that is the
                // default Word leaves unwritten.
                $chr = self::propertyChar($node, 'naryPr');
                $op  = $chr === null ? '\int' : (self::NARY[$chr] ?? $chr);
                $sub = self::part($node, 'sub');
                $sup = self::part($node, 'sup');
                return $op
                    . ($sub !== '' ? '_{' . $sub . '}' : '')
                    . ($sup !== '' ? '^{' . $sup . '}' : '')
                    . ' ' . self::part($node, 'e');

            case 'limLow':
                return sprintf('%s_{%s}', self::part($node, 'e'), self::part($node, 'lim'));

            case 'limUpp':
                return sprintf('%s^{%s}', self::part($node, 'e'), self::part($node, 'lim'));

            case 'm':
                $rows = [];
                foreach (self::children($node, 'mr') as $mr) {
                    $cells = [];
                    foreach (self::children($mr, 'e') as $cell) {
                        $cells[] = self::childText($cell);
                    }
                    $rows[] = implode(' & ', $cells);
                }
                return '\begin{matrix}' . implode(' \\\\ ', $rows) . '\end{matrix}';

            default:
                return self::childText($node);
        }
    }

    /**
     * The command for the mark over a letter.
     *
     * Every accent used to come out as a vector arrow, which is right
     * for most of this material and wrong where it matters: a unit
     * vector's hat and a time derivative's dot both became arrows. No
     * character stored means a hat, Word's unwritten default. A mark
     * not in the list stays an arrow, as before.
     */
    private static function accent(DOMElement $node): string
    {
        $chr = self::propertyChar($node, 'accPr');
        if ($chr === null) {
            return '\hat';
        }
        return self::ACCENTS[$chr] ?? '\vec';
    }

    /**
     * One run of text.
     *
     * Word sets a unit or a word upright ("kms", "versus") by marking its
     * run as plain (m:sty p) or normal text (m:nor). Maths would set it in
     * italics, so such a run made only of letters is wrapped in \mathrm{}.
     * Anything else in a plain run (a digit, an operator, a Greek letter)
     * is left as it was: \mathrm{=} would lose the spacing round "=".
     */
    private static function run(DOMElement $node): string
    {
        $text = self::childText($node);
        $plain = false;
        foreach (self::children($node, 'rPr') as $pr) {
            foreach ($pr->childNodes as $p) {
                if (!$p instanceof DOMElement || $p->namespaceURI !== self::NS) {
                    continue;
                }
                if ($p->localName === 'nor'
                    || ($p->localName === 'sty' && $p->getAttributeNS(self::NS, 'val') === 'p')) {
                    $plain = true;
                }
            }
        }
        if ($plain && preg_match('/^[A-Za-z]+(?:' . self::SPACE . '+[A-Za-z]+)*$/u', $text)) {
            return '\mathrm{' . str_replace(self::SPACE, '\ ', $text) . '}';
        }
        return $text;
    }

    /**
     * A function and its argument.
     *
     * The name may carry a power, as in sin with a raised 2, so only
     * the leading letters are the name. One KaTeX does not know —
     * sech or arcsec, say — would render as a red error if written as
     * a command, so it is written as an upright operator instead.
     */
    private static function func(DOMElement $node): string
    {
        // The name's own spaces mean nothing; trim() cannot see the
        // multi-byte stand-in, so it goes first.
        $fn  = ltrim(trim(str_replace(self::SPACE, ' ', self::part($node, 'fName'))), '\\');
        // A function name is a plain run, so run() wrapped it; the command
        // below sets it upright already.
        $fn  = (string)preg_replace('/^mathrm\{([A-Za-z]+)\}/', '$1', $fn);
        $arg = self::part($node, 'e');

        if (preg_match('/^([A-Za-z]+)(.*)$/s', $fn, $m)) {
            $command = in_array($m[1], self::FUNCTIONS, true)
                ? '\\' . $m[1]
                : '\operatorname{' . $m[1] . '}';
            return $command . $m[2] . ' ' . $arg;
        }
        return sprintf('\%s %s', $fn, $arg);
    }

    /** The chr value inside a property node, or null when none is stored. */
    private static function propertyChar(DOMElement $node, string $property): ?string
    {
        foreach (self::children($node, $property) as $pr) {
            foreach (self::children($pr, 'chr') as $c) {
                return $c->getAttributeNS(self::NS, 'val');
            }
        }
        return null;
    }

    private static function childText(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::walk($child);
        }
        return $out;
    }

    /** Text of the first direct child with this local name. */
    private static function part(DOMElement $node, string $localName): string
    {
        foreach (self::children($node, $localName) as $child) {
            return self::childText($child);
        }
        return '';
    }

    /** @return DOMElement[] direct children with this local name */
    private static function children(DOMElement $node, string $localName): array
    {
        $out = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName) {
                $out[] = $child;
            }
        }
        return $out;
    }

    /**
     * Delimiter characters, defaulting to round brackets.
     * An empty begChr/endChr means "no bracket on that side".
     */
    private static function delimiters(DOMElement $node): array
    {
        $open  = '(';
        $close = ')';

        foreach (self::children($node, 'dPr') as $pr) {
            foreach (self::children($pr, 'begChr') as $c) {
                $open = self::escapeDelim($c->getAttributeNS(self::NS, 'val'));
            }
            foreach (self::children($pr, 'endChr') as $c) {
                $close = self::escapeDelim($c->getAttributeNS(self::NS, 'val'));
            }
        }
        return [$open, $close];
    }

    private static function escapeDelim(string $chr): string
    {
        return match ($chr) {
            ''      => '',
            '{'     => '\{',
            '}'     => '\}',
            '|'     => '|',
            '⟨'     => '\langle ',
            '⟩'     => '\rangle ',
            default => $chr,
        };
    }
}
