<?php
declare(strict_types=1);
// public_html/install/index.php — one-time web installer + upgrade page (platform operator only after install).
$appRoot = dirname(__DIR__) . '/app';
if (!is_file($appRoot . '/src/bootstrap.php')) $appRoot = dirname(__DIR__); // source-tree layout
require $appRoot . '/src/bootstrap.php';

use Lighthouse\Core\{Config, Db, Migrator, Protection};
use Lighthouse\Install\Installer;

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
$nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; script-src 'nonce-$nonce'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$dev = getenv('LH_INSTALLER_DEV') === '1'; // local testing only (allows http + PostgreSQL); never set on Hostinger
$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTPS'] ?? '') === '1' || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
if (!preg_match('/^[a-z0-9.\-]+(:\d{1,5})?$/', $host)) { http_response_code(400); exit('Bad host'); }
$appUrl = ($https ? 'https://' : 'http://') . $host;

session_name('LHINSTALL');
session_set_cookie_params(['lifetime' => 0, 'path' => '/install/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
$S = &$_SESSION;
$S['csrf'] ??= bin2hex(random_bytes(16));
$action = $_GET['action'] ?? '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function csrf(): string { return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'; }
function page(string $title, string $body, int $code = 200): never
{
    global $nonce;
    http_response_code($code);
    echo '<!doctype html><html lang="hi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($title) . ' · Lighthouse setup</title>'
        . '<style>body{font-family:"Noto Sans Devanagari",system-ui,sans-serif;background:#f4f7f8;color:#173244;margin:0}main{max-width:760px;margin:24px auto;padding:0 16px}'
        . '.card{background:#fff;border:1px solid #e3ebef;border-radius:16px;padding:18px;margin:14px 0}h1{font-size:22px}label{display:block;font-size:14px;color:#657789;margin:10px 0 4px}'
        . 'input{width:100%;box-sizing:border-box;padding:10px;border:1px solid #cfdde3;border-radius:10px;font-size:16px}button{background:#0f967d;color:#fff;border:0;border-radius:10px;padding:11px 18px;font-weight:700;font-size:16px;margin-top:14px;cursor:pointer}'
        . '.ok{color:#087c67}.bad{color:#b4433a;font-weight:700}.warn{background:#fff2df;border-radius:10px;padding:10px}code{background:#eef2f4;padding:2px 5px;border-radius:5px}table{width:100%;border-collapse:collapse}td{padding:5px;border-bottom:1px solid #eef2f4;font-size:14px}</style>'
        . '</head><body><main><h1>लाइटहाउस सेटअप · Lighthouse setup</h1>' . $body . '</main></body></html>';
    exit;
}
function stepsDone(array $S): string
{
    $steps = ['token' => '1 Token', 'env' => '2 Environment', 'protection' => '3 Private-file protection', 'db' => '4 Database', 'migrated' => '5 Migrations', 'done' => '6 Admin'];
    $out = '<p>';
    foreach ($steps as $k => $l) $out .= (!empty($S[$k]) ? '✅ ' : '⬜ ') . e($l) . ' &nbsp; ';
    return $out . '</p>';
}

// Locked installer: refuse everything (any method) before looking at input — except the upgrade page.
if ($action !== 'upgrade' && Installer::isLocked()) {
    page('Locked', '<div class="card"><p class="bad">Setup is complete and permanently locked.</p><p>सेटअप पूरा हो चुका है और यह पेज बंद है।</p>'
        . '<p>To apply database updates after uploading a new version, use <a href="?action=upgrade">upgrade</a> (platform operator login).</p></div>', 403);
}
if ($post && !hash_equals($S['csrf'], (string)($_POST['csrf'] ?? ''))) page('Error', '<p class="bad">Session expired. Reload the page.</p>', 400);

// =============================================================== UPGRADE MODE (after install)
if ($action === 'upgrade') {
    if (!is_file(Config::configFile())) page('Upgrade', '<p class="bad">Not installed yet.</p>', 404);
    Config::load(Config::configFile());
    $db = Db::get();
    if ($post && isset($_POST['email'])) {
        try { \Lighthouse\Auth\RateLimit::hit('install-upgrade:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 10, 900); }
        catch (\Throwable) { page('Upgrade', '<p class="bad">Too many attempts. Try again in 15 minutes.</p>', 429); }
        $a = $db->one("SELECT * FROM platform_admins WHERE email = ? AND status = 'ACTIVE'", [strtolower(trim((string)$_POST['email']))]);
        if ($a && password_verify((string)$_POST['password'], $a['password_hash'])) { session_regenerate_id(true); $S['upgrade_admin'] = $a['id']; }
        else { usleep(400000); page('Upgrade', '<p class="bad">Login failed.</p><p><a href="?action=upgrade">Back</a></p>', 401); }
    }
    if (empty($S['upgrade_admin'])) {
        page('Upgrade', '<div class="card"><p>Platform operator login (created during setup). Used only to apply new database migrations after uploading a new version.</p><form method="post">' . csrf()
            . '<label>Email</label><input name="email" type="email" required autocomplete="username"><label>Password</label><input name="password" type="password" required autocomplete="current-password"><button>Login</button></form></div>');
    }
    $m = new Migrator($db);
    if ($post && ($_POST['apply'] ?? '') === '1') {
        try {
            $r = \Lighthouse\Core\Upgrade::run($db, (string)($_POST['confirm'] ?? ''), 'platform:' . $S['upgrade_admin']);
            $msg = '<p class="ok">Applied: ' . e(implode(', ', $r['applied']) ?: 'nothing') . '</p>'
                . ($r['backup'] ? '<p>Encrypted, verified pre-upgrade backup: <code>' . e($r['backup']) . '</code> (' . (int)$r['backup_rows'] . ' rows). Keep it until the new version is confirmed working.</p>' : '');
        } catch (\Throwable $ex) { $msg = '<p class="bad">' . e($ex->getMessage()) . '</p>'; }
    }
    $st = $m->status();
    $protOk = \Lighthouse\Modules\Cron::protectionOk();
    $rows = '';
    foreach ($st['pending'] as $p) $rows .= '<tr><td>' . e($p['version']) . '</td><td>' . ($p['destructive'] ? '<span class="bad">destructive</span>' : 'additive') . '</td></tr>';
    page('Upgrade', ($msg ?? '') . '<div class="card"><p>Applied: <code>' . e(implode(', ', $st['applied'])) . '</code></p><p>Pending:</p><table>' . ($rows ?: '<tr><td>none</td></tr>') . '</table>'
        . implode('', array_map(fn($p) => '<p class="bad">' . e($p) . '</p>', $st['problems']))
        . (!$protOk ? '<p class="bad">Private-file protection is not confirmed on this host. Sign in as firm Admin → Security check first. Upgrade is refused until it passes.</p>' : '')
        . ($st['pending'] && !$st['problems'] && $protOk ? '<div class="warn">Before any migration runs, an <b>encrypted pre-upgrade backup</b> is written and verified. Migrations are forward-only and never delete data. '
            . 'On MariaDB a failed migration cannot be undone by the database: roll back by restoring that backup into a new empty database (DEPLOY_LIGHTVALA.md §6a).</div><form method="post">' . csrf()
            . '<input type="hidden" name="apply" value="1"><label>Type <b>UPGRADE</b> to confirm</label><input name="confirm" autocomplete="off" required pattern="UPGRADE"><button>Back up, then apply ' . count($st['pending']) . ' pending migration(s)</button></form>' : '')
        . '</div>');
}

// =============================================================== LOCKED
if (Installer::isLocked()) {
    page('Locked', '<div class="card"><p class="bad">Setup is complete and permanently locked.</p><p>सेटअप पूरा हो चुका है और यह पेज बंद है।</p>'
        . '<p>To apply database updates after uploading a new version, use <a href="?action=upgrade">upgrade</a> (platform operator login).</p></div>', 403);
}

// =============================================================== STEP 1: setup token
if (empty($S['token'])) {
    $new = Installer::ensureToken();
    $err = '';
    if ($post && isset($_POST['token'])) {
        if (Installer::verifyToken((string)$_POST['token'])) { session_regenerate_id(true); $S['token'] = true; header('Location: ./'); exit; }
        $err = '<p class="bad">Wrong or expired token. / टोकन गलत है।</p>';
        usleep(500000);
    }
    page('Setup token', stepsDone($S) . $err . '<div class="card"><p><b>Hindi:</b> Hostinger <b>File Manager</b> में <code>public_html/app/config/setup_token.php</code> खोलें (Edit), उसमें लिखा <b>SETUP TOKEN</b> यहाँ डालें।</p>'
        . '<p><b>English:</b> open <code>public_html/app/config/setup_token.php</code> in Hostinger File Manager (Edit) and copy the SETUP TOKEN. This proves you control the hosting account.</p>'
        . ($new ? '<p class="ok">A new token was just generated.</p>' : '') . '<form method="post">' . csrf() . '<label>Setup token</label><input name="token" autocomplete="off" required placeholder="XXXXX-XXXXX-XXXXX-XXXXX"><button>Continue</button></form></div>');
}

// =============================================================== STEP 2: environment
$env = Installer::envChecks($https || $dev);
if (!$dev) $env['ext: pdo_mysql'] = extension_loaded('pdo_mysql');
$envOk = !in_array(false, $env, true);
$S['env'] = $envOk;
if (!$envOk) {
    $rows = '';
    foreach ($env as $k => $v) $rows .= '<tr><td>' . e($k) . '</td><td>' . ($v ? '<span class="ok">OK</span>' : '<span class="bad">FAIL</span>') . '</td></tr>';
    page('Environment', stepsDone($S) . '<div class="card"><p class="bad">Fix these in hPanel (PHP Configuration / SSL), then reload.</p><table>' . $rows . '</table></div>');
}

// =============================================================== STEP 3: private-file protection (must PASS)
if (empty($S['protection'])) {
    $out = '';
    if ($post && ($_POST['do'] ?? '') === 'server_check') {
        $res = Protection::check($appUrl);
        $S['last_check'] = $res;
        if ($res['overall'] === 'PASS') { $S['protection'] = $res; header('Location: ./'); exit; }
        if ($res['overall'] === 'UNREACHABLE') {
            $S['browser_planted'] = Protection::plant(); // the browser will request these same-origin
        }
    }
    if ($post && ($_POST['do'] ?? '') === 'browser_report' && !empty($S['browser_planted'])) {
        $report = json_decode((string)($_POST['report'] ?? '{}'), true) ?: [];
        $res = Protection::evaluateBrowserReport($S['browser_planted'], $report);
        Protection::cleanup($S['browser_planted']); unset($S['browser_planted']);
        $S['last_check'] = $res;
        if ($res['overall'] === 'PASS' && ($S['last_check_server_overall'] ?? '') !== 'FAIL') { $S['protection'] = $res; header('Location: ./'); exit; }
    }
    $last = $S['last_check'] ?? null;
    if ($last) {
        if ($last['method'] === 'server') $S['last_check_server_overall'] = $last['overall'];
        $rows = '';
        foreach ($last['results'] as $r) $rows .= '<tr><td><code>' . e($r['path']) . '</code></td><td>' . e((string)$r['status']) . '</td><td>' . ($r['state'] === 'PROTECTED' ? '<span class="ok">blocked</span>' : '<span class="bad">' . e($r['state']) . '</span>') . '</td></tr>';
        $out .= '<div class="card"><p>' . ($last['overall'] === 'FAIL' ? '<span class="bad">FAIL — private files are reachable over HTTP. Setup stopped. Do not continue until the <code>.htaccess</code> files from the ZIP are present (File Manager → show hidden files) and the host honours them.</span>' : ($last['overall'] === 'UNREACHABLE' ? '<span class="bad">The server could not reach its own URL.</span>' : '')) . ' (method: ' . e($last['method']) . ')</p><table>' . $rows . '</table></div>';
    }
    $browser = '';
    if (!empty($S['browser_planted'])) {
        $paths = json_encode(array_keys($S['browser_planted']));
        $browser = '<div class="card"><p>Checking from your browser instead (same website)…</p><form id="bf" method="post">' . csrf() . '<input type="hidden" name="do" value="browser_report"><input type="hidden" name="report" id="rep"></form></div>'
            . '<script nonce="' . e($nonce) . '">(async()=>{const p=' . $paths . ';const r={};for(const x of p){try{const res=await fetch("/"+x+"?t="+Date.now(),{cache:"no-store",redirect:"follow"});const t=await res.text();r[x]={status:res.status,body:t.slice(0,300)}}catch(e){r[x]={status:0,body:""}}}document.getElementById("rep").value=JSON.stringify(r);document.getElementById("bf").submit();})();</script>';
    }
    page('Protection check', stepsDone($S) . $out . $browser . '<div class="card"><p>The installer now proves that <code>app/</code> (config, code, storage, backups, logs) cannot be downloaded from <b>' . e($appUrl) . '</b>. Setup continues only if every probe is blocked.</p><form method="post">' . csrf() . '<input type="hidden" name="do" value="server_check"><button>Run protection check</button></form></div>');
}

// =============================================================== STEP 4: database
if (empty($S['db'])) {
    $err = '';
    if ($post && ($_POST['do'] ?? '') === 'db') {
        try {
            $driver = ($dev && ($_POST['db_driver'] ?? '') === 'pgsql') ? 'pgsql' : 'mysql';
            $S['db'] = Installer::saveDatabase($_POST, $appUrl, $driver);
            header('Location: ./'); exit;
        } catch (\Throwable $ex) { $err = '<p class="bad">' . e($ex->getMessage()) . '</p>'; }
    }
    page('Database', stepsDone($S) . $err . '<div class="card"><p>hPanel → Databases → MySQL Databases: create an <b>empty</b> database and user, then enter them here. The password is saved only in <code>app/config/config.php</code> (PHP, mode 0600) and is never shown again.</p><form method="post" autocomplete="off">' . csrf()
        . '<input type="hidden" name="do" value="db"><label>DB host</label><input name="db_host" value="localhost" required><label>DB port</label><input name="db_port" value="3306" required><label>DB name</label><input name="db_name" required placeholder="u123456789_lighthouse"><label>DB user</label><input name="db_user" required><label>DB password</label><input name="db_pass" type="password" required autocomplete="new-password">'
        . ($dev ? '<label>driver (dev only)</label><input name="db_driver" value="mysql">' : '') . '<button>Test &amp; save</button></form></div>');
}
Config::load(Config::configFile());

// =============================================================== STEP 5: migrations
$mig = new Migrator(Db::get());
$st = $mig->status();
if ($st['pending'] || $st['problems']) {
    $err = '';
    if ($post && ($_POST['do'] ?? '') === 'migrate') {
        try { $mig->applyPending(); header('Location: ./'); exit; } catch (\Throwable $ex) { $err = '<p class="bad">' . e($ex->getMessage()) . '</p>'; }
    }
    $rows = '';
    foreach ($st['pending'] as $p) $rows .= '<tr><td>' . e($p['version']) . '</td><td>' . ($p['destructive'] ? '<span class="bad">destructive</span>' : 'additive') . '</td></tr>';
    page('Migrations', stepsDone($S) . $err . '<div class="card"><p>Database: ' . e($S['db']['server_version'] ?? '') . ' · state ' . e($st['state']) . '</p><table>' . $rows . '</table>'
        . implode('', array_map(fn($p) => '<p class="bad">' . e($p) . '</p>', $st['problems']))
        . (!$st['problems'] ? '<form method="post">' . csrf() . '<input type="hidden" name="do" value="migrate"><button>Create / update tables</button></form>' : '') . '</div>');
}
$S['migrated'] = true;

// =============================================================== STEP 6: first firm + admin + platform operator, then LOCK
$err = '';
if ($post && ($_POST['do'] ?? '') === 'accounts') {
    try {
        $r = Installer::createFirstAccounts($_POST, $S['protection']);
        $cron = '/usr/bin/php ' . realpath(Config::appRoot() . '/bin/cron.php');
        $bk = '/usr/bin/php ' . realpath(Config::appRoot() . '/bin/backup.php');
        session_destroy();
        page('Done', '<div class="card"><p class="ok"><b>Setup complete. The installer is now locked.</b> / सेटअप पूरा, इंस्टॉलर बंद।</p>'
            . '<p>Next (hPanel → Advanced → Cron Jobs):</p><p>Every 5 minutes: <code>' . e($cron) . '</code></p><p>Daily (e.g. 02:30): <code>' . e($bk) . '</code></p>'
            . '<p>If hPanel shows a different PHP binary (e.g. <code>/opt/alt/php83/usr/bin/php</code>), use that path.</p><p><a href="/">Open the dashboard</a> and sign in with firm code <b>' . e(strtolower((string)$_POST['firm_slug'])) . '</b>, your mobile and password.</p></div>');
    } catch (\Throwable $ex) { $err = '<p class="bad">' . e($ex->getMessage()) . '</p>'; }
}
page('Admin', stepsDone($S) . $err . '<div class="card"><form method="post" autocomplete="off">' . csrf() . '<input type="hidden" name="do" value="accounts">'
    . '<h3>Firm / फर्म</h3><label>Firm code (login) e.g. lightvala</label><input name="firm_slug" required pattern="[a-z0-9][a-z0-9\-]{2,59}"><label>Firm name (Hindi)</label><input name="firm_name_hi" required><label>Firm name (English)</label><input name="firm_name_en" required>'
    . '<h3>First Admin / पहला एडमिन</h3><label>Name</label><input name="admin_name" required><label>Mobile</label><input name="admin_phone" inputmode="numeric" required><label>Password (≥10, letters + digits)</label><input name="admin_password" type="password" required autocomplete="new-password"><label>Repeat password</label><input name="admin_password2" type="password" required autocomplete="new-password">'
    . '<h3>Platform operator (SaaS owner, for new firms & upgrades)</h3><label>Email</label><input name="platform_email" type="email" required><label>Password (different from admin)</label><input name="platform_password" type="password" required autocomplete="new-password">'
    . '<button>Create accounts &amp; lock installer</button></form></div>');
