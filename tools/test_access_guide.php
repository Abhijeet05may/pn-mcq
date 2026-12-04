<?php
// The super admin's Access guide (super/access_guide.php,
// includes/access_guide_content.php): every Control access part, Control
// Panel feature and Feature access value has its words in both languages,
// and nothing is left there that the code dropped; the page shows each with
// today's value, switches language, and opens for the super admin only.
//     php tools/test_access_guide.php
require __DIR__ . '/../config/config.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public int $status = 0;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $r = (string)curl_exec($c);
        $this->status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        return $r;
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $h); }

// ---- the words ------------------------------------------------------------------------
$G = require __DIR__ . '/../includes/access_guide_content.php';
foreach (['perms' => StaffAccess::PERMS, 'features' => Features::LIST, 'access' => Access::FEATURES] as $part => $list) {
    $missing = array_diff(array_keys($list), array_keys($G[$part]));
    $extra = array_diff(array_keys($G[$part]), array_keys($list));
    check("$part: every key of the code has words", $missing === [], implode(', ', $missing));
    check("$part: no words left for a key the code dropped", $extra === [], implode(', ', $extra));
    $bad = [];
    foreach ($G[$part] as $k => $byLang) {
        foreach (['hi', 'en'] as $l) {
            $w = $byLang[$l] ?? null;
            if (!is_array($w) || count($w) !== 2 || trim((string)$w[0]) === '' || trim((string)$w[1]) === '') {
                $bad[] = "$k/$l";
            }
        }
    }
    check("$part: two lines in Hinglish and in English for each", $bad === [], implode(', ', $bad));
}
check('the page\'s own words have the same keys in both languages', array_keys($G['ui']['hi']) === array_keys($G['ui']['en']));
check('"how it works" has as many parts in both languages', count($G['how']['hi']) === count($G['how']['en']) && count($G['how']['hi']) > 0);
check('no exclamation mark in the English (house style)', !str_contains(json_encode($G, JSON_UNESCAPED_UNICODE), '!'));
check('StaffAccess::needs() names the parent part', StaffAccess::needs('bank.edit') === 'bank.view' && StaffAccess::needs('bank.view') === null);

// ---- the page --------------------------------------------------------------------------
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
foreach (['admin' => 'zz_ag_admin', 'editor' => 'zz_ag_ed', 'superadmin' => 'zz_ag_su'] as $role => $u) {
    $staff[$role] = Db::insert('admin_users', ['username' => $u, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ ' . $role, 'role' => $role]);
}
$signin = static function (string $u, bool $super = false) use ($pw): Browser {
    $b = new Browser();
    $page = $super ? 'super/login.php' : 'login.php';
    $h = $b->get($page);
    $b->post($page, ['_csrf' => Browser::csrf($h), 'username' => $u, 'password' => $pw]);
    return $b;
};
// What the editors' column says today, to put back after.
$edBefore = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:editor' AND perm_key = 'bank.delete'");
try {
    $su = $signin('zz_ag_su', true);
    $h = $su->get('super/access_guide.php?lang=hi');
    check('the super admin opens it', $su->status === 200 && clean($h), (string)$su->status);
    $allKeys = true;
    foreach (array_keys(StaffAccess::PERMS) as $k) { $allKeys = $allKeys && str_contains($h, 'id="p-' . $k . '"'); }
    foreach (array_keys(Features::LIST) as $k) { $allKeys = $allKeys && str_contains($h, 'id="f-' . $k . '"'); }
    foreach (array_keys(Access::FEATURES) as $k) { $allKeys = $allKeys && str_contains($h, 'id="a-' . $k . '"'); }
    check('every part, feature and value has its row', $allKeys);
    check('in Hinglish when asked', str_contains($h, htmlspecialchars($G['perms']['academic.lectures']['hi'][0], ENT_QUOTES)) && str_contains($h, 'Band karne par'));
    $h = $su->get('super/access_guide.php');
    check('the language is remembered', str_contains($h, 'Band karne par'));
    $h = $su->get('super/access_guide.php?lang=en');
    check('in English when asked', str_contains($h, htmlspecialchars($G['features']['videos']['en'][0], ENT_QUOTES)) && str_contains($h, 'Switched off') && !str_contains($h, 'Band karne par'));
    check('a lecture approval is said to be the admin\'s, not an editor\'s', str_contains($h, 'an editor can never hold it'));
    check('the menu lists it', str_contains($h, 'Access guide') && clean($h));

    // Today's values come from the code: a part shut for editors reads Off for them.
    StaffAccess::saveRole(ROLE_EDITOR, ['bank.delete' => false], ['id' => $staff['superadmin'], 'role' => ROLE_SUPER, 'username' => 'zz_ag_su']);
    $h = $su->get('super/access_guide.php?lang=en');
    $row = substr($h, (int)strpos($h, 'id="p-bank.delete"'), 3000);
    check('a part shut for editors shows Off for editors', str_contains($row, 'data-now="editors-off"') && str_contains($row, 'data-now="admins-on"'));
    $row = substr($h, (int)strpos($h, 'id="p-academic.lectures"'), 3000);
    check('a part editors can never hold shows no editors value', !str_contains($row, 'data-now="editors-'));
    $row = substr($h, (int)strpos($h, 'id="p-teach.lectures"'), 3000);
    check('a teacher-only part shows only the teachers value', str_contains($row, 'data-now="teachers-') && !str_contains($row, 'data-now="admins-'));
    $row = substr($h, (int)strpos($h, 'id="f-plans"'), 600);
    check('a feature shows whether it is on now', str_contains($row, 'data-feature="plans-' . (Features::on('plans') ? 'on' : 'off') . '"'));
    $row = substr($h, (int)strpos($h, 'id="a-tests"'), 4000);
    check('a Feature access value shows each audience', str_contains($row, 'data-val="guest"') && str_contains($row, 'data-val="user"') && str_contains($row, 'data-val="student"'));

    $ad = $signin('zz_ag_admin');
    $h = $ad->get('super/access_guide.php');
    check('an admin cannot open it', !str_contains($h, 'id="p-bank.view"'), (string)$ad->status);
    $h = $ad->get('admin/control_access.php');
    check('an admin\'s Control access has no link to it', !str_contains($h, 'access_guide'));
    $ed = $signin('zz_ag_ed');
    $h = $ed->get('super/access_guide.php');
    check('an editor cannot open it', !str_contains($h, 'id="p-bank.view"'), (string)$ed->status);
    $h = $su->get('admin/control_access.php');
    check('the super admin\'s Control access links to it', str_contains($h, 'access_guide.php'));
    $h = $su->get('super/control.php');
    check('the Control Panel links to it', str_contains($h, 'access_guide.php'));
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:editor' AND perm_key = 'bank.delete'");
    foreach ($edBefore as $r) {
        Db::insert('staff_permissions', $r);
    }
    Db::run('DELETE FROM staff_audit WHERE staff_id IN (' . implode(',', array_map('intval', $staff ?: [0])) . ')');
    foreach ($staff as $id) {
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_ag_%'");
    echo "cleaned up\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
