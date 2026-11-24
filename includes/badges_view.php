<?php
/**
 * A student's badges as a row of chips (lib/Badges.php): the dashboard, the
 * parent's page. Student-side tokens only.
 */

declare(strict_types=1);

/** @param array $earned badge => row, as Badges::earned() gives it */
function badge_chips(array $earned, int $max = 0): string
{
    $keys = array_reverse(array_keys($earned));
    if ($max > 0) {
        $keys = array_slice($keys, 0, $max);
    }
    $out = '';
    foreach ($keys as $k) {
        if (!isset(Badges::LIST[$k])) {
            continue;
        }
        $out .= '<span class="bdg" title="' . e(Badges::LIST[$k][1]) . '"><span class="bdg-ico">' . Badges::icon($k) . '</span>' . e(Badges::LIST[$k][0]) . '</span>';
    }
    return $out === '' ? '' : '<div class="bdg-row">' . $out . '</div>';
}
