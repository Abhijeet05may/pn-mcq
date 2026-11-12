<?php
// Paid plans (migration 025, lib/Plans.php): the two plans the owner asked
// for, prices and sales, giving and upgrading (days left are added), a plan
// coming before a user's type in Access but never an institute student's,
// the admin's pages and the student's.
//     php tools/test_plans.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public string $location = '';
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        if ($f !== null) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        curl_close($c);
        preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }

$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$p1 = (int)Db::value("SELECT id FROM plans WHERE seed_key = 'all_tests'");
$p2 = (int)Db::value("SELECT id FROM plans WHERE seed_key = 'all_tests_ai'");
$user = Student::createSelf('ZZ Plan User', "zz.plan.$tag@example.com", null, 'secret12');
$inst = Student::save(0, ['roll_no' => 'ZZP' . $tag, 'name' => 'ZZ Plan Inst', 'is_active' => 1], 'secret1');
consent_ok($user); consent_ok($inst);
$U = ['id' => $user]; $I = ['id' => $inst];
$madePlans = []; $uid = 0;

try {
    // ---- the two plans and their prices --------------------------------------------------
    check('the two plans are there: ₹250 and ₹350, 28 days', $p1 && $p2 && (int)Plans::find($p1)['price_paise'] === 25000 && (int)Plans::find($p2)['price_paise'] === 35000 && (int)Plans::find($p1)['days'] === 28);
    check('All tests has no AI; the AI plan has 20 a day', Access::audienceValue("plan:$p1", 'ai_per_day') === 0 && Access::audienceValue("plan:$p2", 'ai_per_day') === 20);
    $f2 = Plans::features($p2);
    check('the card says what the plan gives', in_array('Unlimited tests', $f2, true) && in_array('Full mock papers', $f2, true) && in_array('AI teacher: 20 answers a day', $f2, true)
        && !in_array('AI teacher: 20 answers a day', Plans::features($p1), true), json_encode($f2));
    check('money in words, rupees to paise', Plans::money(25000) === '₹250' && Plans::money(24950) === '₹249.50' && Plans::paise('249.5') === 24950 && Plans::paise('abc') === null);
    $sale = ['price_paise' => 25000, 'sale_price_paise' => 19900, 'sale_ends_at' => date('Y-m-d H:i:s', time() + 86400)];
    check('a sale price applies while it lasts', Plans::price($sale) === 19900 && Plans::price(['sale_ends_at' => date('Y-m-d H:i:s', time() - 60)] + $sale) === 25000);

    // ---- holding a plan --------------------------------------------------------------------
    check('a free user before a plan: no mocks, 1 test', !Access::allows('mock_papers', $U) && Access::value('tests', $U) === 1);
    Plans::grant($user, $p1, 'staff', 0, null, 'test', 'test');
    Access::forget();
    $a = Plans::active($user);
    check('given All tests: 28 days from now', $a && (int)$a['plan_id'] === $p1 && abs(strtotime($a['ends_at']) - (time() + 28 * 86400)) < 60);
    check('the plan\'s column now applies: mocks, unlimited tests, no AI', Access::allows('mock_papers', $U) && Access::value('tests', $U) === null && Access::value('ai_per_day', $U) === 0);
    // Ten days into it, the AI plan is bought: 28 days plus the 18 left.
    Db::run('UPDATE plan_purchases SET starts_at = starts_at - INTERVAL 10 DAY, ends_at = ends_at - INTERVAL 10 DAY WHERE student_id = ?', [$user]);
    Plans::grant($user, $p2, 'staff', 0, null, null, 'test');
    Access::forget();
    $b = Plans::active($user);
    check('upgrading: the new plan at once, with the 18 days left added', (int)$b['plan_id'] === $p2 && abs(strtotime($b['ends_at']) - (time() + 46 * 86400)) < 120);
    check('the old plan ended at that moment', (int)Db::value('SELECT COUNT(*) FROM plan_purchases WHERE student_id = ? AND ends_at > NOW()', [$user]) === 1);
    check('the AI plan\'s AI now applies', Access::value('ai_per_day', $U) === 20);
    Plans::grant($inst, $p1, 'staff', 0, null, null, 'test');
    Access::forget();
    check('an institute student is never limited by a plan', Access::value('ai_per_day', $I) === Access::audienceValue('student', 'ai_per_day') && !in_array("plan:$p1", Access::audiences($I), true));

    // ---- the admin's pages -----------------------------------------------------------------------
    try { Plans::save(0, ['name' => 'X', 'price' => '250', 'days' => 28], 'test'); check('a one-letter name is refused', false); } catch (RuntimeException) { check('a one-letter name is refused', true); }
    try { Plans::save(0, ['name' => 'Bad sale', 'price' => '250', 'sale_price' => '300', 'days' => 28], 'test'); check('a sale above the price is refused', false); } catch (RuntimeException) { check('a sale above the price is refused', true); }
    $pw = 'Pl#' . bin2hex(random_bytes(3));
    $uid = Db::insert('admin_users', ['username' => 'zz_plans', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
    $s = new Browser();
    $h = $s->get('login.php');
    $s->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_plans', 'password' => $pw]);
    $h = $s->get('admin/plans.php');
    check('the Plans page lists both, with prices', str_contains($h, 'All tests + AI teacher') && str_contains($h, '₹350') && str_contains($h, 'Write it better with AI') && clean($h));
    $s->post('admin/plans.php', ['_csrf' => Browser::csrf($h), 'action' => 'save', 'id' => 0, 'name' => "ZZ Week $tag", 'price' => '99', 'sale_price' => '49', 'sale_ends' => date('Y-m-d', time() + 86400), 'days' => '7', 'is_active' => '1', 'sort_order' => '9', 'description' => 'A week.']);
    $new = (int)Db::value('SELECT id FROM plans WHERE name = ?', ["ZZ Week $tag"]);
    if ($new) $madePlans[] = $new;
    Access::forget();
    check('adding a plan goes on to Feature access, its column started from an institute student\'s', $new > 0 && str_contains($s->location, 'access.php')
        && (int)Db::value('SELECT COUNT(*) FROM feature_access WHERE audience = ?', ["plan:$new"]) === count(Access::FEATURES));
    check('its sale price is on', Plans::price(Plans::find($new)) === 4900);
    $h = $s->get('admin/access.php');
    check('Feature access shows a column per plan', str_contains($h, e("ZZ Week $tag")) && str_contains($h, '₹49 · 7 days') && str_contains($h, 'name="v[plan:' . $p2 . '][ai_per_day]"') && clean($h));
    if (!Ai::enabled()) {
        $j = json_decode($s->post('admin/plan_ai.php', ['_csrf' => Browser::csrf($h), 'id' => $p1, 'name' => 'All tests', 'price' => '250', 'days' => '28', 'description' => '']), true);
        check('"Write it better" says when AI is off', ($j['ok'] ?? true) === false && str_contains((string)($j['error'] ?? ''), 'switched off'));
    }
    $h = $s->get('admin/student_edit.php?id=' . $user);
    check('the student\'s page shows their plan and its history', str_contains($h, 'Now on <strong>All tests + AI teacher</strong>') && str_contains($h, 'Given by test') && clean($h));
    $s->post('admin/student_edit.php?id=' . $user, ['_csrf' => Browser::csrf($h), 'action' => 'plan_end', 'id' => $user]);
    Access::forget();
    check('"End the plan now" ends it', Plans::active($user) === null && !Access::allows('mock_papers', $U));
    $h = $s->get('admin/student_edit.php?id=' . $user);
    $s->post('admin/student_edit.php?id=' . $user, ['_csrf' => Browser::csrf($h), 'action' => 'plan_give', 'id' => $user, 'plan_id' => $new, 'plan_days' => '3', 'plan_note' => 'Paid at the office']);
    Access::forget();
    $c = Plans::active($user);
    check('"Give plan" with its own days and a note', $c && (int)$c['plan_id'] === $new && abs(strtotime($c['ends_at']) - (time() + 3 * 86400)) < 120 && $c['note'] === 'Paid at the office');
    $h = $s->get('admin/plans.php');
    $s->post('admin/plans.php', ['_csrf' => Browser::csrf($h), 'action' => 'delete', 'id' => $new]);
    check('a plan someone has held is switched off, not deleted', (int)Db::value('SELECT is_active FROM plans WHERE id = ?', [$new]) === 0);

    // ---- the student's pages --------------------------------------------------------------------------
    $u = new Browser();
    $h = $u->get('student/login.php');
    $u->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => Student::find($user)['roll_no'], 'password' => 'secret12']);
    $h = $u->get('student/plans.php');
    check('the Plans page shows the plans on sale, their price and what they give', str_contains($h, 'All tests + AI teacher') && str_contains($h, '₹350') && str_contains($h, 'Full mock papers')
        && !str_contains($h, 'aria-label="' . e("ZZ Week $tag") . '"') && clean($h));
    check('and their current plan, with the days-added rule', str_contains($h, "You are on <strong>ZZ Week $tag</strong>") && str_contains($h, 'days you have left are added'));
    $h = $u->get('student/profile.php');
    check('the Profile has "My plan"', str_contains($h, 'My plan') && str_contains($h, "ZZ Week $tag") && clean($h));
    check('the data download lists the plans', count(MyData::export($user)['plans']) >= 3);
    $i = new Browser();
    $h = $i->get('student/login.php');
    $i->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => 'ZZP' . $tag, 'password' => 'secret1']);
    $h = $i->get('student/plans.php');
    check('an institute student is told they need no plan', str_contains($h, 'You do not need a plan'));
    // ---- reminders --------------------------------------------------------------------------------
    Notify::$allowExampleDomains = true;
    Db::run('UPDATE plan_purchases SET ends_at = NOW() + INTERVAL 2 DAY WHERE student_id = ? AND ends_at > NOW()', [$user]);
    $q1 = Notify::queuePlanReminders();
    $q2 = Notify::queuePlanReminders();
    $rem = Db::all("SELECT ref, subject FROM mail_queue WHERE kind = 'plan_expiry' AND to_email = ?", ["zz.plan.$tag@example.com"]);
    check('a plan ending in two days: one reminder, once', $q1 >= 1 && $q2 === 0 && count($rem) === 1 && str_contains($rem[0]['subject'], 'ends on'));
    Db::run('UPDATE plan_purchases SET ends_at = NOW() - INTERVAL 1 HOUR WHERE student_id = ? AND ends_at > NOW() - INTERVAL 1 DAY', [$user]);
    Notify::queuePlanReminders();
    check('and when it has ended, one more', (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'plan_expiry' AND to_email = ? AND subject LIKE 'Your plan has ended%'", ["zz.plan.$tag@example.com"]) === 1);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', ["zz.plan.$tag@example.com"]);
    $h = $u->get('terms.php');
    check('the Terms say: no refund once a plan has started', str_contains($h, 'not refunded once it has started') && str_contains($h, 'days left on the old one are added'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ([$user, $inst] as $id) {
        Db::run('DELETE FROM plan_purchases WHERE student_id = ?', [$id]);
        foreach (['student_sessions', 'student_logins', 'consents'] as $t) Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($madePlans as $id) { Db::run('DELETE FROM feature_access WHERE audience = ?', ["plan:$id"]); Db::run('DELETE FROM plans WHERE id = ?', [$id]); }
    if ($uid) Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
