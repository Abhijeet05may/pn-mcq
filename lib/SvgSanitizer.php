<?php

/**
 * Makes an SVG figure from an AI model safe to show and to store.
 *
 * An SVG is a document that can carry script, links and references to
 * other files. Shown through <img> a browser runs none of that, but the
 * same file opened directly as a URL would, so nothing is trusted: only
 * the elements and attributes a line drawing needs are kept, and every
 * other thing is dropped. Allowlist, never blocklist.
 */

declare(strict_types=1);

final class SvgSanitizer
{
    public const MAX_BYTES = 20480;

    private const ELEMENTS = [
        'svg', 'g', 'path', 'line', 'polyline', 'polygon', 'rect', 'circle', 'ellipse',
        'text', 'tspan', 'defs', 'marker', 'title',
    ];

    private const ATTRIBUTES = [
        'viewbox', 'width', 'height', 'id', 'transform',
        'd', 'points', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'dx', 'dy',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity', 'stroke-dasharray',
        'stroke-linecap', 'stroke-linejoin', 'opacity',
        'font-size', 'font-family', 'font-weight', 'font-style', 'text-anchor', 'dominant-baseline',
        'marker-start', 'marker-end', 'marker-mid', 'refx', 'refy', 'markerwidth', 'markerheight',
        'markerunits', 'orient', 'preserveaspectratio',
    ];

    /**
     * The cleaned SVG, or null when it cannot be made safe or is not an
     * SVG at all. Callers drop the figure on null.
     */
    public static function clean(string $svg): ?string
    {
        $svg = trim($svg);
        if ($svg === '' || strlen($svg) > self::MAX_BYTES || !class_exists('DOMDocument')) {
            return null;
        }
        // A DTD is how entity tricks (billion laughs, external files) get
        // in. No figure needs one.
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $svg)) {
            return null;
        }
        $svg = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
        $svg = self::xmlEntities($svg);

        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || !$doc->documentElement || strtolower($doc->documentElement->localName) !== 'svg') {
            return null;
        }

        $root = $doc->documentElement;
        self::cleanNode($root);

        // Without a viewBox the drawing cannot be scaled to fit a phone.
        if (!$root->hasAttribute('viewBox')) {
            $w = (float)$root->getAttribute('width');
            $h = (float)$root->getAttribute('height');
            if ($w <= 0 || $h <= 0) {
                return null;
            }
            $root->setAttribute('viewBox', '0 0 ' . $w . ' ' . $h);
        }
        // Without a size, an <img> stretches a small drawing to the full
        // width of the page. The viewBox gives the size it was drawn at.
        if (!$root->hasAttribute('width') || !$root->hasAttribute('height')) {
            $vb = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
            if (count($vb) === 4 && (float)$vb[2] > 0 && (float)$vb[3] > 0) {
                $root->setAttribute('width', (string)(float)$vb[2]);
                $root->setAttribute('height', (string)(float)$vb[3]);
            }
        }

        // Rebuilt in a fresh document so no namespace or prefix from the
        // original survives.
        $out = new DOMDocument();
        $new = $out->importNode($root, true);
        $out->appendChild($new);
        $new->setAttribute('xmlns', 'http://www.w3.org/2000/svg');
        $xml = $out->saveXML($out->documentElement);
        // Prefixed namespace declarations (xmlns:xlink) outlive the
        // attributes that used them; nothing left needs them.
        $xml = $xml === false ? false : preg_replace('/\s+xmlns:[A-Za-z0-9_\-]+="[^"]*"/', '', $xml);
        if ($xml === false || $xml === null || strlen($xml) > self::MAX_BYTES) {
            return null;
        }
        return $xml;
    }

    /**
     * Models write HTML entities (&theta;, &deg;, &nbsp;) that XML does
     * not know, and a bare & in a label; either makes the whole drawing
     * unreadable. Named entities become their characters, a stray & is
     * escaped. The five XML entities and numeric ones are left alone.
     */
    public static function xmlEntities(string $svg): string
    {
        $svg = preg_replace_callback('/&([A-Za-z][A-Za-z0-9]{1,31});/', static function (array $m): string {
            if (in_array($m[1], ['amp', 'lt', 'gt', 'quot', 'apos'], true)) {
                return $m[0];
            }
            $c = html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return $c === $m[0] ? '' : htmlspecialchars($c, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        }, $svg) ?? $svg;
        return preg_replace('/&(?!(?:[A-Za-z][A-Za-z0-9]{1,31}|#[0-9]{1,7}|#x[0-9A-Fa-f]{1,6});)/', '&amp;', $svg) ?? $svg;
    }

    private const LATEX_SYMBOLS = [
        'alpha' => 'α', 'beta' => 'β', 'gamma' => 'γ', 'Gamma' => 'Γ', 'delta' => 'δ', 'Delta' => 'Δ', 'epsilon' => 'ε',
        'varepsilon' => 'ε', 'eta' => 'η', 'theta' => 'θ', 'Theta' => 'Θ', 'lambda' => 'λ', 'mu' => 'μ', 'nu' => 'ν',
        'pi' => 'π', 'rho' => 'ρ', 'sigma' => 'σ', 'Sigma' => 'Σ', 'tau' => 'τ', 'phi' => 'φ', 'varphi' => 'φ', 'Phi' => 'Φ',
        'omega' => 'ω', 'Omega' => 'Ω', 'circ' => '°', 'degree' => '°', 'times' => '×', 'cdot' => '·', 'pm' => '±',
        'to' => '→', 'rightarrow' => '→', 'leftarrow' => '←', 'infty' => '∞', 'approx' => '≈', 'le' => '≤', 'leq' => '≤',
        'ge' => '≥', 'geq' => '≥', 'ne' => '≠', 'neq' => '≠', 'perp' => '⊥', 'parallel' => '∥', 'angle' => '∠', 'propto' => '∝',
    ];
    private const SUPERSCRIPT = ['0' => '⁰', '1' => '¹', '2' => '²', '3' => '³', '4' => '⁴', '5' => '⁵', '6' => '⁶', '7' => '⁷',
        '8' => '⁸', '9' => '⁹', '-' => '⁻', '+' => '⁺', 'n' => 'ⁿ', '°' => '°'];
    private const SUBSCRIPT = ['0' => '₀', '1' => '₁', '2' => '₂', '3' => '₃', '4' => '₄', '5' => '₅', '6' => '₆', '7' => '₇',
        '8' => '₈', '9' => '₉', '-' => '₋', '+' => '₊', 'a' => 'ₐ', 'e' => 'ₑ', 'o' => 'ₒ', 'x' => 'ₓ', 'h' => 'ₕ', 'k' => 'ₖ',
        'l' => 'ₗ', 'm' => 'ₘ', 'n' => 'ₙ', 'p' => 'ₚ', 's' => 'ₛ', 't' => 'ₜ', 'i' => 'ᵢ', 'r' => 'ᵣ', 'v' => 'ᵥ'];

    /**
     * A figure label written in LaTeX, as plain text a browser can draw:
     * "\vec{v}" becomes v⃗, "30^\circ" 30°, "m_1" m₁, "\frac{a}{b}" a/b.
     * What has no plain form keeps its letters, never a backslash.
     */
    public static function latexToText(string $s): string
    {
        $s = str_replace('$', '', $s);
        $s = preg_replace('/\\\\[,;:! ]/', ' ', $s);
        $s = preg_replace('/\\\\(?:text|mathrm|mathbf|mathit|boldsymbol|operatorname)\s*\{([^{}]*)\}/', '$1', $s);
        $s = preg_replace('/\\\\frac\s*\{([^{}]*)\}\s*\{([^{}]*)\}/', '$1/$2', $s);
        $s = preg_replace('/\\\\sqrt\s*\{([^{}]*)\}/u', '√$1', $s);
        // Vectors and unit vectors: the letter with a combining arrow or hat.
        $s = preg_replace('/\\\\(?:vec|overrightarrow)\s*\{([^{}]*)\}/u', "\$1\u{20D7}", $s);
        $s = preg_replace('/\\\\vec\s*([A-Za-z])/u', "\$1\u{20D7}", $s);
        $s = preg_replace('/\\\\hat\s*\{([^{}]*)\}/u', "\$1\u{0302}", $s);
        $s = preg_replace('/\\\\hat\s*([A-Za-z])/u', "\$1\u{0302}", $s);
        $s = preg_replace('/\^\s*\{?\s*\\\\circ\s*\}?/', '°', $s);
        $s = preg_replace_callback('/\\\\([A-Za-z]+)/', static fn($m) => self::LATEX_SYMBOLS[$m[1]] ?? $m[1], $s);
        // Raised and lowered characters, where Unicode has them all.
        foreach (['^' => self::SUPERSCRIPT, '_' => self::SUBSCRIPT] as $mark => $table) {
            $s = preg_replace_callback('/' . preg_quote($mark, '/') . '\s*(?:\{([^{}]*)\}|(\S))/u', static function (array $m) use ($table, $mark): string {
                $part = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
                $chars = preg_split('//u', $part, -1, PREG_SPLIT_NO_EMPTY);
                $out = '';
                foreach ($chars as $c) {
                    if (!isset($table[$c])) {
                        return ($mark === '^' ? '^' : '') . $part;
                    }
                    $out .= $table[$c];
                }
                return $out;
            }, $s);
        }
        $s = str_replace(['{', '}', '\\'], '', $s);
        // Not trimmed: in "<text>v <tspan>m</tspan></text>" the space is the gap.
        return preg_replace('/\s{2,}/u', ' ', $s);
    }

    /**
     * "v⃗" drawn as a small → above the letter. The combining arrow itself
     * shows as an empty box in many fonts, phones included; a raised arrow
     * in a smaller size shows everywhere.
     */
    private static function vectorArrows(DOMElement $parent, DOMText $node): void
    {
        $doc = $parent->ownerDocument;
        $parts = preg_split('/(\P{M}\x{20D7})/u', $node->nodeValue, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        // The arrow is set at 70%, and its own em is that smaller size:
        // -0.65em back and -0.85em up put it over a letter about half an
        // em wide; the next piece comes down 0.6em (of the full size).
        $raised = false;
        foreach ($parts as $part) {
            if (preg_match('/^(\P{M})\x{20D7}$/u', $part, $m)) {
                $letter = $doc->createElement('tspan');
                $letter->appendChild($doc->createTextNode($m[1]));
                if ($raised) {
                    $letter->setAttribute('dy', '0.6em');
                    $letter->setAttribute('dx', '0.05em');
                }
                $arrow = $doc->createElement('tspan');
                $arrow->setAttribute('dx', '-0.65em');
                $arrow->setAttribute('dy', '-0.85em');
                $arrow->setAttribute('font-size', '70%');
                $arrow->appendChild($doc->createTextNode('→'));
                $parent->insertBefore($letter, $node);
                $parent->insertBefore($arrow, $node);
                $raised = true;
            } else {
                // Back down to the baseline after an arrow.
                $rest = $doc->createElement('tspan');
                if ($raised) {
                    $rest->setAttribute('dy', '0.6em');
                    $rest->setAttribute('dx', '0.05em');
                }
                $rest->appendChild($doc->createTextNode($part));
                $parent->insertBefore($rest, $node);
                $raised = false;
            }
        }
        // Ending on an arrow: whatever follows, in this text or the next
        // tspan, must not stay raised. A space carries the move down.
        if ($raised) {
            $down = $doc->createElement('tspan');
            $down->setAttribute('dy', '0.6em');
            $down->setAttribute('dx', '0.05em');
            $down->appendChild($doc->createTextNode(' '));
            $parent->insertBefore($down, $node);
        }
        $parent->removeChild($node);
    }

    private static function cleanNode(DOMElement $el): void
    {
        // Attributes first; a copy of the list because removing changes it.
        foreach (iterator_to_array($el->attributes ?? []) as $attr) {
            /** @var DOMAttr $attr */
            $name  = strtolower($attr->nodeName);
            $value = trim($attr->value);
            if (!in_array($name, self::ATTRIBUTES, true) || !self::safeValue($name, $value)) {
                $el->removeAttributeNode($attr);
            }
        }

        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                if ($child->namespaceURI !== null && $child->namespaceURI !== 'http://www.w3.org/2000/svg') {
                    $el->removeChild($child);
                } elseif (!in_array(strtolower($child->localName), self::ELEMENTS, true)) {
                    $el->removeChild($child);
                } else {
                    self::cleanNode($child);
                }
            } elseif ($child instanceof DOMText && !($child instanceof DOMCdataSection)) {
                // SVG text is not run through KaTeX, so LaTeX a model wrote
                // into a label would show as "\vec{v}". It becomes plain text.
                if (preg_match('/[\\\\$^_]/', $child->nodeValue)) {
                    $child->nodeValue = self::latexToText($child->nodeValue);
                }
                if (str_contains($child->nodeValue, "\u{20D7}")) {
                    self::vectorArrows($el, $child);
                }
                continue;
            } else {
                // Comments, CDATA, processing instructions.
                $el->removeChild($child);
            }
        }
    }

    private static function safeValue(string $name, string $value): bool
    {
        if (strlen($value) > 4000) {
            return false;
        }
        $lower = strtolower($value);
        if (str_contains($lower, 'javascript:') || str_contains($lower, 'expression(') || str_contains($lower, '<')) {
            return false;
        }
        // The only reference allowed is to a marker inside this drawing.
        if (str_contains($lower, 'url(')) {
            return in_array($name, ['marker-start', 'marker-end', 'marker-mid', 'fill', 'stroke'], true)
                && preg_match('/^url\(#[A-Za-z0-9_\-]{1,40}\)$/', $value) === 1;
        }
        if ($name === 'font-family') {
            return preg_match('/^[A-Za-z0-9 ,\-"\']{1,60}$/', $value) === 1;
        }
        return true;
    }

    /**
     * PNG bytes of an SVG, when this server can draw one (Imagick with an
     * SVG reader). Most shared hosts cannot; callers then send the SVG
     * text alone and say so.
     */
    public static function toPng(string $svg): ?string
    {
        if (!class_exists('Imagick')) {
            return null;
        }
        try {
            $im = new Imagick();
            $im->setBackgroundColor(new ImagickPixel('white'));
            $im->readImageBlob($svg);
            $im->setImageFormat('png');
            $png = $im->getImageBlob();
            $im->clear();
            return $png !== '' ? $png : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}
