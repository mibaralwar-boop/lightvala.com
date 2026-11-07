<?php
declare(strict_types=1);
/**
 * Post-deploy functional smoke test that leaves NO data behind (CLI only; run as a one-shot cron, then deleted).
 *   php prod_smoke.php <site_root>
 *
 * Everything below runs inside ONE database transaction that is always ROLLED BACK at the end:
 * a temporary firm "zz-smoke-…" with Admin / Manager / Driver / Labour is created through the REAL API code
 * (App::handle), and Admin, Manager, Driver, Labour, Staff creation, Login, Cashbook, Inventory, Attendance and
 * tenant isolation (against every real firm) are exercised. Before and after, fingerprints of all users and all
 * financial/business records are compared: they must be identical. No file uploads, no device-change path (the only
 * code that commits by itself), no notifications leave the transaction. Prints results only — no secrets, no hashes.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = rtrim($argv[1] ?? '', '/');
if (!is_file("$root/app/src/bootstrap.php")) { fwrite(STDERR, "usage: php prod_smoke.php <site_root>\n"); exit(4); }
@unlink(__FILE__);
require "$root/app/src/bootstrap.php";
use Lighthouse\App;
use Lighthouse\Core\{Config, Db, Request};
use Lighthouse\Modules\{Payroll, Setup};
Config::load("$root/app/config/config.php");
$db = Db::get();
final class SmokeRollback extends \RuntimeException {}

$fingerprints = function () use ($db): array {
    $fp = [];
    $q = fn(string $sql) => hash('sha256', json_encode($db->all($sql)));
    $fp['users'] = $q('SELECT id, tenant_id, phone, role, status, secret_hash, worker_id, capabilities_json FROM users ORDER BY id');
    $fp['tenants'] = $q('SELECT id, slug, status FROM tenants ORDER BY id');
    $fp['workers'] = $q('SELECT id, tenant_id, code, name_hi, phone, status FROM workers ORDER BY id');
    $fp['journal'] = $q('SELECT e.id, e.tenant_id, e.kind, e.occurred_on, l.account_id, l.debit_paise, l.credit_paise, l.party_id FROM journal_entries e JOIN journal_lines l ON l.entry_id = e.id ORDER BY e.id, l.id');
    $fp['attendance'] = $q('SELECT id, tenant_id, worker_id, status FROM attendance ORDER BY id');
    $fp['stock'] = $q('SELECT * FROM stock_balances ORDER BY location_id, item_id');
    $fp['advances'] = $q('SELECT id, tenant_id, worker_id, amount_paise, status FROM advance_requests ORDER BY id');
    $fp['counts'] = [];
    foreach (['tenants', 'users', 'workers', 'attendance', 'journal_entries', 'journal_lines', 'advance_requests', 'device_bindings', 'items', 'parties', 'event_sites'] as $t) $fp['counts'][$t] = (int)$db->val("SELECT COUNT(*) FROM $t");
    return $fp;
};
$before = $fingerprints();
$realFirms = $db->all('SELECT id, slug FROM tenants');
$realWorker = $db->val('SELECT id FROM workers ORDER BY created_at LIMIT 1');
$realUser = $db->val("SELECT id FROM users ORDER BY created_at LIMIT 1");

$results = []; $fail = 0; $ipn = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$results, &$fail) { $results[] = [$ok ? 'PASS' : 'FAIL', $name, $detail]; if (!$ok) $fail++; };
$call = function (string $m, string $path, array $body = [], ?array $who = null, array $query = []) use (&$ipn): array {
    $h = ['idempotency-key' => 'smoke-' . bin2hex(random_bytes(8))];
    if ($who) { $h['authorization'] = 'Bearer ' . $who['token']; if (!empty($who['device'])) $h['x-device-id'] = $who['device']; }
    $r = App::handle(new Request($m, $path, $query, $body, $h, [], '10.250.' . intdiv($ipn, 200) . '.' . ($ipn++ % 200 + 1)));
    return ['status' => $r->status, 'body' => $r->body, 'data' => $r->body['data'] ?? null, 'code' => $r->body['error']['code'] ?? null];
};
$login = function (string $phone, string $secret, string $client = 'web', ?string $dev = null) use ($call): ?array {
    $r = $call('POST', '/auth/login', ['phone' => $phone, 'secret' => $secret, 'client' => $client] + ($dev ? ['install_id' => $dev, 'device_label' => 'smoke'] : []));
    return $r['status'] === 200 ? ['token' => $r['data']['token'], 'device' => $dev, 'user' => $r['data']['user']] : null;
};

try {
    $db->tx(function () use ($db, $call, $login, $check, $realFirms, $realWorker, $realUser) {
        $slug = 'zz-smoke-' . bin2hex(random_bytes(3));
        $tid = Setup::createTenant($slug, 'स्मोक टेस्ट', 'Smoke test');
        $ph = fn(int $i) => '96' . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $adminPhone = $ph(1);
        Setup::addUser($tid, $adminPhone, 'Smoke Admin', 'ADMIN', [], null, 'SmokeAdmin123', false);
        // Login (firm-less) + Admin
        $A = $login($adminPhone, 'SmokeAdmin123');
        $check('login: Admin by mobile + password, firm found automatically', $A !== null && $A['user']['firm']['slug'] === $slug && $A['user']['role'] === 'ADMIN');
        $check('admin: dashboard overview', $call('GET', '/admin/overview', [], $A)['status'] === 200);
        $sys = $call('GET', '/admin/system', [], $A);
        $check('admin: system panel (app + DB version, nothing pending)', $sys['status'] === 200 && $sys['data']['pending'] === [] && !empty($sys['data']['db_version']), ($sys['data']['app_version'] ?? '?') . ' / ' . ($sys['data']['db_version'] ?? '?'));
        // Staff creation: smartphone labour (PIN), no-phone labour, manager, driver
        $lp = $ph(2);
        $ob = $call('POST', '/staff/onboard', ['name_hi' => 'स्मोक लेबर', 'phone' => $lp, 'phone_type' => 'SMARTPHONE', 'staff_type' => 'ELECTRICIAN', 'rate_paise' => 80000, 'rate_from' => '2026-01-01', 'login' => ['enabled' => true, 'role' => 'LABOUR', 'secret' => '583920']], $A);
        $check('staff creation: labour with Android + PIN (profile + rate + login)', $ob['status'] === 200 && ($ob['data']['user']['role'] ?? '') === 'LABOUR');
        $np = $call('POST', '/staff/onboard', ['name_hi' => 'स्मोक बिना फ़ोन', 'phone_type' => 'NONE', 'rate_paise' => 70000, 'rate_from' => '2026-01-01'], $A);
        $check('staff creation: no-phone labour without login', $np['status'] === 200 && $np['data']['user'] === null);
        $mp = $ph(3); $dp = $ph(4);
        $m = $call('POST', '/staff/onboard', ['name_hi' => 'स्मोक मैनेजर', 'phone' => $mp, 'login' => ['enabled' => true, 'role' => 'MANAGER', 'template' => 'site_manager', 'secret' => 'SmokeMgr1234']], $A);
        $d = $call('POST', '/staff/onboard', ['name_hi' => 'स्मोक ड्राइवर', 'phone' => $dp, 'staff_type' => 'DRIVER', 'login' => ['enabled' => true, 'role' => 'MANAGER', 'template' => 'driver', 'secret' => 'SmokeDrv1234']], $A);
        $check('staff creation: manager + driver are MANAGER logins (no 4th role)', $m['status'] === 200 && $d['status'] === 200 && $d['data']['user']['role'] === 'MANAGER' && $d['data']['user']['template'] === 'driver');
        $list = $call('GET', '/staff', [], $A);
        $check('staff list shows the 4 new people', $list['status'] === 200 && count($list['data']['staff']) === 4);
        // Manager
        $M = $login($mp, 'SmokeMgr1234');
        $call('POST', '/auth/secret/change', ['current' => 'SmokeMgr1234', 'new' => 'SmokeMgr5678'], $M);
        $check('manager: logs in; admin-only + pay routes refused (403)', $M !== null && $call('POST', '/admin/settings', ['day_shift_start' => '07:00'], $M)['status'] === 403
            && $call('GET', '/payroll/preview', [], $M)['status'] === 403 && $call('POST', '/staff/onboard', ['name_hi' => 'x'], $M)['status'] === 403);
        // Labour web (own data only) + labour mobile (device-bound)
        $LW = $login($lp, '583920');
        $call('POST', '/auth/secret/change', ['current' => '583920', 'new' => '694812'], $LW);
        $LW = $login($lp, '694812');
        $check('labour (web): own dashboard 200; duty/staff routes refused labour_app_only', $LW !== null && $call('GET', '/me/dashboard', [], $LW)['status'] === 200
            && $call('POST', '/duty/start', [], $LW)['code'] === 'labour_app_only' && $call('GET', '/workers', [], $LW)['code'] === 'labour_app_only');
        $LM = $login($lp, '694812', 'mobile', 'smoke-install-' . bin2hex(random_bytes(8)));
        $check('labour (app): first phone binds; own ledger 200', $LM !== null && $call('GET', '/me/ledger', [], $LM)['status'] === 200);
        // Site + attendance (driver-assisted for the no-phone worker) → approval → wage accrual
        $shift = Payroll::currentShift($db->one('SELECT * FROM tenants WHERE id = ?', [$tid]));
        $v = $call('POST', '/venues', ['name_hi' => 'स्मोक वेन्यू', 'name_en' => 'Smoke venue', 'lat' => 27.5530, 'lng' => 76.6346, 'radius_m' => 150], $A)['data']['venue']['id'];
        $e = $call('POST', '/events', ['title' => 'Smoke event', 'start_date' => $shift['business_date'], 'end_date' => date('Y-m-d', strtotime($shift['business_date'] . ' +1 day'))], $A)['data']['event']['id'];
        $site = $call('POST', '/sites', ['event_id' => $e, 'venue_id' => $v, 'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400)], $A)['data']['site']['id'];
        $w = $np['data']['worker']['id'];
        $as = $call('POST', '/assignments', ['worker_id' => $w, 'event_site_id' => $site, 'business_date' => $shift['business_date'], 'shift_kind' => $shift['kind']], $A);
        $D = $login($dp, 'SmokeDrv1234', 'mobile', 'smoke-install-' . bin2hex(random_bytes(8)));
        $call('POST', '/auth/secret/change', ['current' => 'SmokeDrv1234', 'new' => 'SmokeDrv5678'], $D);
        $veh = $call('POST', '/vehicles', ['reg_no' => 'RJ00SM' . random_int(1000, 9999), 'label' => 'Smoke van'], $A)['data']['vehicle']['id'];
        $call('POST', '/duty/start', ['consent' => 'gps-v1', 'mode' => 'DRIVER', 'vehicle_id' => $veh, 'lat' => 27.5532, 'lng' => 76.6348, 'accuracy_m' => 9], $D);
        $trip = $call('POST', '/trips', ['vehicle_id' => $veh, 'client_submission_id' => 'smoke-trip-' . bin2hex(random_bytes(3))], $D)['data']['trip']['id'] ?? null;
        $call('POST', "/trips/$trip/pickup", ['worker_ids' => [$w]], $D);
        $call('POST', "/trips/$trip/drop", ['worker_ids' => [$w], 'event_site_id' => $site], $D);
        $att = $call('POST', '/attendance/assisted', ['worker_id' => $w, 'event_site_id' => $site, 'verified_by' => 'PHOTO_MATCH'], $D);
        $dec = $att['status'] === 200 ? $call('POST', '/attendance/' . $att['data']['attendance']['id'] . '/decide', ['decision' => 'approve', 'version' => (int)$att['data']['attendance']['version']], $A) : ['status' => 0];
        $bal = $call('GET', "/staff/workers/$w", [], $A)['data']['balance'] ?? [];
        $check('attendance: driver-assisted (no-phone worker) → Admin approves → one shift wage accrued', $as['status'] === 200 && $att['status'] === 200 && $dec['status'] === 200 && (int)($bal['gross_earned_paise'] ?? 0) === 70000,
            "assign {$as['status']} / assisted {$att['status']} / approve {$dec['status']} / earned " . ($bal['gross_earned_paise'] ?? '?'));
        $check('driver: payroll/settings refused (403)', $D !== null && $call('GET', '/payroll/preview', [], $D)['status'] === 403 && $call('POST', '/admin/settings', ['day_shift_start' => '07:00'], $D)['status'] === 403);
        // Cashbook
        $party = $call('POST', '/parties', ['kind' => 'VENDOR', 'name' => 'Smoke tent house'], $A)['data']['party']['id'];
        $pay = $call('POST', '/finance/vendor-payment', ['party_id' => $party, 'amount_paise' => 12345, 'account' => 'CASH'], $A);
        $cb = $call('GET', '/finance/cashbook', [], $A, ['account' => 'CASH', 'from' => gmdate('Y-m-d', time() - 86400 * 2), 'to' => gmdate('Y-m-d', time() + 86400 * 2)]);
        $check('cashbook: vendor payment posts once and appears in the cash book', $pay['status'] === 200 && $cb['status'] === 200 && str_contains(json_encode($cb['data']), '12345'), "post {$pay['status']} / book {$cb['status']}");
        // Inventory
        $item = $call('POST', '/items', ['sku' => 'SMK1', 'name_hi' => 'स्मोक लाइट', 'name_en' => 'Smoke light', 'category' => 'PAR', 'aliases' => []], $A)['data']['item']['id'] ?? null;
        $in = $call('POST', '/stock/movements', ['item_id' => $item, 'kind' => 'STOCK_IN', 'qty' => 10, 'to' => ['kind' => 'WAREHOUSE']], $A);
        $sb = $call('GET', '/stock/balances', [], $A);
        $check('inventory: stock-in 10 → warehouse balance 10', $in['status'] === 200 && $sb['status'] === 200 && str_contains(json_encode($sb['data']), '"qty":10'), "move {$in['status']}");
        // Tenant isolation against every REAL firm and real records
        $iso = [];
        if ($realWorker) foreach ([['GET', "/staff/workers/$realWorker"], ['POST', "/workers/$realWorker/rate", ['rate_paise' => 1, 'effective_from' => '2026-11-01']], ['GET', "/workers/$realWorker/ledger"]] as $c) { $r = $call($c[0], $c[1], $c[2] ?? [], $A); if (!in_array($r['status'], [403, 404], true)) $iso[] = "$c[1]=$r[status]"; }
        if ($realUser) foreach ([['POST', "/users/$realUser/status", ['status' => 'SUSPENDED']], ['POST', "/users/$realUser/secret", ['secret' => 'Hijack12345x']]] as $c) { $r = $call($c[0], $c[1], $c[2], $A); if (!in_array($r['status'], [403, 404], true)) $iso[] = "$c[1]=$r[status]"; }
        $seen = array_column($call('GET', '/staff', ['status' => 'ALL'], $A)['data']['staff'] ?? [], 'id');
        $leak = $realWorker && in_array($realWorker, $seen, true);
        $check('tenant isolation: temp firm cannot read/change ' . count($realFirms) . ' real firm(s)\' staff, logins, wages', !$iso && !$leak, implode(', ', $iso));
        throw new SmokeRollback('rollback');
    });
} catch (SmokeRollback) {
    // expected: everything above is rolled back
} catch (\Throwable $e) {
    $check('smoke run completed without exception', false, get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200));
}
$after = $fingerprints();
$check('rolled back: no temporary firm left', (int)$db->val("SELECT COUNT(*) FROM tenants WHERE slug LIKE 'zz-smoke-%'") === 0);
foreach (['users', 'tenants', 'workers', 'journal', 'attendance', 'stock', 'advances'] as $k) $check("unchanged: $k (fingerprint)", $before[$k] === $after[$k]);
$check('unchanged: row counts', $before['counts'] === $after['counts'], json_encode($after['counts']));
foreach ($results as [$s, $n, $d]) echo "  $s  $n" . ($d !== '' ? "  ($d)" : '') . "\n";
echo "\nSMOKE: " . count($results) . ' checks, ' . $fail . " fail\nRESULT: " . ($fail ? 'FAILED' : 'PASSED') . "\nnow_utc " . gmdate('c') . "\n";
exit($fail ? 2 : 0);
