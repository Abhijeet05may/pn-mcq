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

    public static function convert(DOMElement $node): string
    {
        return normalize_latex(self::walk($node));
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
                return $node->textContent;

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
                // Overwhelmingly a vector arrow in this material.
                return sprintf('\vec{%s}', self::part($node, 'e'));

            case 'bar':
                return sprintf('\overline{%s}', self::part($node, 'e'));

            case 'func':
                $fn = trim(self::part($node, 'fName'));
                $fn = ltrim($fn, '\\');
                return sprintf('\%s %s', $fn, self::part($node, 'e'));

            default:
                return self::childText($node);
        }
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
