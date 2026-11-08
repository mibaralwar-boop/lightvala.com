<?php
declare(strict_types=1);
/**
 * WEB gate checks against a REAL deployed host (staging or production). Uses only public HTTPS + the app's own API.
 * Never requests /install/ (it is already locked) except to prove the lock, never prints secrets.
 *
 *   php tests/http/remote_web_checks.php --base=https://staging.lightvala.com --secrets=/path/staging.json --json=out.json [--env=staging] [--prefix=]
 *
 * secrets.json (0600, outside the repo): firm_slug, admin_phone, admin_password (test accounts only on staging).
 * With --mutate (staging only) it also creates test data: a second firm via the platform API, a manager, a driver,
 * labour workers, and proves role limits and firm isolation over real HTTPS.
 */
$o = getopt('', ['base:', 'secrets:', 'json::', 'env::', 'mutate']);
$base = rtrim($o['base'], '/');
$S = json_decode((string)file_get_contents($o['secrets']), true);
$env = $o['env'] ?? 'staging';
$mutate = isset($o['mutate']);
$results = []; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $results, $fail; $results[] = ['check' => $n, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $d]; if (!$ok) $fail++; printf("  %s  %s%s\n", $ok ? 'PASS' : 'FAIL', $n, $d !== '' ? "  ($d)" : ''); }
function http(string $method, string $url, ?array $json = null, array $headers = []): array
{
    static $gap = null; $gap ??= (int)(getenv('LH_THROTTLE_MS') ?: 0); if ($gap > 0) usleep($gap * 1000); // shared hosts: avoid request bursts
    for ($try = 0; $try < 4; $try++) {
        $ch = curl_init($url);
        $h = $headers;
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false]);
        if ($method !== 'GET') curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($json !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); $h[] = 'Content-Type: application/json'; }
        if ($method === 'POST' && !preg_grep('/^Idempotency-Key/i', $h)) $h[] = 'Idempotency-Key: rc-' . bin2hex(random_bytes(8));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
        $raw = curl_exec($ch);
        $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        if ($raw !== false && $st !== 0) break;
        sleep(5 * ($try + 1)); // edge/DNS warm-up only
    }
    $hdr = [];
    foreach (explode("\r\n", substr((string)$raw, 0, $hs)) as $l) if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $k = strtolower(trim($k)); $hdr[$k] = isset($hdr[$k]) ? $hdr[$k] . ', ' . trim($v) : trim($v); }
    $body = substr((string)$raw, $hs);
    return ['status' => $st, 'headers' => $hdr, 'body' => $body, 'json' => json_decode($body, true)];
}
$api = "$base/api/v1";
echo "Target: $base ($env) at " . gmdate('c') . "\n";

// ---------------------------------------------------------------- public surface
$r = http('GET', "$base/");
check('S11 dashboard shell served (Hindi login app)', $r['status'] === 200 && (bool)preg_match('~<script src="/?app\.js(\?v=[0-9a-f]+)?"></script>~', $r['body']) && str_contains($r['body'], 'lang="hi"'));
foreach (['strict-transport-security' => 'max-age=31536000', 'x-frame-options' => 'DENY', 'x-content-type-options' => 'nosniff', 'referrer-policy' => 'no-referrer'] as $h => $v) check("S2 header $h", str_contains($r['headers'][$h] ?? '', $v), $r['headers'][$h] ?? 'missing');
check("S2 CSP header incl. frame-ancestors 'none'", str_contains($r['headers']['content-security-policy'] ?? '', "frame-ancestors 'none'"), substr($r['headers']['content-security-policy'] ?? 'missing', 0, 80));
check('S2 no PHP version leak on the dashboard', !isset($r['headers']['x-powered-by']), $r['headers']['x-powered-by'] ?? '');
$h = http('GET', "$api/health");
check('health JSON with db=true', $h['status'] === 200 && ($h['json']['data']['db'] ?? null) === true, (string)$h['status']);
check('health via index.php fallback', http('GET', "$base/api/index.php/v1/health")['status'] === 200);
check('API Cache-Control no-store', str_contains($h['headers']['cache-control'] ?? '', 'no-store'));
if ($env === 'staging') check('S6 X-Robots-Tag noindex on staging API', str_contains($h['headers']['x-robots-tag'] ?? '', 'noindex'), $h['headers']['x-robots-tag'] ?? 'missing');
else check('production does not send staging noindex', !isset($h['headers']['x-robots-tag']));
check('API does not leak PHP version', !isset($h['headers']['x-powered-by']), $h['headers']['x-powered-by'] ?? '');
$d = http('GET', "$base/some/deep/link-" . bin2hex(random_bytes(3)));
check('S11 deep link → dashboard shell (F5 safe)', $d['status'] === 200 && str_contains($d['body'], 'app.js'));
$i = http('GET', "$base/install/");
check('installer permanently locked (403)', $i['status'] === 403, (string)$i['status']);

// ---------------------------------------------------------------- S5 private paths (files that DO exist on the host)
$private = ['app/', 'app/config/', 'app/config/config.php', 'app/config/installed.lock.php', 'app/config/.htaccess', 'app/src/bootstrap.php', 'app/src/App.php', 'app/src/Core/Db.php',
    'app/bin/cron.php', 'app/bin/backup.php', 'app/bin/restore.php', 'app/migrations/001_core_schema.sql', 'app/migrations/002_password_auth.sql', 'app/storage/', 'app/storage/backups/', 'app/storage/logs/',
    'app/storage/media/', 'app/docs/DEPLOY_LIGHTVALA.md', 'app/docs/STAGING_DEPLOY.md', '.htaccess', '.user.ini', 'api/.htaccess', 'install/.htaccess',
    'app/config/config.php.bak', 'APP/config/config.php', '%61pp/config/config.php', 'app/./config/config.php', 'api/../app/config/config.php', 'app%2fconfig%2fconfig.php'];
$bad = [];
foreach ($private as $p) {
    $x = http('GET', "$base/$p");
    $leak = str_contains($x['body'], '<?php') || str_contains($x['body'], 'DB_PASS') || str_contains($x['body'], 'APP_KEY') || str_contains($x['body'], 'CREATE TABLE') || str_contains($x['body'], 'namespace Lighthouse') || str_contains($x['body'], 'RewriteRule');
    $shell = $x['status'] === 200 && (bool)preg_match('~<script src="/?app\.js(\?v=[0-9a-f]+)?"></script>~', $x['body']);
    if ($leak || (!in_array($x['status'], [400, 403, 404], true) && !$shell)) $bad[] = "$p=" . $x['status'];
}
check('S5 ' . count($private) . ' private paths refused by the real host (incl. existing config/lock/source)', !$bad, implode(', ', $bad));

// ---------------------------------------------------------------- authenticated API
$login = http('POST', "$api/auth/login", ['firm' => $S['firm_slug'], 'phone' => $S['admin_phone'], 'secret' => $S['admin_password'], 'client' => 'web']);
$tok = $login['json']['data']['token'] ?? null;
check('S11 admin login over HTTPS', $tok !== null, (string)$login['status']);
$A = ["Authorization: Bearer $tok"];
$me = http('GET', "$api/me", null, $A);
check('S11 authenticated /me (Authorization survives LiteSpeed rewrite)', $me['status'] === 200 && ($me['json']['data']['user']['role'] ?? '') === 'ADMIN', (string)$me['status']);
$nf = http('POST', "$api/auth/login", ['phone' => $S['admin_phone'], 'secret' => $S['admin_password'], 'client' => 'web']);
$nfTok = $nf['json']['data']['token'] ?? null;
check('single-site login: firm found from mobile + password (no firm code)', $nf['status'] === 200 && ($nf['json']['data']['user']['firm']['slug'] ?? '') === $S['firm_slug'] && ($nf['json']['data']['user']['role'] ?? '') === 'ADMIN', (string)$nf['status']);
if ($nfTok) http('POST', "$api/auth/logout", [], ["Authorization: Bearer $nfTok"]);
check('anonymous protected call refused', http('GET', "$api/workers")['status'] === 401);
check('wrong password → generic 401', (http('POST', "$api/auth/login", ['firm' => $S['firm_slug'], 'phone' => $S['admin_phone'], 'secret' => 'Wrong' . bin2hex(random_bytes(4)) . '9', 'client' => 'web'])['json']['error']['code'] ?? '') === 'login_failed');
$sys = http('GET', "$api/admin/system", null, $A);
$sd = $sys['json']['data'] ?? [];
check('upgrade system: Admin → System shows app + DB version, nothing pending, history present', $sys['status'] === 200 && !empty($sd['app_version']) && !empty($sd['db_version']) && ($sd['pending'] ?? ['x']) === [] && isset($sd['runs']), ($sd['app_version'] ?? '?') . ' / ' . ($sd['db_version'] ?? '?') . ' / last ' . ($sd['last_upgrade']['status'] ?? '-'));
$hh = http('GET', "$api/health")['json']['data'] ?? [];
check('health: upgrade_pending is false', array_key_exists('upgrade_pending', $hh) && $hh['upgrade_pending'] === false);
$sc = http('GET', "$api/admin/security-check", null, $A);
$rows = $sc['json']['data']['results'] ?? [];
check('S4 Admin → Security check PASS on the real host', ($sc['json']['data']['overall'] ?? '') === 'PASS', ($sc['json']['data']['overall'] ?? $sc['status']) . ', ' . count($rows) . ' probes, method ' . ($sc['json']['data']['method'] ?? '?'));
$results[] = ['check' => 'S4 probe table', 'status' => 'INFO', 'detail' => json_encode(array_map(fn($x) => [$x['path'], $x['status'], $x['state']], $rows))];
$err = http('GET', "$api/finance/pnl", null, $A); // missing month → validation error, must carry no internals
check('generic errors (no file paths / class names)', !str_contains($err['body'], '.php') && !str_contains($err['body'], 'Exception'), (string)$err['status']);
$ov = http('GET', "$api/admin/overview", null, $A);
check('S11 admin overview loads', $ov['status'] === 200, (string)$ov['status']);
$up = http('GET', "$api/admin/audit", null, $A);
check('audit trail readable by Admin', $up['status'] === 200, (string)$up['status']);

if ($mutate) {
    echo "Mutating checks (staging test data, labelled STAGING-TEST)\n";
    $ph = fn() => '9' . str_pad((string)random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT);
    $pw = fn() => 'Tst' . bin2hex(random_bytes(6)) . '7';
    // second firm through the separate platform control plane
    $pl = http('POST', "$api/platform/login", ['email' => $S['platform_email'], 'password' => $S['platform_password']]);
    $pt = $pl['json']['data']['token'] ?? null;
    check('platform operator login (separate control plane)', $pt !== null, (string)$pl['status']);
    check('firm admin token is not a platform token', http('GET', "$api/platform/tenants", null, $A)['status'] === 401);
    $bPhone = $ph(); $bPw = $pw();
    $nf = http('POST', "$api/platform/tenants", ['slug' => 'lh-staging-b' . bin2hex(random_bytes(2)), 'name_hi' => 'टेस्ट फर्म B', 'name_en' => 'STAGING-TEST Firm B', 'admin_phone' => $bPhone, 'admin_name' => 'Firm B Admin (test)', 'admin_password' => $bPw], ["Authorization: Bearer $pt"]);
    $bSlug = null; foreach ([$nf] as $_) $bSlug = $nf['status'] === 200 ? json_decode(json_encode($nf['json']), true) : null;
    check('second firm created', $nf['status'] === 200, (string)$nf['status']);
    $slugB = null;
    // read back slug from platform list
    $lst = http('GET', "$api/platform/tenants", null, ["Authorization: Bearer $pt"]);
    foreach (($lst['json']['data']['tenants'] ?? $lst['json']['data'] ?? []) as $t) if (($t['name_en'] ?? '') === 'STAGING-TEST Firm B') $slugB = $t['slug'];
    $lb = http('POST', "$api/auth/login", ['firm' => $slugB, 'phone' => $bPhone, 'secret' => $bPw, 'client' => 'web']);
    $Bt = $lb['json']['data']['token'] ?? null;
    if ($Bt && ($lb['json']['data']['user']['must_change_secret'] ?? false)) { $nb = $pw(); http('POST', "$api/auth/secret/change", ['current' => $bPw, 'new' => $nb], ["Authorization: Bearer $Bt"]); }
    $B = ["Authorization: Bearer $Bt"];
    // firm A data
    $v = http('POST', "$api/venues", ['name_hi' => 'टेस्ट गार्डन', 'name_en' => 'STAGING-TEST Garden', 'lat' => 27.553, 'lng' => 76.634, 'radius_m' => 150], $A)['json']['data']['venue']['id'] ?? null;
    $e = http('POST', "$api/events", ['title' => 'STAGING-TEST event', 'start_date' => gmdate('Y-m-d'), 'end_date' => gmdate('Y-m-d')], $A)['json']['data']['event']['id'] ?? null;
    $s = http('POST', "$api/sites", ['event_id' => $e, 'venue_id' => $v, 'starts_at' => gmdate('Y-m-d') . 'T00:30:00Z', 'ends_at' => gmdate('Y-m-d') . 'T23:00:00Z'], $A)['json']['data']['site']['id'] ?? null;
    check('firm A: venue/event/site created', $v && $e && $s);
    $wPin = '4' . random_int(10000, 99999); $wPhone = $ph();
    $w = http('POST', "$api/workers", ['name_hi' => 'टेस्ट लेबर', 'name_en' => 'STAGING-TEST Labour', 'phone' => $wPhone, 'rate_paise' => 80000, 'rate_from' => '2026-01-01', 'create_login' => 1, 'pin' => $wPin], $A);
    $wid = $w['json']['data']['worker']['id'] ?? null;
    check('firm A: labour with PIN login created', $wid !== null, (string)$w['status']);
    // firm isolation over real HTTPS
    if ($Bt) {
        $iso = [];
        foreach ([['GET', "/workers/$wid/ledger"], ['GET', "/sites/$s/close-check"], ['GET', "/stock/sites/$s/reconcile"], ['GET', "/food/sites/$s/summary?date=" . gmdate('Y-m-d')], ['POST', "/workers/$wid/rate", ['rate_paise' => 90000, 'effective_from' => '2026-11-01']], ['POST', "/assignments", ['worker_id' => $wid, 'event_site_id' => $s, 'business_date' => gmdate('Y-m-d'), 'shift_kind' => 'DAY']]] as $c) {
            $x = http($c[0], $api . $c[1], $c[2] ?? null, $B);
            if (!in_array($x['status'], [401, 403, 404], true)) $iso[] = "{$c[0]} {$c[1]}={$x['status']}";
        }
        check('firm B admin cannot read/write firm A records (6 calls)', !$iso, implode(', ', $iso));
        check('firm B sees none of firm A workers', count(http('GET', "$api/workers", null, $B)['json']['data']['workers'] ?? [1]) === 0);
    } else check('firm B login', false, (string)$lb['status']);
    // roles: manager (no site granted) and driver template
    $mk = function (string $tpl) use ($api, $A, $ph, $pw, $S): ?array {
        $p = $ph(); $t = $pw();
        $r = http('POST', "$api/staff", ['role' => 'MANAGER', 'name' => "STAGING-TEST $tpl", 'phone' => $p, 'password' => $t, 'template' => $tpl], $A);
        if ($r['status'] !== 200) return null;
        $l = http('POST', "$api/auth/login", ['firm' => $S['firm_slug'], 'phone' => $p, 'secret' => $t, 'client' => 'web']);
        $k = $l['json']['data']['token'] ?? null; $n = $pw();
        http('POST', "$api/auth/secret/change", ['current' => $t, 'new' => $n], ["Authorization: Bearer $k"]);
        return ["Authorization: Bearer $k"];
    };
    $M = $mk('site_manager'); $D = $mk('driver');
    $deny = [];
    foreach ([['POST', '/admin/settings', ['day_shift_start' => '07:00']], ['POST', "/workers/$wid/rate", ['rate_paise' => 1000, 'effective_from' => '2026-11-01']], ['GET', '/users'], ['GET', "/workers/$wid/ledger"], ['GET', '/admin/security-check'], ['POST', '/advances/pay', ['worker_id' => $wid, 'amount_paise' => 1000, 'pay_account' => 'CASH']], ['GET', "/sites/$s/close-check"]] as $c) {
        foreach (['MANAGER' => $M, 'DRIVER' => $D] as $role => $H) {
            $x = http($c[0], $api . $c[1], $c[2] ?? null, $H);
            if (!in_array($x['status'], [401, 403], true)) $deny[] = "$role {$c[0]} {$c[1]}={$x['status']}";
        }
    }
    check('manager/driver refused admin-only, pay and out-of-scope site calls (14 calls)', $M && $D && !$deny, implode(', ', $deny));
    // Staff & Labour (v0.4): Admin onboards a no-phone labour profile; the list shows it; a Manager is refused (403, not 500)
    $ob = http('POST', "$api/staff/onboard", ['name_hi' => 'STAGING-TEST बिना फ़ोन ' . bin2hex(random_bytes(3)), 'phone_type' => 'NONE', 'staff_type' => 'GENERAL_LABOUR', 'rate_paise' => 70000], $A);
    $obId = $ob['json']['data']['worker']['id'] ?? null;
    $lst = http('GET', "$api/staff", null, $A);
    $inList = $obId && in_array($obId, array_column($lst['json']['data']['staff'] ?? [], 'id'), true);
    $mOb = $M ? http('POST', "$api/staff/onboard", ['name_hi' => 'x'], $M)['status'] : 0;
    check('staff: Admin onboards no-phone labour (profile + rate, no login); visible in Staff & Labour; Manager refused 403', $ob['status'] === 200 && $inList && is_array($ob['json']['data'] ?? null) && array_key_exists('user', $ob['json']['data']) && $ob['json']['data']['user'] === null && $mOb === 403, "$ob[status]/" . ($inList ? 'listed' : 'missing') . "/$mOb");
    check('DRIVER is a MANAGER role, not a fourth role', (http('GET', "$api/me", null, $D)['json']['data']['user']['role'] ?? '') === 'MANAGER');
    check('no fourth role accepted', http('POST', "$api/staff", ['role' => 'DRIVER', 'name' => 'x', 'phone' => $ph(), 'password' => $pw()], $A)['status'] === 422);
    // labour: web refused; mobile login with device binding
    $lw = http('POST', "$api/auth/login", ['phone' => $wPhone, 'secret' => $wPin, 'client' => 'web']);
    $LW = ["Authorization: Bearer " . ($lw['json']['data']['token'] ?? 'x')];
    $lwDuty = http('POST', "$api/duty/start", [], $LW); $lwWorkers = http('GET', "$api/workers", null, $LW); $lwOwn = http('GET', "$api/me/ledger", null, $LW);
    check('labour web: own data only (ledger 200; duty start + workers list refused: labour_app_only)', $lw['status'] === 200 && $lwOwn['status'] === 200
        && ($lwDuty['json']['error']['code'] ?? '') === 'labour_app_only' && ($lwWorkers['json']['error']['code'] ?? '') === 'labour_app_only', "$lw[status]/$lwOwn[status]/$lwDuty[status]/$lwWorkers[status]");
    http('POST', "$api/auth/logout", [], $LW);
    $dev = 'stg-install-' . bin2hex(random_bytes(10));
    $ll = http('POST', "$api/auth/login", ['firm' => $S['firm_slug'], 'phone' => $wPhone, 'secret' => $wPin, 'client' => 'mobile', 'install_id' => $dev]);
    $L = ["Authorization: Bearer " . ($ll['json']['data']['token'] ?? ''), "X-Device-Id: $dev"];
    check('labour mobile login + own dashboard', http('GET', "$api/me/dashboard", null, $L)['status'] === 200);
    check('labour token without device id refused', http('GET', "$api/me", null, ["Authorization: Bearer " . ($ll['json']['data']['token'] ?? '')])['status'] === 401);
    check('labour refused on staff routes', http('GET', "$api/workers", null, $L)['status'] === 403 && http('GET', "$api/admin/overview", null, $L)['status'] === 403);
    $sec = http('POST', "$api/auth/login", ['firm' => $S['firm_slug'], 'phone' => $wPhone, 'secret' => $wPin, 'client' => 'mobile', 'install_id' => 'stg-second-' . bin2hex(random_bytes(8))]);
    check('second phone → pending Admin approval, no session', ($sec['json']['error']['code'] ?? '') === 'device_change_pending' && !isset($sec['json']['data']['token']));
}

$summary = ['base' => $base, 'env' => $env, 'ran_at' => gmdate('c'), 'total' => count(array_filter($results, fn($r) => $r['status'] !== 'INFO')), 'fail' => $fail, 'results' => $results];
if (isset($o['json'])) file_put_contents($o['json'], json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
printf("\n%s: %d checks, %d fail\n", $base, $summary['total'], $fail);
exit($fail ? 1 : 0);
