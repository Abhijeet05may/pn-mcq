<?php

declare(strict_types=1);

/**
 * An EMF drawing (Word's graphs and diagrams) as SVG, in plain PHP.
 *
 * Browsers cannot draw EMF. Where Imagick can read it, ImageExtractor
 * turns it into a PNG; this is for where it cannot: the live server's
 * Linux Imagick and the standalone question checker. The drawings Word
 * writes in "EMF+ dual" files also carry a full set of ordinary GDI
 * records, and those are what is replayed here: lines, polygons, Bézier
 * curves, paths, rectangles, ellipses and text, with pens, brushes,
 * fonts, the world transform and the window/viewport mapping. Vector
 * stays vector and labels stay text.
 *
 * Anything it cannot draw faithfully (a bitmap, an arc, a map mode other
 * than pixels or the scalable ones, a record it does not know) makes it
 * return null, and the figure stays flagged for a person exactly as
 * before. A wrong picture under a physics question is worse than none.
 *
 * Clipping is not applied: the drawings seen clip only to their own
 * frame. The result is cleaned by SvgSanitizer by the caller.
 */
final class EmfToSvg
{
    // Records that only change state this does not draw, or carry
    // nothing for us (EMF+ comments: the GDI records repeat them).
    // Clipping, palettes, colour management, escapes, background mode.
    // Anything that changes geometry or draws (scaling the window, flood
    // fill, widening a path, blits with a bitmap) is not here.
    private const IGNORE = [
        13, 16, 18, 20, 21, 23, 25, 26, 28, 29, 30, 48, 49, 50, 51, 52, 57, 58, 65, 67, 70, 75,
        98, 99, 100, 101, 104, 105, 106, 107, 109, 110, 111, 112, 115, 119, 120, 121, 122,
    ];

    // Map modes: pixels, and the two scaled by window and viewport.
    private const MM_TEXT = 1;
    private const MM_ISOTROPIC = 7;
    private const MM_ANISOTROPIC = 8;

    private const PS_NULL = 5;
    private const BS_NULL = 1;

    private string $d = '';
    private int $len = 0;

    /** @var array<string,mixed> drawing state; pushed and popped by SaveDC/RestoreDC */
    private array $st = [];
    /** @var array<int,array> */
    private array $stack = [];
    /** @var array<int,array> handle => pen, brush or font */
    private array $objects = [];

    /** @var array<int,array{d:string,style:string}> */
    private array $shapes = [];
    /** @var string[] */
    private array $texts = [];

    private ?string $path = null;   // the path being built between BEGINPATH and ENDPATH
    private array $pos = [0.0, 0.0]; // current position, logical units

    private array $out = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0]; // device to output pixels
    private int $places = 1;

    /** SVG text, or null when the drawing holds something this cannot draw. */
    public static function convert(string $emf): ?string
    {
        try {
            return (new self())->run($emf);
        } catch (Throwable $e) {
            error_log('EMF to SVG: ' . $e->getMessage());
            return null;
        }
    }

    private function run(string $emf): ?string
    {
        $this->d = $emf;
        $this->len = strlen($emf);
        if ($this->len < 88 || $this->u32(0) !== 1 || $this->u32(40) !== 0x464D4520) {
            return null; // not an EMF: no header, or no " EMF" signature
        }

        // Bounds: what was drawn, in device pixels. Device and millimetre
        // sizes of the reference device give the physical size.
        [$bl, $bt, $br, $bb] = [$this->i32(8), $this->i32(12), $this->i32(16), $this->i32(20)];
        $devX = $this->i32(72);
        $mmX = $this->i32(80);
        $bw = max(1, $br - $bl + 1);
        $bh = max(1, $bb - $bt + 1);
        $k = $devX > 0 && $mmX > 0 ? (96 / 25.4) / ($devX / $mmX) : 1.0;
        // Kept to a size a phone screen and the 20 KB limit can take.
        $k = min($k, 900 / $bw, 900 / $bh);
        if ($k <= 0) {
            return null;
        }
        $this->out = [$k, 0.0, 0.0, $k, -$bl * $k, -$bt * $k];
        $W = round($bw * $k, 1);
        $H = round($bh * $k, 1);

        $this->st = [
            'world' => [1.0, 0.0, 0.0, 1.0, 0.0, 0.0],
            'mapMode' => self::MM_TEXT,
            'winOrg' => [0, 0], 'winExt' => [1, 1], 'vpOrg' => [0, 0], 'vpExt' => [1, 1],
            'pen' => ['none' => false, 'color' => '#000000', 'width' => 0.0, 'cosmetic' => true, 'cap' => 'round', 'join' => 'round', 'dash' => null],
            'brush' => ['none' => false, 'color' => '#ffffff'],
            'font' => ['height' => 12, 'esc' => 0, 'weight' => 400, 'italic' => false, 'face' => 'Times New Roman'],
            'textColor' => '#000000', 'align' => 0, 'fillRule' => 'evenodd', 'graphicsMode' => 1,
        ];

        for ($o = 0; $o + 8 <= $this->len;) {
            $type = $this->u32($o);
            $size = $this->u32($o + 4);
            if ($size < 8 || $o + $size > $this->len) {
                return null;
            }
            if ($type === 14) { // EOF
                break;
            }
            if (!$this->record($type, $o, $size)) {
                return null;
            }
            $o += $size;
        }

        if (!$this->shapes && !$this->texts) {
            return null;
        }
        foreach ([1, 0] as $places) {
            $this->places = $places;
            $svg = $this->render($W, $H);
            if (strlen($svg) <= SvgSanitizer::MAX_BYTES) {
                return $svg;
            }
        }
        return null;
    }

    /** One record. False means "cannot draw this faithfully". */
    private function record(int $type, int $o, int $size): bool
    {
        $s = &$this->st;
        switch ($type) {
            case 1: // HEADER
                return true;
            case 9:  $s['winExt'] = [$this->i32($o + 8), $this->i32($o + 12)]; return true;
            case 10: $s['winOrg'] = [$this->i32($o + 8), $this->i32($o + 12)]; return true;
            case 11: $s['vpExt'] = [$this->i32($o + 8), $this->i32($o + 12)]; return true;
            case 12: $s['vpOrg'] = [$this->i32($o + 8), $this->i32($o + 12)]; return true;
            case 17: // SETMAPMODE
                $m = $this->u32($o + 8);
                if (!in_array($m, [self::MM_TEXT, self::MM_ISOTROPIC, self::MM_ANISOTROPIC], true)) {
                    return false;
                }
                $s['mapMode'] = $m;
                return true;
            case 19: $s['fillRule'] = $this->u32($o + 8) === 2 ? 'nonzero' : 'evenodd'; return true;
            case 22: $s['align'] = $this->u32($o + 8); return true;
            case 24: $s['textColor'] = $this->color($o + 8); return true;
            case 33: $this->stack[] = $s; return true; // SAVEDC
            case 34: // RESTOREDC: a negative count of states back
                $n = $this->i32($o + 8);
                $n = $n < 0 ? -$n : 1;
                for ($i = 0; $i < $n && $this->stack; $i++) {
                    $s = array_pop($this->stack);
                }
                return true;
            case 35: $s['world'] = $this->xform($o + 8); return true; // SETWORLDTRANSFORM
            case 36: // MODIFYWORLDTRANSFORM
                $x = $this->xform($o + 8);
                $mode = $this->u32($o + 32);
                $s['world'] = match ($mode) {
                    1 => [1.0, 0.0, 0.0, 1.0, 0.0, 0.0],
                    2 => self::mul($x, $s['world']),
                    3 => self::mul($s['world'], $x),
                    4 => $x,
                    default => $s['world'],
                };
                return true;
            case 37: $this->select($this->u32($o + 8)); return true;
            case 38: // CREATEPEN
                $style = $this->u32($o + 12);
                $this->objects[$this->u32($o + 8)] = ['kind' => 'pen'] + $this->pen($style, (float)$this->i32($o + 16), $this->color($o + 24), true);
                return true;
            case 95: // EXTCREATEPEN
                $style = $this->u32($o + 28);
                $width = (float)$this->u32($o + 32);
                $this->objects[$this->u32($o + 8)] = ['kind' => 'pen'] + $this->pen($style, $width, $this->color($o + 40), false);
                return true;
            case 39: // CREATEBRUSHINDIRECT
                $this->objects[$this->u32($o + 8)] = ['kind' => 'brush', 'none' => $this->u32($o + 12) === self::BS_NULL, 'color' => $this->color($o + 16)];
                return true;
            case 40: unset($this->objects[$this->u32($o + 8)]); return true; // DELETEOBJECT
            case 82: // EXTCREATEFONTINDIRECTW
                $face = $this->utf16($o + 40, 32);
                $this->objects[$this->u32($o + 8)] = ['kind' => 'font', 'height' => abs($this->i32($o + 12)) ?: 12,
                    'esc' => $this->i32($o + 20), 'weight' => $this->i32($o + 28), 'italic' => ord($this->d[$o + 32]) !== 0,
                    'face' => $face !== '' ? $face : 'Times New Roman'];
                return true;
            case 27: $this->pos = [(float)$this->i32($o + 8), (float)$this->i32($o + 12)]; // MOVETOEX
                if ($this->path !== null) {
                    $this->path .= 'M' . $this->pt($this->pos);
                }
                return true;
            case 54: // LINETO
                $to = [(float)$this->i32($o + 8), (float)$this->i32($o + 12)];
                $this->draw('M' . $this->pt($this->pos) . 'L' . $this->pt($to), false, true);
                $this->pos = $to;
                return true;
            case 59: $this->path = ''; return true;          // BEGINPATH
            case 60: return true;                             // ENDPATH
            case 61: if ($this->path !== null) { $this->path .= 'Z'; } return true; // CLOSEFIGURE
            case 62: $this->endPath(true, false); return true;  // FILLPATH
            case 63: $this->endPath(true, true); return true;   // STROKEANDFILLPATH
            case 64: $this->endPath(false, true); return true;  // STROKEPATH
            case 2: case 3: case 4: case 5: case 6:
                return $this->poly($type, $o, 4);
            case 85: case 86: case 87: case 88: case 89:
                return $this->poly($type - 83, $o, 2);
            case 7: case 8:
                return $this->polyPoly($type === 8, $o, 4);
            case 90: case 91:
                return $this->polyPoly($type === 91, $o, 2);
            case 43: // RECTANGLE
                [$l, $t, $r, $b] = [$this->i32($o + 8), $this->i32($o + 12), $this->i32($o + 16), $this->i32($o + 20)];
                $this->draw('M' . $this->pt([$l, $t]) . 'L' . $this->pt([$r, $t]) . 'L' . $this->pt([$r, $b]) . 'L' . $this->pt([$l, $b]) . 'Z', true, true);
                return true;
            case 42: // ELLIPSE, as four Bézier quarters so any transform applies
                [$l, $t, $r, $b] = [$this->i32($o + 8), $this->i32($o + 12), $this->i32($o + 16), $this->i32($o + 20)];
                $cx = ($l + $r) / 2; $cy = ($t + $b) / 2; $rx = ($r - $l) / 2; $ry = ($b - $t) / 2; $c = 0.5523;
                $d = 'M' . $this->pt([$cx + $rx, $cy])
                    . 'C' . $this->pt([$cx + $rx, $cy + $c * $ry]) . ' ' . $this->pt([$cx + $c * $rx, $cy + $ry]) . ' ' . $this->pt([$cx, $cy + $ry])
                    . 'C' . $this->pt([$cx - $c * $rx, $cy + $ry]) . ' ' . $this->pt([$cx - $rx, $cy + $c * $ry]) . ' ' . $this->pt([$cx - $rx, $cy])
                    . 'C' . $this->pt([$cx - $rx, $cy - $c * $ry]) . ' ' . $this->pt([$cx - $c * $rx, $cy - $ry]) . ' ' . $this->pt([$cx, $cy - $ry])
                    . 'C' . $this->pt([$cx + $c * $rx, $cy - $ry]) . ' ' . $this->pt([$cx + $rx, $cy - $c * $ry]) . ' ' . $this->pt([$cx + $rx, $cy]) . 'Z';
                $this->draw($d, true, true);
                return true;
            case 68: $this->path = null; return true;          // ABORTPATH
            case 76: // BITBLT: without a bitmap it only paints a background
                return $this->u32($o + 88) === 0; // cbBmiSrc
            case 84: return $this->text($o);  // EXTTEXTOUTW
            default:
                return in_array($type, self::IGNORE, true);
        }
    }

    // ---- shapes --------------------------------------------------------

    /** POLYBEZIER(2) POLYGON(3) POLYLINE(4) POLYBEZIERTO(5) POLYLINETO(6). */
    private function poly(int $kind, int $o, int $bytes): bool
    {
        $n = $this->u32($o + 24);
        $pts = $this->points($o + 28, $n, $bytes);
        if ($pts === null || $n === 0) {
            return $pts !== null;
        }
        $d = '';
        switch ($kind) {
            case 3: case 4:
                $d = 'M' . $this->pt($pts[0]);
                for ($i = 1; $i < $n; $i++) {
                    $d .= 'L' . $this->pt($pts[$i]);
                }
                $this->draw($d . ($kind === 3 ? 'Z' : ''), $kind === 3, true);
                $this->pos = $pts[$n - 1];
                return true;
            case 2:
                $d = 'M' . $this->pt($pts[0]) . $this->beziers(array_slice($pts, 1));
                break;
            case 5:
                $d = ($this->path === null ? 'M' . $this->pt($this->pos) : '') . $this->beziers($pts);
                break;
            case 6:
                $d = $this->path === null ? 'M' . $this->pt($this->pos) : '';
                foreach ($pts as $p) {
                    $d .= 'L' . $this->pt($p);
                }
                break;
        }
        $this->draw($d, false, true);
        $this->pos = $pts[$n - 1];
        return true;
    }

    private function polyPoly(bool $closed, int $o, int $bytes): bool
    {
        $polys = $this->u32($o + 24);
        $total = $this->u32($o + 28);
        if ($polys > 10000 || $total > 200000) {
            return false;
        }
        $counts = [];
        for ($i = 0; $i < $polys; $i++) {
            $counts[] = $this->u32($o + 32 + 4 * $i);
        }
        $pts = $this->points($o + 32 + 4 * $polys, $total, $bytes);
        if ($pts === null) {
            return false;
        }
        $d = '';
        $at = 0;
        foreach ($counts as $c) {
            if ($c < 1) {
                continue;
            }
            $d .= 'M' . $this->pt($pts[$at]);
            for ($i = 1; $i < $c; $i++) {
                $d .= 'L' . $this->pt($pts[$at + $i]);
            }
            $d .= $closed ? 'Z' : '';
            $at += $c;
        }
        $this->draw($d, $closed, true);
        return true;
    }

    private function beziers(array $pts): string
    {
        $d = '';
        for ($i = 0; $i + 2 < count($pts); $i += 3) {
            $d .= 'C' . $this->pt($pts[$i]) . ' ' . $this->pt($pts[$i + 1]) . ' ' . $this->pt($pts[$i + 2]);
        }
        return $d;
    }

    /** Inside a path, the outline only grows; outside, it is drawn at once. */
    private function draw(string $d, bool $fill, bool $stroke): void
    {
        if ($d === '') {
            return;
        }
        if ($this->path !== null) {
            $this->path .= $d;
            return;
        }
        $this->emit($d, $fill, $stroke);
    }

    private function endPath(bool $fill, bool $stroke): void
    {
        $d = $this->path ?? '';
        $this->path = null;
        $this->emit($d, $fill, $stroke);
    }

    private function emit(string $d, bool $fill, bool $stroke): void
    {
        $pen = $this->st['pen'];
        $brush = $this->st['brush'];
        $strokeAttr = $stroke && !$pen['none'];
        $fillAttr = $fill && !$brush['none'];
        if ($d === '' || (!$strokeAttr && !$fillAttr)) {
            return;
        }
        // Attributes at SVG's own defaults (black fill, nonzero, butt caps,
        // mitred joins) are left out: a busy drawing must fit in 20 KB.
        $style = $fillAttr ? ($brush['color'] !== '#000000' ? 'fill="' . $brush['color'] . '"' : '') : 'fill="none"';
        if ($fillAttr && $this->st['fillRule'] === 'evenodd') {
            $style .= ' fill-rule="evenodd"';
        }
        if ($strokeAttr) {
            $w = $pen['cosmetic'] ? 1.0 : $pen['width'] * $this->scale();
            $style .= ' stroke="' . $pen['color'] . '" stroke-width="' . self::num(max($w, 0.6), 2) . '"'
                . ($pen['cap'] !== 'butt' ? ' stroke-linecap="' . $pen['cap'] . '"' : '')
                . ($pen['join'] !== 'miter' ? ' stroke-linejoin="' . $pen['join'] . '"' : '')
                . ($pen['dash'] !== null ? ' stroke-dasharray="' . $pen['dash'] . '"' : '');
        }
        $style = trim($style);
        // Consecutive pieces drawn alike become one path, to stay small.
        $last = count($this->shapes) - 1;
        if ($last >= 0 && $this->shapes[$last]['style'] === $style) {
            $this->shapes[$last]['d'] .= $d;
        } else {
            $this->shapes[] = ['d' => $d, 'style' => $style];
        }
    }

    // ---- text ------------------------------------------------------------

    private function text(int $o): bool
    {
        $gm = $this->u32($o + 24);
        $ref = [(float)$this->i32($o + 36), (float)$this->i32($o + 40)];
        $n = $this->u32($o + 44);
        $off = $this->u32($o + 48);
        if ($n === 0) {
            return true;
        }
        if ($n > 4000 || $o + $off + 2 * $n > $this->len) {
            return false;
        }
        $str = (string)mb_convert_encoding(substr($this->d, $o + $off, 2 * $n), 'UTF-8', 'UTF-16LE');
        $font = $this->st['font'];
        if (stripos($font['face'], 'symbol') !== false) {
            $str = decode_symbol_font($str);
        }
        $str = trim(preg_replace('/[\x00-\x1F]/u', '', $str) ?? '');
        if ($str === '') {
            return true;
        }

        $align = $this->st['align'];
        $at = ($align & 1) ? $this->pos : $ref;   // TA_UPDATECP
        [$x, $y] = $this->apply($this->total(), $at);
        $size = $font['height'] * $this->scale();

        $anchor = match ($align & 6) { 6 => 'middle', 2 => 'end', default => 'start' };
        $baseline = match ($align & 24) { 24 => '', 8 => 'text-after-edge', default => 'text-before-edge' };

        // Glyphs stay upright on the page; only the font's escapement and,
        // in advanced mode, the world transform's own rotation turn them.
        $angle = -$font['esc'] / 10;
        $w = $this->st['world'];
        if ($gm === 2 && ($w[0] * $w[3] - $w[1] * $w[2]) > 0) {
            $angle += rad2deg(atan2($w[1], $w[0]));
        }
        $attrs = 'x="' . self::num($x, $this->places) . '" y="' . self::num($y, $this->places) . '"'
            . ' font-size="' . self::num(max($size, 4), 1) . '"'
            . ' font-family="' . htmlspecialchars($font['face'], ENT_XML1 | ENT_QUOTES) . ', serif"'
            . ' fill="' . $this->st['textColor'] . '"'
            . ($anchor !== 'start' ? ' text-anchor="' . $anchor . '"' : '')
            . ($baseline !== '' ? ' dominant-baseline="' . $baseline . '"' : '')
            . ($font['weight'] >= 600 ? ' font-weight="bold"' : '')
            . ($font['italic'] ? ' font-style="italic"' : '')
            . (abs($angle) > 0.1 ? ' transform="rotate(' . self::num($angle, 1) . ' ' . self::num($x, $this->places) . ' ' . self::num($y, $this->places) . ')"' : '');
        $this->texts[] = '<text ' . $attrs . '>' . htmlspecialchars($str, ENT_XML1 | ENT_QUOTES) . '</text>';
        return true;
    }

    // ---- pens, brushes, fonts ------------------------------------------------

    private function pen(int $style, float $width, string $color, bool $old): array
    {
        $dashes = [1 => '6 3', 2 => '1.5 2', 3 => '6 2 1.5 2', 4 => '6 2 1.5 2 1.5 2'];
        $geometric = ($style & 0x10000) !== 0;
        return [
            'none' => ($style & 0x0F) === self::PS_NULL,
            'color' => $color,
            'width' => $width,
            // A cosmetic pen is one device pixel whatever the transform;
            // the old CREATEPEN's width 0 or 1 means the same.
            'cosmetic' => $old ? $width <= 1 : !$geometric,
            'cap' => match ($style & 0xF00) { 0x100 => 'square', 0x200 => 'butt', default => 'round' },
            'join' => match ($style & 0xF000) { 0x1000 => 'bevel', 0x2000 => 'miter', default => 'round' },
            'dash' => $dashes[$style & 0x0F] ?? null,
        ];
    }

    private function select(int $h): void
    {
        if ($h & 0x80000000) {
            $stock = $h & 0x7FFFFFFF;
            $grey = [0 => '#ffffff', 1 => '#c0c0c0', 2 => '#808080', 3 => '#404040', 4 => '#000000'];
            if (isset($grey[$stock])) {
                $this->st['brush'] = ['none' => false, 'color' => $grey[$stock]];
            } elseif ($stock === 5) {
                $this->st['brush'] = ['none' => true, 'color' => '#ffffff'];
            } elseif ($stock === 6 || $stock === 7) {
                $this->st['pen'] = ['none' => false, 'color' => $stock === 6 ? '#ffffff' : '#000000', 'width' => 0.0, 'cosmetic' => true, 'cap' => 'round', 'join' => 'round', 'dash' => null];
            } elseif ($stock === 8) {
                $this->st['pen']['none'] = true;
            }
            return;
        }
        $obj = $this->objects[$h] ?? null;
        if ($obj === null) {
            return;
        }
        $kind = $obj['kind'];
        unset($obj['kind']);
        $this->st[$kind] = $obj;
    }

    // ---- coordinates ---------------------------------------------------------

    /** Logical units to output pixels: world, then page to device, then device to output. */
    private function total(): array
    {
        $s = $this->st;
        $page = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        if ($s['mapMode'] !== self::MM_TEXT) {
            $sx = $s['winExt'][0] != 0 ? $s['vpExt'][0] / $s['winExt'][0] : 1.0;
            $sy = $s['winExt'][1] != 0 ? $s['vpExt'][1] / $s['winExt'][1] : 1.0;
            if ($s['mapMode'] === self::MM_ISOTROPIC) {
                $m = min(abs($sx), abs($sy));
                $sx = $sx < 0 ? -$m : $m;
                $sy = $sy < 0 ? -$m : $m;
            }
            $page = [$sx, 0.0, 0.0, $sy, $s['vpOrg'][0] - $s['winOrg'][0] * $sx, $s['vpOrg'][1] - $s['winOrg'][1] * $sy];
        } else {
            $page[4] = $s['vpOrg'][0] - $s['winOrg'][0];
            $page[5] = $s['vpOrg'][1] - $s['winOrg'][1];
        }
        return self::mul(self::mul($s['world'], $page), $this->out);
    }

    private function scale(): float
    {
        $m = $this->total();
        return sqrt(abs($m[0] * $m[3] - $m[1] * $m[2]));
    }

    private function pt(array $p): string
    {
        [$x, $y] = $this->apply($this->total(), $p);
        return self::num($x, $this->places) . ',' . self::num($y, $this->places);
    }

    private function apply(array $m, array $p): array
    {
        return [$p[0] * $m[0] + $p[1] * $m[2] + $m[4], $p[0] * $m[1] + $p[1] * $m[3] + $m[5]];
    }

    /** a then b, as affine [a b c d e f] with x' = a x + c y + e. */
    private static function mul(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[1] * $b[2], $a[0] * $b[1] + $a[1] * $b[3],
            $a[2] * $b[0] + $a[3] * $b[2], $a[2] * $b[1] + $a[3] * $b[3],
            $a[4] * $b[0] + $a[5] * $b[2] + $b[4], $a[4] * $b[1] + $a[5] * $b[3] + $b[5],
        ];
    }

    // ---- output ----------------------------------------------------------------

    private function render(float $w, float $h): string
    {
        // Re-emit nothing: points were formatted when read, so a smaller
        // precision means rereading. Cheap enough at these sizes.
        if ($this->places === 0) {
            foreach ($this->shapes as &$s) {
                $s['d'] = (string)preg_replace_callback('/-?\d+\.\d+/', static fn($m) => (string)round((float)$m[0]), $s['d']);
            }
            unset($s);
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '">';
        foreach ($this->shapes as $s) {
            $svg .= '<path d="' . self::compact($s['d']) . '"' . ($s['style'] !== '' ? ' ' . $s['style'] : '') . '/>';
        }
        return $svg . implode('', $this->texts) . '</svg>';
    }

    /**
     * The same path in relative commands with the fewest separators:
     * "M10,20L15,23L17,22" becomes "M10,20l5,3 2-1". Differences are
     * taken between the already-rounded absolute points, so nothing
     * drifts.
     */
    private static function compact(string $d): string
    {
        if (!preg_match_all('/([MLCZ])|(-?\d+(?:\.\d+)?)/', $d, $m, PREG_SET_ORDER)) {
            return $d;
        }
        $out = '';
        $cmd = '';
        $last = '';
        $nums = [];
        $cur = [0.0, 0.0];
        $start = [0.0, 0.0];
        $flush = static function () use (&$out, &$cmd, &$last, &$nums, &$cur, &$start): void {
            if ($cmd === 'Z') {
                $out .= 'z';
                $cur = $start;
                $last = 'z';
                return;
            }
            $per = $cmd === 'C' ? 6 : 2;
            for ($i = 0; $i + $per <= count($nums); $i += $per) {
                $chunk = array_slice($nums, $i, $per);
                if ($cmd === 'M') {
                    $out .= 'M' . self::fmt($chunk[0]) . self::sep(self::fmt($chunk[1])) . self::fmt($chunk[1]);
                    $cur = $start = [$chunk[0], $chunk[1]];
                    $last = 'M';
                    continue;
                }
                $rel = [];
                foreach ($chunk as $k => $v) {
                    $rel[] = self::fmt($v - $cur[$k % 2]);
                }
                $letter = strtolower($cmd);
                $piece = '';
                foreach ($rel as $j => $r) {
                    $piece .= ($j === 0 ? '' : self::sep($r)) . $r;
                }
                $out .= ($last === $letter ? self::sep($rel[0]) : $letter) . $piece;
                $last = $letter;
                $cur = [$chunk[$per - 2], $chunk[$per - 1]];
            }
        };
        foreach ($m as $t) {
            if (($t[1] ?? '') !== '') {
                if ($cmd !== '') {
                    $flush();
                }
                $cmd = $t[1];
                $nums = [];
                if ($cmd === 'Z') {
                    $flush();
                    $cmd = '';
                }
            } else {
                $nums[] = (float)$t[2];
            }
        }
        if ($cmd !== '') {
            $flush();
        }
        return $out;
    }

    private static function fmt(float $v): string
    {
        $s = rtrim(rtrim(number_format(round($v, 1), 1, '.', ''), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }

    /** A space between two numbers, unless the second one's minus sign separates them. */
    private static function sep(string $next): string
    {
        return str_starts_with($next, '-') ? '' : ' ';
    }

    private static function num(float $v, int $places): string
    {
        $s = number_format($v, $places, '.', '');
        if ($places > 0) {
            $s = rtrim(rtrim($s, '0'), '.');
        }
        return $s === '-0' ? '0' : $s;
    }

    // ---- reading -----------------------------------------------------------------

    private function u32(int $o): int
    {
        return $o + 4 <= $this->len ? unpack('V', $this->d, $o)[1] : 0;
    }

    private function i32(int $o): int
    {
        return $o + 4 <= $this->len ? unpack('l', $this->d, $o)[1] : 0;
    }

    private function xform(int $o): array
    {
        $f = unpack('g6', $this->d, $o);
        return array_map('floatval', array_values($f));
    }

    private function color(int $o): string
    {
        return sprintf('#%02x%02x%02x', ord($this->d[$o] ?? "\0"), ord($this->d[$o + 1] ?? "\0"), ord($this->d[$o + 2] ?? "\0"));
    }

    private function utf16(int $o, int $chars): string
    {
        $raw = substr($this->d, $o, $chars * 2);
        $s = (string)mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
        $z = strpos($s, "\0");
        return trim($z === false ? $s : substr($s, 0, $z));
    }

    /** @return array<int,array{0:float,1:float}>|null */
    private function points(int $o, int $n, int $bytes): ?array
    {
        if ($n > 200000 || $o + $n * 2 * $bytes > $this->len) {
            return null;
        }
        $fmt = $bytes === 2 ? 's' : 'l';
        $pts = [];
        $vals = $n > 0 ? array_values(unpack($fmt . ($n * 2), $this->d, $o)) : [];
        for ($i = 0; $i < $n; $i++) {
            $pts[] = [(float)$vals[2 * $i], (float)$vals[2 * $i + 1]];
        }
        return $pts;
    }
}
