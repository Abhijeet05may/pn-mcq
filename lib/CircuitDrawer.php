<?php

/**
 * Draws a circuit from a description, with textbook (NCERT) symbols.
 *
 * A model asked for SVG coordinates places wires and components loosely:
 * resistors drawn as boxes, a cell beside its wire instead of in it,
 * labels on top of zigzags. So for a circuit the model only says what is
 * joined to what, on a grid, and the drawing is made here:
 *
 *   [{"kind":"resistor","from":[1,0],"to":[3,0],"label":"R₁"},
 *    {"kind":"wire","from":[3,0],"to":[3,2]},
 *    {"kind":"cell","from":[2,2],"to":[1,2],"label":"12 V"},   // + faces "from"
 *    {"kind":"terminal","at":[0,1],"label":"A"}, ...]
 *
 * Every piece joins two grid points in one row or one column. A
 * description that leaves a wire hanging, runs a wire through a
 * component, or lays one piece over another is refused, not guessed at.
 */

declare(strict_types=1);

final class CircuitDrawer
{
    private const STEP = 70;       // grid step, in SVG units
    private const MARGIN = 45;     // room for labels and terminals round the edge
    private const MAX_COL = 8;
    private const MAX_ROW = 6;

    /** How far each symbol reaches either side of its wire, so labels sit just clear of it. */
    private const REACH = [
        'resistor' => 7, 'rheostat' => 15, 'capacitor' => 12, 'cell' => 13, 'battery' => 13, 'inductor' => 5,
        'bulb' => 10, 'ammeter' => 12, 'voltmeter' => 12, 'galvanometer' => 12, 'switch' => 12, 'switch_closed' => 3,
    ];

    /** Components and how long their symbol is along the wire. */
    private const LENGTH = [
        'resistor' => 36, 'rheostat' => 36, 'capacitor' => 6, 'cell' => 6, 'battery' => 18, 'inductor' => 32,
        'bulb' => 20, 'ammeter' => 24, 'voltmeter' => 24, 'galvanometer' => 24, 'switch' => 26, 'switch_closed' => 26,
    ];

    /**
     * The drawing, or null with the reason in $error.
     *
     * @param mixed $spec the description, decoded, or a JSON string of it ({"circuit":[...]} or the bare list)
     */
    public static function render(mixed $spec, ?string &$error = null): ?string
    {
        if (is_string($spec)) {
            $spec = json_decode(trim($spec), true);
        }
        if (is_array($spec) && isset($spec['circuit'])) {
            $spec = $spec['circuit'];
        }
        if (!is_array($spec) || !$spec || !array_is_list($spec) || count($spec) > 60) {
            $error = 'not a circuit description';
            return null;
        }

        $pieces = [];
        $terminals = [];
        foreach ($spec as $i => $el) {
            $kind = is_array($el) ? (string)($el['kind'] ?? '') : '';
            $label = is_array($el) && is_scalar($el['label'] ?? null) ? mb_substr(SvgSanitizer::latexToText((string)$el['label']), 0, 30) : '';
            if ($kind === 'terminal') {
                $at = self::point($el['at'] ?? null);
                if ($at === null) {
                    $error = 'terminal ' . ($i + 1) . ' has no grid point';
                    return null;
                }
                $terminals[] = ['at' => $at, 'label' => $label];
                continue;
            }
            if ($kind !== 'wire' && !isset(self::LENGTH[$kind])) {
                $error = 'piece ' . ($i + 1) . ' is an unknown kind "' . mb_substr($kind, 0, 20) . '"';
                return null;
            }
            $a = self::point($el['from'] ?? null);
            $b = self::point($el['to'] ?? null);
            if ($a === null || $b === null || $a === $b || ($a[0] !== $b[0] && $a[1] !== $b[1])) {
                $error = 'piece ' . ($i + 1) . ' (' . $kind . ') does not join two points in one row or column';
                return null;
            }
            $side = (string)($el['label_side'] ?? '');
            $pieces[] = ['kind' => $kind, 'a' => $a, 'b' => $b, 'label' => $label, 'flip' => in_array($side, ['below', 'left'], true)];
        }
        if (!$pieces) {
            $error = 'no wires or components';
            return null;
        }

        // How many piece ends meet at each point, and which points lie inside a piece.
        $ends = [];
        $inside = [];
        foreach ($pieces as $n => $p) {
            foreach ([$p['a'], $p['b']] as $pt) {
                $ends[self::key($pt)] = ($ends[self::key($pt)] ?? 0) + 1;
            }
            foreach (self::interior($p) as $pt) {
                $inside[self::key($pt)][] = $n;
            }
        }
        // Two pieces on top of each other share a stretch of line.
        foreach ($pieces as $i => $p) {
            foreach ($pieces as $j => $q) {
                if ($j > $i && self::overlap($p, $q)) {
                    $error = 'pieces ' . ($i + 1) . ' and ' . ($j + 1) . ' lie on top of each other';
                    return null;
                }
            }
        }
        $isTerminal = [];
        foreach ($terminals as $t) {
            $isTerminal[self::key($t['at'])] = true;
        }
        $dots = [];
        foreach ($ends as $k => $count) {
            $through = $inside[$k] ?? [];
            foreach ($through as $n) {
                if ($pieces[$n]['kind'] !== 'wire') {
                    $error = 'a wire meets the middle of a ' . $pieces[$n]['kind'] . ' instead of its end';
                    return null;
                }
            }
            $degree = $count + 2 * count($through);
            if ($degree === 1 && !isset($isTerminal[$k])) {
                $error = 'a wire ends in mid-air at ' . str_replace(',', ', ', $k);
                return null;
            }
            if ($degree >= 3) {
                $dots[$k] = true;
            }
        }
        foreach ($terminals as $t) {
            if (!isset($ends[self::key($t['at'])]) && !isset($inside[self::key($t['at'])])) {
                $error = 'terminal ' . ($t['label'] ?: '') . ' is not joined to anything';
                return null;
            }
        }

        // ---- drawing -------------------------------------------------------
        $maxC = 0;
        $maxR = 0;
        foreach ($pieces as $p) {
            $maxC = max($maxC, $p['a'][0], $p['b'][0]);
            $maxR = max($maxR, $p['a'][1], $p['b'][1]);
        }
        $w = 2 * self::MARGIN + $maxC * self::STEP;
        $h = 2 * self::MARGIN + $maxR * self::STEP;

        // Labels go on their asked-for side unless that would touch a wire,
        // a symbol, a terminal or another label; then on the other side.
        $obstacles = [];
        foreach ($pieces as $p) {
            $obstacles = array_merge($obstacles, self::pieceBoxes($p));
        }
        foreach ($terminals as $t) {
            [$x, $y] = self::xy($t['at']);
            $obstacles[] = [$x - 5, $y - 5, $x + 5, $y + 5];
            $obstacles[] = self::terminalLabel($t, $pieces)['box'] ?? [0, 0, 0, 0];
        }
        $placed = [];
        foreach ($pieces as $n => $p) {
            if ($p['label'] === '') {
                continue;
            }
            $choices = [self::labelAt($p, $p['flip']), self::labelAt($p, !$p['flip'])];
            $pick = $choices[0];
            foreach ($choices as $c) {
                if (!self::hits($c['box'], array_merge($obstacles, $placed))) {
                    $pick = $c;
                    break;
                }
            }
            $pieces[$n]['at'] = $pick;
            $placed[] = $pick['box'];
        }

        $out = [];
        foreach ($pieces as $p) {
            $out[] = self::piece($p);
        }
        foreach (array_keys($dots) as $k) {
            [$x, $y] = self::xy(array_map('intval', explode(',', $k)));
            $out[] = '<circle cx="' . $x . '" cy="' . $y . '" r="3.5" fill="#000"/>';
        }
        foreach ($terminals as $t) {
            $out[] = self::terminal($t, $pieces);
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '">'
             . '<defs><marker id="arrow" markerWidth="8" markerHeight="8" refX="6" refY="3" orient="auto"><path d="M0,0 L6,3 L0,6 z" fill="#000"/></marker></defs>'
             . '<g fill="none" stroke="#000" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . implode('', $out) . '</g></svg>';
        return SvgSanitizer::clean($svg);
    }

    /** @return array{0:int,1:int}|null */
    private static function point(mixed $p): ?array
    {
        if (!is_array($p) || count($p) !== 2 || !is_numeric($p[0] ?? null) || !is_numeric($p[1] ?? null)) {
            return null;
        }
        $c = (int)$p[0];
        $r = (int)$p[1];
        return $c >= 0 && $c <= self::MAX_COL && $r >= 0 && $r <= self::MAX_ROW && (float)$p[0] == $c && (float)$p[1] == $r ? [$c, $r] : null;
    }

    private static function key(array $pt): string
    {
        return $pt[0] . ',' . $pt[1];
    }

    /** @return array{0:float,1:float} */
    private static function xy(array $pt): array
    {
        return [self::MARGIN + $pt[0] * self::STEP, self::MARGIN + $pt[1] * self::STEP];
    }

    /** Grid points strictly between a piece's ends. */
    private static function interior(array $p): array
    {
        $out = [];
        [$ac, $ar] = $p['a'];
        [$bc, $br] = $p['b'];
        if ($ar === $br) {
            for ($c = min($ac, $bc) + 1; $c < max($ac, $bc); $c++) $out[] = [$c, $ar];
        } else {
            for ($r = min($ar, $br) + 1; $r < max($ar, $br); $r++) $out[] = [$ac, $r];
        }
        return $out;
    }

    private static function overlap(array $p, array $q): bool
    {
        $horizontal = static fn($s) => $s['a'][1] === $s['b'][1];
        if ($horizontal($p) !== $horizontal($q)) {
            return false;
        }
        $line = $horizontal($p) ? 1 : 0;
        $along = 1 - $line;
        if ($p['a'][$line] !== $q['a'][$line]) {
            return false;
        }
        $p1 = min($p['a'][$along], $p['b'][$along]);
        $p2 = max($p['a'][$along], $p['b'][$along]);
        $q1 = min($q['a'][$along], $q['b'][$along]);
        $q2 = max($q['a'][$along], $q['b'][$along]);
        return min($p2, $q2) - max($p1, $q1) > 0;
    }

    private static function text(float $x, float $y, string $s, string $anchor): string
    {
        return '<text x="' . round($x, 1) . '" y="' . round($y, 1) . '" font-family="sans-serif" font-size="14" fill="#000" stroke="none" text-anchor="'
            . $anchor . '">' . htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</text>';
    }

    /** A wire, or a component in the middle of its piece with wire either side, and its label. */
    private static function piece(array $p): string
    {
        [$x1, $y1] = self::xy($p['a']);
        [$x2, $y2] = self::xy($p['b']);
        if ($p['kind'] === 'wire') {
            return '<line x1="' . $x1 . '" y1="' . $y1 . '" x2="' . $x2 . '" y2="' . $y2 . '"/>';
        }
        $len = hypot($x2 - $x1, $y2 - $y1);
        $half = self::LENGTH[$p['kind']] / 2;
        $ux = ($x2 - $x1) / $len;
        $uy = ($y2 - $y1) / $len;
        $cx = ($x1 + $x2) / 2;
        $cy = ($y1 + $y2) / 2;
        $out = '<line x1="' . $x1 . '" y1="' . $y1 . '" x2="' . round($cx - $ux * $half, 1) . '" y2="' . round($cy - $uy * $half, 1) . '"/>'
             . '<line x1="' . round($cx + $ux * $half, 1) . '" y1="' . round($cy + $uy * $half, 1) . '" x2="' . $x2 . '" y2="' . $y2 . '"/>';
        // The symbol is drawn along +x round the origin, then turned to lie
        // along the piece, so "from" is always on its left (a cell's + side).
        $angle = (int)round(rad2deg(atan2($uy, $ux)));
        $out .= '<g transform="translate(' . round($cx, 1) . ' ' . round($cy, 1) . ') rotate(' . $angle . ')">' . self::symbol($p['kind']) . '</g>';
        // A meter's letter stays upright whichever way its wire runs.
        $meter = ['ammeter' => 'A', 'voltmeter' => 'V', 'galvanometer' => 'G'][$p['kind']] ?? null;
        if ($meter !== null) {
            $out .= '<text x="' . round($cx, 1) . '" y="' . round($cy + 5, 1) . '" font-family="sans-serif" font-size="13" font-weight="bold" fill="#000" stroke="none" text-anchor="middle">'
                . $meter . '</text>';
        }

        if ($p['label'] !== '') {
            $at = $p['at'] ?? self::labelAt($p, $p['flip']);
            $out .= self::text($at['x'], $at['y'], $p['label'], $at['anchor']);
        }
        return $out;
    }

    /** Where a piece's label goes on one side, and the box it takes. */
    private static function labelAt(array $p, bool $flip): array
    {
        [$x1, $y1] = self::xy($p['a']);
        [$x2, $y2] = self::xy($p['b']);
        $cx = ($x1 + $x2) / 2;
        $cy = ($y1 + $y2) / 2;
        $reach = self::REACH[$p['kind']] ?? 2;
        if ($y1 === $y2) {
            // Baseline below the symbol leaves room for the letters' height above it.
            $at = ['x' => $cx, 'y' => $flip ? $cy + $reach + 18 : $cy - $reach - 8, 'anchor' => 'middle'];
        } else {
            $at = ['x' => $flip ? $cx - $reach - 8 : $cx + $reach + 8, 'y' => $cy + 5, 'anchor' => $flip ? 'end' : 'start'];
        }
        return $at + ['box' => self::textBox($at['x'], $at['y'], $p['label'], $at['anchor'])];
    }

    /** The rough box a 14-unit label takes (about 8.5 units a character, 11 tall), with 4 units of air at the sides. */
    private static function textBox(float $x, float $y, string $s, string $anchor): array
    {
        $wide = 8.5 * max(1, mb_strlen($s));
        $left = match ($anchor) { 'middle' => $x - $wide / 2, 'end' => $x - $wide, default => $x };
        return [$left - 4, $y - 13, $left + $wide + 4, $y + 4];
    }

    /** The boxes a piece's wire and symbol take. */
    private static function pieceBoxes(array $p): array
    {
        [$x1, $y1] = self::xy($p['a']);
        [$x2, $y2] = self::xy($p['b']);
        $boxes = [[min($x1, $x2) - 2, min($y1, $y2) - 2, max($x1, $x2) + 2, max($y1, $y2) + 2]];
        if ($p['kind'] !== 'wire') {
            $cx = ($x1 + $x2) / 2;
            $cy = ($y1 + $y2) / 2;
            $half = self::LENGTH[$p['kind']] / 2;
            $reach = self::REACH[$p['kind']];
            $boxes[] = $y1 === $y2 ? [$cx - $half, $cy - $reach, $cx + $half, $cy + $reach] : [$cx - $reach, $cy - $half, $cx + $reach, $cy + $half];
        }
        return $boxes;
    }

    private static function hits(array $box, array $others): bool
    {
        foreach ($others as $o) {
            if ($box[0] < $o[2] && $o[0] < $box[2] && $box[1] < $o[3] && $o[1] < $box[3]) {
                return true;
            }
        }
        return false;
    }

    /** One component's symbol, along +x, centred on the origin. */
    private static function symbol(string $kind): string
    {
        $zigzag = '<path d="M-18,0 l3,-6 l6,12 l6,-12 l6,12 l6,-12 l6,12 l3,-6"/>';
        // The letter inside is drawn upright by piece(), outside the turn.
        $meter = static fn(string $l) => '<circle cx="0" cy="0" r="12" fill="#fff"/>';
        return match ($kind) {
            'resistor'     => $zigzag,
            'rheostat'     => $zigzag . '<line x1="-14" y1="12" x2="14" y2="-14" marker-end="url(#arrow)"/>',
            // + is the long thin plate, on the "from" side.
            'cell'         => '<line x1="-3" y1="-13" x2="-3" y2="13"/><line x1="3" y1="-7" x2="3" y2="7" stroke-width="4"/>',
            'battery'      => '<line x1="-9" y1="-13" x2="-9" y2="13"/><line x1="-3" y1="-7" x2="-3" y2="7" stroke-width="4"/>'
                            . '<line x1="3" y1="-13" x2="3" y2="13"/><line x1="9" y1="-7" x2="9" y2="7" stroke-width="4"/>',
            'capacitor'    => '<line x1="-3" y1="-12" x2="-3" y2="12"/><line x1="3" y1="-12" x2="3" y2="12"/>',
            'inductor'     => '<path d="M-16,0 a4,4 0 0 1 8,0 a4,4 0 0 1 8,0 a4,4 0 0 1 8,0 a4,4 0 0 1 8,0"/>',
            'bulb'         => '<circle cx="0" cy="0" r="10" fill="#fff"/><line x1="-7" y1="-7" x2="7" y2="7"/><line x1="-7" y1="7" x2="7" y2="-7"/>',
            'ammeter'      => $meter('A'),
            'voltmeter'    => $meter('V'),
            'galvanometer' => $meter('G'),
            'switch'       => '<circle cx="-13" cy="0" r="2" fill="#000"/><circle cx="13" cy="0" r="2" fill="#000"/><line x1="-13" y1="0" x2="11" y2="-11"/>',
            'switch_closed'=> '<circle cx="-13" cy="0" r="2" fill="#000"/><circle cx="13" cy="0" r="2" fill="#000"/><line x1="-13" y1="0" x2="13" y2="0"/>',
            default        => '',
        };
    }

    /** A terminal's label, on the side away from the wires that meet it; [] when it has none. */
    private static function terminalLabel(array $t, array $pieces): array
    {
        if ($t['label'] === '') {
            return [];
        }
        [$x, $y] = self::xy($t['at']);
        $dx = 0;
        $dy = 0;
        foreach ($pieces as $p) {
            foreach ([[$p['a'], $p['b']], [$p['b'], $p['a']]] as [$here, $there]) {
                if ($here === $t['at']) {
                    $dx += $there[0] <=> $here[0];
                    $dy += $there[1] <=> $here[1];
                }
            }
        }
        $at = $dx !== 0 || $dy === 0
            ? ['x' => $dx > 0 ? $x - 12 : $x + 12, 'y' => $y + 5, 'anchor' => $dx > 0 ? 'end' : 'start']
            : ['x' => $x, 'y' => $dy > 0 ? $y - 12 : $y + 22, 'anchor' => 'middle'];
        return $at + ['box' => self::textBox($at['x'], $at['y'], $t['label'], $at['anchor'])];
    }

    /** A terminal dot and its label. */
    private static function terminal(array $t, array $pieces): string
    {
        [$x, $y] = self::xy($t['at']);
        $out = '<circle cx="' . $x . '" cy="' . $y . '" r="4" fill="#000"/>';
        $at = self::terminalLabel($t, $pieces);
        if ($at) {
            $out .= self::text($at['x'], $at['y'], $t['label'], $at['anchor']);
        }
        return $out;
    }
}
