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
 * Every piece is a straight line between two grid points: along a row,
 * down a column, or slanting (a Wheatstone bridge drawn as a diamond). A
 * description that leaves a wire hanging, runs a wire into the middle of
 * a component, lays one piece over another or lets two cross away from a
 * grid point is refused with the reason, not guessed at.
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
        'resistance_wire' => 3,
    ];

    /**
     * Components and how long their symbol is along the wire. A resistance
     * wire (potentiometer, metre bridge) is its whole piece, drawn thick.
     */
    private const LENGTH = [
        'resistor' => 36, 'rheostat' => 36, 'capacitor' => 6, 'cell' => 6, 'battery' => 18, 'inductor' => 32,
        'bulb' => 20, 'ammeter' => 24, 'voltmeter' => 24, 'galvanometer' => 24, 'switch' => 26, 'switch_closed' => 26,
        'resistance_wire' => 0,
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
            if (!self::isConductor($kind) && !isset(self::LENGTH[$kind])) {
                $error = 'piece ' . ($i + 1) . ' is an unknown kind "' . mb_substr($kind, 0, 20) . '"';
                return null;
            }
            // The unit in a label says what the part is, whatever kind was written:
            // "3 μF" on a "resistor" is a capacitor.
            if (in_array($kind, ['resistor', 'capacitor', 'inductor'], true)) {
                $kind = match (true) {
                    preg_match('/\d\s*[μunpm]?F\b/u', $label) === 1 => 'capacitor',
                    preg_match('/\d\s*[μm]?H\b/u', $label) === 1     => 'inductor',
                    preg_match('/Ω|ohm/iu', $label) === 1             => 'resistor',
                    default                                          => $kind,
                };
            }
            $a = self::point($el['from'] ?? null);
            $b = self::point($el['to'] ?? null);
            // A wire from a point to itself is no wire at all.
            if ($kind === 'wire' && $a !== null && $a === $b) {
                continue;
            }
            if ($a === null || $b === null || $a === $b) {
                $error = 'piece ' . ($i + 1) . ' (' . $kind . ') does not join two different grid points (whole or half numbers, columns 0 to '
                    . self::MAX_COL . ', rows 0 to ' . self::MAX_ROW . '): from ' . json_encode($el['from'] ?? null) . ' to ' . json_encode($el['to'] ?? null);
                return null;
            }
            // A symbol needs room, with some wire showing either side of it.
            if (!self::isConductor($kind) && hypot(...self::xyDelta($a, $b)) < self::LENGTH[$kind] + 14) {
                $error = 'piece ' . ($i + 1) . ' (' . $kind . ') is too short for its symbol: make it at least one whole grid step long';
                return null;
            }
            // The meter's own letter is drawn inside it; a label repeating it is noise.
            if (in_array($kind, ['ammeter', 'voltmeter', 'galvanometer'], true) && in_array(strtoupper(trim($label)), ['A', 'V', 'G'], true)) {
                $label = '';
            }
            $side = (string)($el['label_side'] ?? '');
            $pieces[] = ['kind' => $kind, 'a' => $a, 'b' => $b, 'label' => $label, 'flip' => in_array($side, ['below', 'left'], true)];
        }
        if (!$pieces) {
            $error = 'no wires or components';
            return null;
        }
        $error = self::tidy($pieces, $terminals);
        if ($error !== null) {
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
        // Two pieces on top of each other share a stretch of line; two that
        // cross away from a grid point look joined when they are not.
        foreach ($pieces as $i => $p) {
            foreach ($pieces as $j => $q) {
                if ($j <= $i) {
                    continue;
                }
                if (self::overlap($p, $q)) {
                    $error = self::describe($p) . ' and ' . self::describe($q) . ' lie on top of each other; give each its own stretch';
                    return null;
                }
                if (self::cross($p, $q)) {
                    // Said so it can be acted on: which two, and a way round.
                    $mover = self::isConductor($p['kind']) || in_array($p['kind'], ['cell', 'battery'], true) ? $p : $q;
                    $below = intdiv(max(array_merge(array_column(array_column($pieces, 'a'), 1), array_column(array_column($pieces, 'b'), 1))), 2) + 1;
                    $error = self::describe($p) . ' and ' . self::describe($q) . ' cross each other between grid points. Route one of them round the outside instead:'
                        . ' for example put the ' . $mover['kind'] . ' on row ' . $below . ', below everything else, and join its two ends to where they belong with wires down the sides';
                    return null;
                }
            }
        }
        $isTerminal = [];
        foreach ($terminals as $t) {
            $isTerminal[self::key($t['at'])] = true;
        }
        // A jockey's tip touches a resistance wire (or resistor) anywhere
        // along it; that is the one end allowed in the middle of a component.
        $tips = [];
        foreach ($pieces as $p) {
            if ($p['kind'] === 'jockey') {
                $tips[self::key($p['b'])] = ($tips[self::key($p['b'])] ?? 0) + 1;
                $onWire = false;
                foreach ($pieces as $q) {
                    if (in_array($q['kind'], ['resistance_wire', 'resistor', 'rheostat'], true)
                        && ($q['a'] === $p['b'] || $q['b'] === $p['b'] || in_array($p['b'], self::interior($q), true))) {
                        $onWire = true;
                    }
                }
                if (!$onWire) {
                    $error = 'a jockey must end ("to") on a point of a resistance wire, at [' . self::shown(self::key($p['b'])) . '] there is none';
                    return null;
                }
            }
        }
        $dots = [];
        foreach ($ends as $k => $count) {
            $through = $inside[$k] ?? [];
            foreach ($through as $n) {
                $isTip = isset($tips[$k]) && $tips[$k] === $count && in_array($pieces[$n]['kind'], ['resistance_wire', 'resistor', 'rheostat'], true);
                if ($pieces[$n]['kind'] !== 'wire' && !$isTip) {
                    $error = 'a wire meets the middle of a ' . $pieces[$n]['kind'] . ' instead of its end (only a jockey may touch a resistance wire part-way)';
                    return null;
                }
            }
            $degree = $count + 2 * count($through);
            if ($degree === 1 && !isset($isTerminal[$k])) {
                $loose = '';
                foreach ($pieces as $p) {
                    if (self::key($p['a']) === $k || self::key($p['b']) === $k) {
                        $loose = self::describe($p);
                    }
                }
                $error = 'the end of ' . $loose . ' at [' . self::shown($k) . '] is joined to nothing: connect it to the point it belongs to, or make it a terminal';
                return null;
            }
            // A jockey's tip is shown by its arrowhead, not a dot.
            if ($degree >= 3 && !isset($tips[$k])) {
                $dots[$k] = true;
            }
        }

        $short = self::shorted($pieces, $ends);
        if ($short !== null) {
            $error = $short;
            return null;
        }
        foreach ($terminals as $t) {
            if (!isset($ends[self::key($t['at'])]) && !isset($inside[self::key($t['at'])])) {
                $error = 'terminal ' . ($t['label'] ?: '') . ' is not joined to anything';
                return null;
            }
        }

        // ---- drawing -------------------------------------------------------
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
        // The frame holds everything drawn, labels included, so none is cut
        // off at an edge, with 10 units of air round it.
        $x0 = $y0 = PHP_FLOAT_MAX;
        $x1 = $y1 = -PHP_FLOAT_MAX;
        foreach (array_merge($obstacles, $placed) as $b) {
            if ($b === [0, 0, 0, 0]) continue;
            $x0 = min($x0, $b[0]);
            $y0 = min($y0, $b[1]);
            $x1 = max($x1, $b[2]);
            $y1 = max($y1, $b[3]);
        }
        $x0 = floor($x0 - 10);
        $y0 = floor($y0 - 10);
        $w = (int)ceil($x1 + 10 - $x0);
        $h = (int)ceil($y1 + 10 - $y0);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="' . $x0 . ' ' . $y0 . ' ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '">'
             . '<defs><marker id="arrow" markerWidth="8" markerHeight="8" refX="6" refY="3" orient="auto"><path d="M0,0 L6,3 L0,6 z" fill="#000"/></marker></defs>'
             . '<g fill="none" stroke="#000" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . implode('', $out) . '</g></svg>';
        return SvgSanitizer::clean($svg);
    }

    /** "the cell "24 V" from [6, 1] to [0, 1]", as the model wrote it. */
    private static function describe(array $p): string
    {
        return 'the ' . $p['kind'] . ($p['label'] !== '' ? ' "' . $p['label'] . '"' : '')
            . ' from [' . self::shown(self::key($p['a'])) . '] to [' . self::shown(self::key($p['b'])) . ']';
    }

    /** Plain conductors: a wire, and a jockey's contact. They carry no symbol. */
    private static function isConductor(string $kind): bool
    {
        return $kind === 'wire' || $kind === 'jockey';
    }

    /**
     * A part whose two ends are joined by wire alone is shorted out: it can
     * do nothing in the circuit, which a question never means. The usual
     * cause is a wire taken to the wrong place (a voltmeter's return wire
     * dropped onto the main wire beside the part it should be across).
     */
    private static function shorted(array $pieces, array $ends): ?string
    {
        $parent = [];
        $find = static function (string $k) use (&$parent, &$find): string {
            if (!isset($parent[$k]) || $parent[$k] === $k) {
                return $parent[$k] = $k;
            }
            return $parent[$k] = $find($parent[$k]);
        };
        $join = static function (string $a, string $b) use (&$parent, $find): void {
            $parent[$find($a)] = $find($b);
        };
        foreach ($pieces as $p) {
            if (!self::isConductor($p['kind'])) {
                continue;
            }
            $a = self::key($p['a']);
            $join($a, self::key($p['b']));
            // Another piece ending part-way along a wire is joined to it there.
            foreach (self::interior($p) as $pt) {
                if (isset($ends[self::key($pt)])) {
                    $join($a, self::key($pt));
                }
            }
        }
        foreach ($pieces as $p) {
            if (self::isConductor($p['kind']) || in_array($p['kind'], ['switch', 'switch_closed'], true)) {
                continue;
            }
            if ($find(self::key($p['a'])) === $find(self::key($p['b']))) {
                return 'the ' . $p['kind'] . ($p['label'] !== '' ? ' "' . $p['label'] . '"' : '') . ' is shorted: its two ends are joined by wire alone, so it does nothing.'
                    . ' A part that measures or is across another must be its own branch from one end of that part to the other';
            }
        }
        return null;
    }

    /**
     * Mend what a model gets wrong in the writing but not in the meaning,
     * then check the size. Nothing here changes what is joined to what:
     *  - the whole drawing is moved so its smallest column and row are 0
     *    (a model routing a wire "above" the top writes row -2);
     *  - a wire laid along a component's own stretch is that component's
     *    wire: the shared part of the wire goes;
     *  - a wire laid over another wire keeps only the part not already drawn.
     * Two components on one stretch are a real muddle and are refused later.
     *
     * @return string|null the reason it cannot be drawn
     */
    private static function tidy(array &$pieces, array &$terminals): ?string
    {
        $points = [];
        foreach ($pieces as $p) {
            $points[] = $p['a'];
            $points[] = $p['b'];
        }
        foreach ($terminals as $t) {
            $points[] = $t['at'];
        }
        $minC = min(array_column($points, 0));
        $minR = min(array_column($points, 1));
        $move = static fn(array $pt) => [$pt[0] - $minC, $pt[1] - $minR];
        foreach ($pieces as &$p) {
            $p['a'] = $move($p['a']);
            $p['b'] = $move($p['b']);
        }
        unset($p);
        foreach ($terminals as &$t) {
            $t['at'] = $move($t['at']);
        }
        unset($t);
        foreach (array_merge(array_column($pieces, 'a'), array_column($pieces, 'b'), array_column($terminals, 'at')) as $pt) {
            if ($pt[0] > 2 * self::MAX_COL || $pt[1] > 2 * self::MAX_ROW) {
                return 'the circuit is bigger than ' . self::MAX_COL . ' columns by ' . self::MAX_ROW . ' rows';
            }
        }

        // Wires: the parts not already covered by a component or an earlier wire.
        $kept = array_values(array_filter($pieces, static fn($p) => $p['kind'] !== 'wire'));
        foreach ($pieces as $p) {
            if ($p['kind'] !== 'wire') {
                continue;
            }
            $bits = [$p];
            foreach ($kept as $q) {
                $next = [];
                foreach ($bits as $b) {
                    array_push($next, ...self::subtract($b, $q));
                }
                $bits = $next;
            }
            array_push($kept, ...$bits);
        }
        if (!$kept) {
            return 'no wires or components';
        }
        $pieces = $kept;
        return null;
    }

    /**
     * Wire $w without the stretch it shares with $q (when they lie on one
     * line): none, one or two pieces of wire.
     */
    private static function subtract(array $w, array $q): array
    {
        if (!self::overlap($w, $q)) {
            return [$w];
        }
        $axis = abs($w['b'][0] - $w['a'][0]) >= abs($w['b'][1] - $w['a'][1]) ? 0 : 1;
        $at = static function (int $v) use ($w, $axis): array {
            // The lattice point on $w's line at this coordinate along its axis.
            $other = 1 - $axis;
            $pt = [];
            $pt[$axis] = $v;
            $pt[$other] = $w['a'][$other] + intdiv(($v - $w['a'][$axis]) * ($w['b'][$other] - $w['a'][$other]), $w['b'][$axis] - $w['a'][$axis]);
            ksort($pt);
            return $pt;
        };
        $w1 = min($w['a'][$axis], $w['b'][$axis]);
        $w2 = max($w['a'][$axis], $w['b'][$axis]);
        $q1 = min($q['a'][$axis], $q['b'][$axis]);
        $q2 = max($q['a'][$axis], $q['b'][$axis]);
        $out = [];
        if ($q1 > $w1) {
            $out[] = ['a' => $at($w1), 'b' => $at($q1)] + $w;
        }
        if ($q2 < $w2) {
            $out[] = ['a' => $at($q2), 'b' => $at($w2)] + $w;
        }
        return $out;
    }

    /**
     * A grid point, kept in half steps so a model's "1.5" is a point like
     * any other: [1.5, 2] is stored as [3, 4]. Out-of-range values are
     * allowed here and moved into the grid by tidy().
     *
     * @return array{0:int,1:int}|null
     */
    private static function point(mixed $p): ?array
    {
        if (!is_array($p) || count($p) !== 2 || !is_numeric($p[0] ?? null) || !is_numeric($p[1] ?? null)) {
            return null;
        }
        $c2 = 2 * (float)$p[0];
        $r2 = 2 * (float)$p[1];
        if (abs($c2 - round($c2)) > 1e-6 || abs($r2 - round($r2)) > 1e-6 || abs($c2) > 60 || abs($r2) > 60) {
            return null;
        }
        return [(int)round($c2), (int)round($r2)];
    }

    private static function key(array $pt): string
    {
        return $pt[0] . ',' . $pt[1];
    }

    /** A point as the model wrote it, for messages: [3, 4] is "1.5, 2". */
    private static function shown(string $key): string
    {
        return implode(', ', array_map(static fn($v) => (string)((int)$v / 2), explode(',', $key)));
    }

    /** @return array{0:float,1:float} */
    private static function xy(array $pt): array
    {
        return [self::MARGIN + $pt[0] * self::STEP / 2, self::MARGIN + $pt[1] * self::STEP / 2];
    }

    /** @return array{0:float,1:float} */
    private static function xyDelta(array $a, array $b): array
    {
        return [($b[0] - $a[0]) * self::STEP / 2, ($b[1] - $a[1]) * self::STEP / 2];
    }

    /** Grid points strictly between a piece's ends, in any direction. */
    private static function interior(array $p): array
    {
        $dc = $p['b'][0] - $p['a'][0];
        $dr = $p['b'][1] - $p['a'][1];
        $g = self::gcd(abs($dc), abs($dr));
        $out = [];
        for ($k = 1; $k < $g; $k++) {
            $out[] = [$p['a'][0] + intdiv($dc, $g) * $k, $p['a'][1] + intdiv($dr, $g) * $k];
        }
        return $out;
    }

    private static function gcd(int $a, int $b): int
    {
        return $b === 0 ? max(1, $a) : self::gcd($b, $a % $b);
    }

    private static function orient(array $a, array $b, array $c): int
    {
        return ($b[0] - $a[0]) * ($c[1] - $a[1]) <=> ($b[1] - $a[1]) * ($c[0] - $a[0]);
    }

    /** On one line, and sharing more than a point. */
    private static function overlap(array $p, array $q): bool
    {
        if (self::orient($p['a'], $p['b'], $q['a']) !== 0 || self::orient($p['a'], $p['b'], $q['b']) !== 0) {
            return false;
        }
        // Measure along the line's longer direction.
        $axis = abs($p['b'][0] - $p['a'][0]) >= abs($p['b'][1] - $p['a'][1]) ? 0 : 1;
        $p1 = min($p['a'][$axis], $p['b'][$axis]);
        $p2 = max($p['a'][$axis], $p['b'][$axis]);
        $q1 = min($q['a'][$axis], $q['b'][$axis]);
        $q2 = max($q['a'][$axis], $q['b'][$axis]);
        return min($p2, $q2) - max($p1, $q1) > 0;
    }

    /** Crossing at a point that is not an end of either piece. */
    private static function cross(array $p, array $q): bool
    {
        foreach ([$q['a'], $q['b']] as $e) {
            if ($e === $p['a'] || $e === $p['b']) {
                return false;
            }
        }
        $o1 = self::orient($p['a'], $p['b'], $q['a']);
        $o2 = self::orient($p['a'], $p['b'], $q['b']);
        $o3 = self::orient($q['a'], $q['b'], $p['a']);
        $o4 = self::orient($q['a'], $q['b'], $p['b']);
        // An end resting on the other piece is a T-junction, judged elsewhere.
        return $o1 * $o2 < 0 && $o3 * $o4 < 0;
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
        if ($p['kind'] === 'jockey') {
            // A sliding contact: its arrowhead rests on the wire it touches.
            return '<line x1="' . $x1 . '" y1="' . $y1 . '" x2="' . $x2 . '" y2="' . $y2 . '" marker-end="url(#arrow)"/>';
        }
        if ($p['kind'] === 'resistance_wire') {
            $out = '<line x1="' . $x1 . '" y1="' . $y1 . '" x2="' . $x2 . '" y2="' . $y2 . '" stroke-width="3.5"/>';
            if ($p['label'] !== '') {
                $at = $p['at'] ?? self::labelAt($p, $p['flip']);
                $out .= self::text($at['x'], $at['y'], $p['label'], $at['anchor']);
            }
            return $out;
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
        } elseif ($x1 === $x2) {
            $at = ['x' => $flip ? $cx - $reach - 8 : $cx + $reach + 8, 'y' => $cy + 5, 'anchor' => $flip ? 'end' : 'start'];
        } else {
            // A slanting piece: out along the normal, on the upper side unless flipped.
            $len = hypot($x2 - $x1, $y2 - $y1);
            [$nx, $ny] = [-($y2 - $y1) / $len, ($x2 - $x1) / $len];
            if ($ny > 0) {
                [$nx, $ny] = [-$nx, -$ny];
            }
            if ($flip) {
                [$nx, $ny] = [-$nx, -$ny];
            }
            // The text grows away from the line, never back across it.
            $off = $reach + 10;
            $at = ['x' => $cx + $nx * $off, 'y' => $cy + $ny * $off + 5 + ($ny < 0 ? -4 : 6), 'anchor' => $nx >= 0 ? 'start' : 'end'];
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

    /**
     * The boxes a piece's wire and symbol take: small boxes along the line,
     * so a slanting piece does not claim the whole rectangle around it.
     */
    private static function pieceBoxes(array $p): array
    {
        [$x1, $y1] = self::xy($p['a']);
        [$x2, $y2] = self::xy($p['b']);
        $len = hypot($x2 - $x1, $y2 - $y1);
        $ux = ($x2 - $x1) / $len;
        $uy = ($y2 - $y1) / $len;
        $cx = ($x1 + $x2) / 2;
        $cy = ($y1 + $y2) / 2;
        $half = self::isConductor($p['kind']) ? 0 : ($p['kind'] === 'resistance_wire' ? $len / 2 : self::LENGTH[$p['kind']] / 2);
        $reach = self::isConductor($p['kind']) ? 0 : self::REACH[$p['kind']];
        $boxes = [];
        for ($s = 0; $s <= $len; $s += 6) {
            $x = $x1 + $ux * $s;
            $y = $y1 + $uy * $s;
            // Within the symbol the piece is as wide as the symbol reaches.
            $r = abs($s - $len / 2) <= $half ? $reach + 1 : 2;
            $boxes[] = [$x - $r, $y - $r, $x + $r, $y + $r];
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
