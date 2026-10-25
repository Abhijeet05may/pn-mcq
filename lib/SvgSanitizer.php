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
