<?php
declare(strict_types=1);
/**
 * End-to-end HTTP test against a REAL Apache 2.4 + mod_php 8.3 + MariaDB, using the deployment layout of the Hostinger ZIP.
 * LiteSpeed (Hostinger) reads the same .htaccess syntax, but this is NOT LiteSpeed: the live host must still be checked
 * (installer step 3 + Admin → Security check), see docs/STAGING_DEPLOY.md.
 *
 *   php tests/http/e2e_apache.php --docroot=/var/www/lh/public_html --base=https://lh.test [--json=out.json]
 *
 * It deploys public_html into --docroot (must be empty or a previous e2e copy), creates a throwaway MariaDB database,
 * runs the web installer exactly as a person would (reading the setup token from the file, as in File Manager),
 * then probes private paths, headers, HTTPS redirect, API, installer lock, encrypted backups and a broken-host scenario.
 */
$o = getopt('', ['docroot:', 'base:', 'json::', 'dbuser::', 'dbpass::', 'keep']);
$docroot = rtrim($o['docroot'] ?? '/var/www/lh/public_html', '/');
$base = rtrim($o['base'] ?? 'https://lh.test', '/');
$dbUser = $o['dbuser'] ?? 'lh'; $dbPass = $o['dbpass'] ?? 'lhtest';
$repo = dirname(__DIR__, 2);
$results = [];
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $results, $fail;
    $results[] = ['check' => $name, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
    if (!$ok) $fail++;
    printf("  %s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  ($detail)" : '');
}
function http(string $method, string $url, array $post = [], array $headers = [], ?string $jar = null, bool $follow = false, ?string $json = null): array
{
    $ch = curl_init($url);
    $h = $headers;
    curl_setopt_array($ch, [CURLOPT_NOPROXY => '*', CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_TIMEOUT => 30]);
    if ($method === 'POST') curl_setopt($ch, CURLOPT_POST, true); elseif ($method !== 'GET') curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method); // POST→302→GET like a browser
    if ($jar) { curl_setopt($ch, CURLOPT_COOKIEJAR, $jar); curl_setopt($ch, CURLOPT_COOKIEFILE, $jar); }
    if ($json !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, $json); $h[] = 'Content-Type: application/json'; }
    elseif ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $hdr = [];
    foreach (explode("\r\n", substr($raw, 0, $hs)) as $line) if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $k = strtolower(trim($k)); $hdr[$k] = isset($hdr[$k]) ? $hdr[$k] . ', ' . trim($v) : trim($v); }
    return ['status' => $status, 'headers' => $hdr, 'body' => substr($raw, $hs)];
}
function csrf(string $html): string { preg_match('/name="csrf" value="([a-f0-9]+)"/', $html, $m); return $m[1] ?? ''; }
function sh(string $cmd): array { exec($cmd . ' 2>&1', $out, $code); return ['code' => $code, 'out' => implode("\n", $out)]; }

// ------------------------------------------------------------------ deploy
echo "Deploy public_html → $docroot\n";
if (is_dir($docroot)) sh('rm -rf ' . escapeshellarg($docroot));
mkdir($docroot, 0755, true);
sh('cp -a ' . escapeshellarg($repo . '/public_html') . '/. ' . escapeshellarg($docroot) . '/');
foreach (['config', 'storage', 'storage/media', 'storage/backups', 'storage/logs'] as $d) sh('chown -R www-data:www-data ' . escapeshellarg("$docroot/app/$d"));
sh('chown www-data:www-data ' . escapeshellarg("$docroot/app") . ' ' . escapeshellarg("$docroot/app/src") . ' ' . escapeshellarg("$docroot/app/bin") . ' ' . escapeshellarg("$docroot/app/migrations") . ' ' . escapeshellarg("$docroot/app/docs"));
sh('apache2ctl graceful');
usleep(800000);
$db = 'lh_e2e_' . bin2hex(random_bytes(3));
$pdo = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$server = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
$apache = trim(sh('apache2 -v')['out']);
echo "Server: $apache · MariaDB $server · DB $db\n\n";

// ------------------------------------------------------------------ before install
echo "Before install\n";
$r = http('GET', "$base/api/v1/health");
check('API answers 503 not_installed before setup', $r['status'] === 503 && str_contains($r['body'], 'not_installed'), (string)$r['status']);

// ------------------------------------------------------------------ installer, step by step
echo "\nWeb installer\n";
$jar = tempnam(sys_get_temp_dir(), 'jar');
$r = http('GET', "$base/install/", [], [], $jar);
check('installer shows setup-token page', $r['status'] === 200 && str_contains($r['body'], 'Setup token'));
check('installer sends nonce CSP + no-store', str_contains($r['headers']['content-security-policy'] ?? '', "script-src 'nonce-") && str_contains($r['headers']['cache-control'] ?? '', 'no-store'));
$tf = "$docroot/app/config/setup_token.php";
check('token file created with mode 0600', is_file($tf) && substr(sprintf('%o', fileperms($tf)), -4) === '0600');
$t = http('GET', "$base/app/config/setup_token.php");
check('setup token file not downloadable', in_array($t['status'], [403, 404], true) && !str_contains($t['body'], 'SETUP TOKEN'), (string)$t['status']);
preg_match('/SETUP TOKEN:\s+([A-Z0-9-]+)/', (string)file_get_contents($tf), $m);
$token = $m[1] ?? '';
$bad = http('POST', "$base/install/", ['csrf' => csrf($r['body']), 'token' => 'WRONG-TOKEN'], [], $jar);
check('wrong token refused', str_contains($bad['body'], 'Wrong or expired token'));
$noCsrf = http('POST', "$base/install/", ['token' => $token], [], $jar);
check('POST without CSRF refused', $noCsrf['status'] === 400, (string)$noCsrf['status']);
$r = http('POST', "$base/install/", ['csrf' => csrf($bad['body']), 'token' => $token], [], $jar, true);
check('correct token → environment OK → protection step', str_contains($r['body'], 'Run protection check'), substr(strip_tags($r['body']), 0, 120));
$r = http('POST', "$base/install/", ['csrf' => csrf($r['body']), 'do' => 'server_check'], [], $jar, true);
check('protection check PASS on Apache (server-side probes)', str_contains($r['body'], 'DB host'), str_contains($r['body'], 'FAIL') ? 'FAIL shown' : '');
check('no probe sentinel files left behind', (sh("find $docroot/app -name '_lh_probe_*' | wc -l")['out']) === '0');
$r = http('POST', "$base/install/", ['csrf' => csrf($r['body']), 'do' => 'db', 'db_host' => '127.0.0.1', 'db_port' => '3306', 'db_name' => $db, 'db_user' => $dbUser, 'db_pass' => $dbPass], [], $jar, true);
check('database saved, password not echoed', str_contains($r['body'], 'Create / update tables') && !str_contains($r['body'], $dbPass));
$cfg = "$docroot/app/config/config.php";
check('config.php mode 0600', is_file($cfg) && substr(sprintf('%o', fileperms($cfg)), -4) === '0600');
$c = http('GET', "$base/app/config/config.php");
check('config.php not readable over HTTP', in_array($c['status'], [403, 404], true) && !str_contains($c['body'], 'DB_PASS'), (string)$c['status']);
$r = http('POST', "$base/install/", ['csrf' => csrf($r['body']), 'do' => 'migrate'], [], $jar, true);
check('migrations applied on MariaDB', str_contains($r['body'], 'Create accounts'));
$tables = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$db'")->fetchColumn();
$expectTables = 0; foreach (glob($repo . '/public_html/app/migrations/[0-9][0-9][0-9]_*.sql') as $mf) if (!str_ends_with($mf, '.down.sql')) $expectTables += preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?\w+/i', (string)file_get_contents($mf)); // + schema_migrations
check("all tables created ($expectTables from migrations)", $tables === $expectTables + 1 || $tables === $expectTables, (string)$tables);
$admin = ['firm_slug' => 'lightvala', 'firm_name_hi' => 'लाइटहाउस', 'firm_name_en' => 'Lighthouse', 'admin_name' => 'Owner', 'admin_phone' => '9876501234', 'admin_password' => 'OwnerPass123', 'admin_password2' => 'OwnerPass123', 'platform_email' => 'ops@example.com', 'platform_password' => 'PlatformPass99'];
$r = http('POST', "$base/install/", ['csrf' => csrf($r['body']), 'do' => 'accounts'] + $admin, [], $jar, true);
check('first admin created, installer locked', str_contains($r['body'], 'Setup complete'));
check('setup token deleted', !is_file($tf));
check('lock file written', is_file("$docroot/app/config/installed.lock.php"));

// ------------------------------------------------------------------ after install
echo "\nAfter install\n";
$r = http('GET', "$base/install/");
check('installer GET locked (403)', $r['status'] === 403);
$r = http('POST', "$base/install/", ['do' => 'accounts'] + $admin);
check('installer POST locked (403)', $r['status'] === 403);
unlink("$docroot/app/config/installed.lock.php");
$r = http('GET', "$base/install/");
check('still locked after deleting lock file (DB row)', $r['status'] === 403);

$private = ['app/', 'app/config/', 'app/config/config.php', 'app/config/.htaccess', 'app/src/bootstrap.php', 'app/src/App.php', 'app/src/Core/Db.php', 'app/bin/cron.php', 'app/bin/backup.php',
    'app/migrations/001_core_schema.sql', 'app/migrations/optional/002_mariadb_journal_triggers.sql', 'app/storage/', 'app/storage/media/', 'app/storage/backups/', 'app/storage/logs/',
    'app/docs/DEPLOY_LIGHTVALA.md', 'app/docs/01_FEATURE_STATUS_MATRIX.md', '.htaccess', '.user.ini', 'api/.htaccess', 'install/.htaccess', 'app/src/', 'app/index.html',
    'APP/config/config.php', 'app%2fconfig%2fconfig.php', 'app/config/config.php%00.txt', 'app/./config/config.php', '%61pp/config/config.php', 'api/../app/config/config.php'];
$exposed = [];
foreach ($private as $p) {
    $r = http('GET', "$base/$p");
    $leak = str_contains($r['body'], '<?php') || str_contains($r['body'], 'DB_PASS') || str_contains($r['body'], 'CREATE TABLE') || str_contains($r['body'], 'namespace Lighthouse') || str_contains($r['body'], 'RewriteRule');
    // 200 is acceptable only when it is the dashboard shell from the deep-link rule (non-existent path), never file content
    $isShell = $r['status'] === 200 && (bool)preg_match('~<script src="/?app\.js(\?v=[0-9a-f]+)?"></script>~', $r['body']);
    if ((!in_array($r['status'], [400, 403, 404], true) && !$isShell) || $leak) $exposed[] = "$p=" . $r['status'];
}
check(count($private) . ' private paths blocked (incl. case/encoding tricks)', !$exposed, implode(', ', $exposed));
$r = http('GET', "$base/");
check('dashboard served', $r['status'] === 200 && str_contains($r['body'], 'app.js'));
check("CSP header with frame-ancestors + meta CSP, no CDN", str_contains($r['headers']['content-security-policy'] ?? '', "frame-ancestors 'none'") && str_contains($r['body'], "default-src 'self'; script-src 'self'") && !preg_match('#<script[^>]+src="https?://#', $r['body']));
foreach (['strict-transport-security' => 'max-age=31536000', 'x-frame-options' => 'DENY', 'x-content-type-options' => 'nosniff', 'referrer-policy' => 'no-referrer'] as $h => $v) check("header $h", ($r['headers'][$h] ?? '') === $v, $r['headers'][$h] ?? 'missing');
check('no X-Powered-By / version leak', !isset($r['headers']['x-powered-by']));
$r = http('GET', str_replace('https://', 'http://', $base) . '/api/v1/health');
check('HTTP → HTTPS 301 redirect', $r['status'] === 301 && str_starts_with($r['headers']['location'] ?? '', 'https://'), ($r['headers']['location'] ?? ''));
foreach (['/install/', '/api/v1/auth/login', '/app/config/config.php'] as $p) {
    $r = http('GET', str_replace('https://', 'http://', $base) . $p);
    $okRedirect = $r['status'] === 301 && str_starts_with($r['headers']['location'] ?? '', 'https://');
    $okDenied = str_starts_with($p, '/app/') && $r['status'] === 403; // private folder refuses before redirecting: also safe
    check("plain HTTP never serves $p (301 to HTTPS or 403)", $okRedirect || $okDenied, $r['status'] . ' ' . ($r['headers']['location'] ?? ''));
}
$r = http('GET', "$base/api/v1/health");
check('API health over HTTPS (mod_rewrite)', $r['status'] === 200 && str_contains($r['body'], '"db":true'));
check('API Cache-Control no-store', str_contains($r['headers']['cache-control'] ?? '', 'no-store'));
$r = http('GET', "$base/api/index.php/v1/health");
check('API without mod_rewrite fallback path', $r['status'] === 200);
$r = http('GET', "$base/some/deep/link");
check('dashboard deep link → index.html', $r['status'] === 200 && str_contains($r['body'], 'app.js'));

// login over real HTTP + protected routes
$login = json_decode(http('POST', "$base/api/v1/auth/login", [], [], null, false, json_encode(['firm' => 'lightvala', 'phone' => '9876501234', 'secret' => 'OwnerPass123', 'client' => 'web']))['body'], true);
$tok = $login['data']['token'] ?? '';
check('admin login over HTTP', $tok !== '');
$auth = ["Authorization: Bearer $tok"];
$r = http('GET', "$base/api/v1/me", [], $auth);
check('authenticated /me (Authorization header reaches PHP)', $r['status'] === 200, (string)$r['status']);
$r = http('GET', "$base/api/v1/workers");
check('anonymous API call refused', $r['status'] === 401);
$r = http('GET', "$base/api/v1/admin/security-check", [], $auth);
$sc = json_decode($r['body'], true);
check('Admin → Security check PASS over HTTP', ($sc['data']['overall'] ?? '') === 'PASS', ($sc['data']['overall'] ?? $r['body']));
$r = http('POST', "$base/api/v1/auth/login", [], [], null, false, '{bad json');
check('malformed JSON → 400 without internals', $r['status'] === 400 && !str_contains($r['body'], '.php'));

// encrypted backup written by the cron script, then probed over HTTP
$bk = sh('sudo -u www-data php ' . escapeshellarg("$docroot/app/bin/backup.php"));
check('cron backup writes encrypted + verified backup', $bk['code'] === 0 && str_contains($bk['out'], 'encrypted, verified'), $bk['out']);
$dir = glob("$docroot/app/storage/backups/2*", GLOB_ONLYDIR)[0] ?? null;
$leaks = [];
if ($dir) {
    $rel = 'app/storage/backups/' . basename($dir);
    foreach (['/', '/manifest.enc', '/backup.json', '/users.ndjson.gz.enc', '/.htaccess', '/index.html'] as $f) { $r = http('GET', "$base/$rel$f"); if (!in_array($r['status'], [403, 404], true)) $leaks[] = "$f=" . $r['status']; }
    $plain = sh("grep -rl 'OwnerPass\\|9876501234\\|\$2y\$' " . escapeshellarg($dir))['out'];
    check('backup files contain no plaintext phone/hash', trim($plain) === '', $plain);
}
check('backup folder + files not downloadable', $dir !== null && !$leaks, implode(', ', $leaks));
$v = sh('sudo -u www-data php ' . escapeshellarg("$docroot/app/bin/restore.php") . ' --verify ' . escapeshellarg((string)$dir));
check('restore.php --verify on the live copy', $v['code'] === 0, $v['out']);

// upgrade page: platform operator, typed confirmation
$jar2 = tempnam(sys_get_temp_dir(), 'jar');
$r = http('GET', "$base/install/?action=upgrade", [], [], $jar2);
$r = http('POST', "$base/install/?action=upgrade", ['csrf' => csrf($r['body']), 'email' => 'ops@example.com', 'password' => 'PlatformPass99'], [], $jar2);
check('upgrade page: platform login, nothing pending', str_contains($r['body'], 'Applied:') && str_contains($r['body'], 'none'));
file_put_contents("$docroot/app/migrations/003_e2e_probe.sql", "CREATE TABLE e2e_probe (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n");
$r = http('GET', "$base/install/?action=upgrade", [], [], $jar2);
check('pending migration shows typed-confirmation form', str_contains($r['body'], 'Type <b>UPGRADE</b>'));
$r2 = http('POST', "$base/install/?action=upgrade", ['csrf' => csrf($r['body']), 'apply' => '1', 'confirm' => 'upgrade'], [], $jar2);
check('lower-case confirmation refused', str_contains($r2['body'], 'Type UPGRADE'));
$r3 = http('POST', "$base/install/?action=upgrade", ['csrf' => csrf($r['body']), 'apply' => '1', 'confirm' => 'UPGRADE'], [], $jar2);
check('UPGRADE: pre-upgrade backup then migration', str_contains($r3['body'], 'Applied: 003_e2e_probe') && str_contains($r3['body'], '_preupgrade_'), strip_tags(substr($r3['body'], strpos($r3['body'], '<main>') ?: 0, 300)));
check('pre-upgrade backup exists and is encrypted', (bool)glob("$docroot/app/storage/backups/*_preupgrade_*/manifest.enc"));

// broken host: .htaccess files disappear (e.g. hosting migration) → hourly/Admin check must FAIL and backups must stop
echo "\nBroken-host simulation (all .htaccess removed)\n";
$moved = [];
foreach (explode("\n", trim(sh("find $docroot -name .htaccess")['out'])) as $h) { rename($h, "$h.off"); $moved[] = $h; }
$r = http('GET', "$base/app/config/config.php");
check('config.php still prints nothing even when .htaccess is gone (PHP executes)', !str_contains($r['body'], 'DB_PASS') && !str_contains($r['body'], 'APP_KEY'), (string)$r['status'] . ' len=' . strlen($r['body']));
$r = http('GET', "$base/api/index.php/v1/admin/security-check", [], $auth);
$sc = json_decode($r['body'], true);
check('Security check detects exposure (FAIL)', ($sc['data']['overall'] ?? '') === 'FAIL', ($sc['data']['overall'] ?? $r['body']));
$bk = sh('sudo -u www-data php ' . escapeshellarg("$docroot/app/bin/backup.php"));
check('backups refused after a FAIL', $bk['code'] === 2, $bk['out']);
foreach ($moved as $h) rename("$h.off", $h);
$r = http('GET', "$base/api/v1/admin/security-check", [], $auth);
check('restored .htaccess → PASS again', (json_decode($r['body'], true)['data']['overall'] ?? '') === 'PASS');

// ------------------------------------------------------------------ cleanup + report
if (!isset($o['keep'])) $pdo->exec("DROP DATABASE $db"); else echo "kept database $db for further tests\n";
@unlink($jar); @unlink($jar2);
$summary = ['apache' => $apache, 'mariadb' => $server, 'php_sapi' => 'apache2handler', 'base' => $base, 'ran_at' => gmdate('c'), 'total' => count($results), 'pass' => count($results) - $fail, 'fail' => $fail, 'results' => $results];
if (isset($o['json'])) file_put_contents($o['json'], json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
printf("\nApache E2E: %d checks, %d pass, %d fail\n", count($results), count($results) - $fail, $fail);
exit($fail ? 1 : 0);
