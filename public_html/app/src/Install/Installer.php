<?php
declare(strict_types=1);
namespace Lighthouse\Install;

use Lighthouse\Auth\AuthService;
use Lighthouse\Core\{Audit, Clock, Config, Db, Migrator, Protection, Util};
use Lighthouse\Modules\Setup;

/**
 * Web installer logic (no SSH, no build step). Used by public_html/install/index.php.
 *
 * Lock rules (permanent): installed.lock.php exists, OR config.php exists and the DB has install_state row 1.
 * Deleting only the lock file therefore does NOT re-open the installer while the database is installed.
 */
final class Installer
{
    public const TOKEN_TTL = 48 * 3600;
    public const TOKEN_MAX_ATTEMPTS = 10;

    public static function configDir(): string { return Config::appRoot() . '/config'; }
    public static function lockFile(): string { return self::configDir() . '/installed.lock.php'; }
    public static function tokenFile(): string { return self::configDir() . '/setup_token.php'; }

    public static function isLocked(): bool
    {
        if (is_file(self::lockFile())) return true;
        if (!is_file(Config::configFile())) return false;
        try {
            Config::load(Config::configFile());
            return (bool)Db::fromConfig()->val('SELECT 1 FROM install_state WHERE id = 1');
        } catch (\Throwable) {
            return false; // config present but DB unusable: allow re-entering DB details (still token-protected)
        }
    }

    // ------------------------------------------------------------------ setup token (proves File-Manager access)
    /** Creates the token file if missing/expired. Returns true if a NEW token was written. */
    public static function ensureToken(): bool
    {
        $t = self::readToken();
        if ($t && $t['expires'] > time() && $t['attempts'] < self::TOKEN_MAX_ATTEMPTS) return false;
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $tok = '';
        for ($i = 0; $i < 20; $i++) { $tok .= $alphabet[random_int(0, strlen($alphabet) - 1)]; if ($i % 5 === 4 && $i < 19) $tok .= '-'; }
        self::writeToken(['hash' => hash('sha256', $tok), 'expires' => time() + self::TOKEN_TTL, 'attempts' => 0], $tok);
        return true;
    }

    private static function readToken(): ?array
    {
        if (!is_file(self::tokenFile())) return null;
        $v = (static fn($f) => require $f)(self::tokenFile());
        return is_array($v) ? $v : null;
    }

    private static function writeToken(array $data, ?string $plain): void
    {
        $comment = $plain !== null
            ? "/*\n  LIGHTHOUSE SETUP TOKEN:  $plain\n  Valid until (UTC): " . gmdate('Y-m-d H:i', $data['expires']) . "\n  Type this token into https://<your-domain>/install/ . It is deleted automatically after setup.\n*/"
            : (self::tokenComment() ?? '/* token */');
        $body = "<?php\n$comment\nreturn " . var_export($data, true) . ";\n";
        if (!is_dir(self::configDir())) @mkdir(self::configDir(), 0750, true);
        file_put_contents(self::tokenFile(), $body, LOCK_EX);
        @chmod(self::tokenFile(), 0600);
    }

    private static function tokenComment(): ?string
    {
        $raw = @file_get_contents(self::tokenFile());
        return ($raw && preg_match('#/\*.*?\*/#s', $raw, $m)) ? $m[0] : null;
    }

    public static function verifyToken(string $input): bool
    {
        $t = self::readToken();
        if (!$t || $t['expires'] < time() || $t['attempts'] >= self::TOKEN_MAX_ATTEMPTS) return false;
        $ok = hash_equals($t['hash'], hash('sha256', strtoupper(trim($input))));
        if (!$ok) {
            $t['attempts']++;
            self::writeToken($t, null);
            if ($t['attempts'] >= self::TOKEN_MAX_ATTEMPTS) { @unlink(self::tokenFile()); self::ensureToken(); } // rotate after too many wrong tries
        }
        return $ok;
    }

    // ------------------------------------------------------------------ environment
    public static function envChecks(bool $https): array
    {
        $checks = [
            'PHP ≥ 8.3' => version_compare(PHP_VERSION, '8.3.0', '>='),
            'HTTPS' => $https,
        ];
        foreach (['pdo_mysql', 'mbstring', 'gd', 'sodium', 'fileinfo', 'curl', 'json'] as $ext) $checks["ext: $ext"] = extension_loaded($ext);
        $checks['app/config writable'] = is_writable(self::configDir());
        $checks['app/storage writable'] = is_writable(Config::appRoot() . '/storage');
        $checks['display_errors off'] = !filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN);
        return $checks;
    }

    // ------------------------------------------------------------------ database + config
    /**
     * Test the DB connection and write config.php. The password is only written to the 0600 PHP config file;
     * it is never echoed back, logged or stored elsewhere. Refuses non-empty non-Lighthouse databases.
     */
    public static function saveDatabase(array $in, string $appUrl, string $driver = 'mysql'): array
    {
        $host = trim((string)($in['db_host'] ?? 'localhost')); $port = (int)($in['db_port'] ?? ($driver === 'mysql' ? 3306 : 5432));
        $name = trim((string)($in['db_name'] ?? '')); $user = trim((string)($in['db_user'] ?? '')); $pass = (string)($in['db_pass'] ?? '');
        foreach (['db_host' => $host, 'db_name' => $name, 'db_user' => $user] as $k => $v) {
            if ($v === '' || !preg_match('/^[A-Za-z0-9_.\-]{1,120}$/', $v)) throw new \InvalidArgumentException("Invalid $k");
        }
        $siteHost = strtolower((string)parse_url($appUrl, PHP_URL_HOST));
        $env = (str_starts_with($siteHost, 'staging.') || str_starts_with($siteHost, 'stage.')) ? 'staging' : 'production'; // staging.<domain> installs run as staging
        $vals = ['APP_ENV' => $env, 'APP_KEY' => bin2hex(random_bytes(32)), 'APP_URL' => rtrim($appUrl, '/'), 'API_BASE_PATH' => '/api/v1',
            'DB_DRIVER' => $driver, 'DB_HOST' => $host, 'DB_PORT' => (string)$port, 'DB_NAME' => $name, 'DB_USER' => $user, 'DB_PASS' => $pass,
            'MEDIA_ROOT' => Config::appRoot() . '/storage/media', 'INSTALLED_CONFIG_AT' => gmdate('c')];
        // keep APP_KEY if a config already exists (re-entering DB details must not invalidate signed data)
        if (is_file(Config::configFile())) {
            $old = (static fn($f) => require $f)(Config::configFile());
            if (is_array($old) && !empty($old['APP_KEY'])) $vals['APP_KEY'] = $old['APP_KEY'];
        }
        foreach ($vals as $k => $v) Config::set($k, (string)$v);
        try { $db = Db::fromConfig(); } catch (\PDOException $e) { error_log("[lighthouse] installer DB connect: " . $e->getMessage()); throw new \RuntimeException("Database connection failed. Check host, name, user and password."); }
        $version = (string)$db->val($driver === 'mysql' ? 'SELECT VERSION()' : 'SHOW server_version');
        $st = (new Migrator($db))->status();
        if ($st['state'] === 'FOREIGN') throw new \RuntimeException($st['problems'][0]);
        Config::writePhp(Config::configFile(), $vals);
        Db::setInstance($db);
        return ['server_version' => $version, 'state' => $st['state'], 'pending' => array_column($st['pending'], 'version'), 'applied' => $st['applied']];
    }

    // ------------------------------------------------------------------ first admin + lock
    public static function createFirstAccounts(array $in, array $protection): array
    {
        $db = Db::get();
        if ($db->val('SELECT 1 FROM install_state WHERE id = 1')) throw new \RuntimeException('Already installed — installer locked.');
        if ((int)$db->val("SELECT COUNT(*) FROM users WHERE role = 'ADMIN'") > 0) throw new \RuntimeException('An admin already exists in this database — refusing to create another from the installer.');
        $slug = strtolower(trim((string)($in['firm_slug'] ?? '')));
        if (!preg_match('/^[a-z0-9][a-z0-9\-]{2,59}$/', $slug)) throw new \InvalidArgumentException('Firm code: 3-60 lowercase letters, digits or hyphens');
        $phone = AuthService::normalizePhone((string)($in['admin_phone'] ?? ''));
        $pw = (string)($in['admin_password'] ?? '');
        if ($pw !== (string)($in['admin_password2'] ?? '')) throw new \InvalidArgumentException('Admin passwords do not match');
        AuthService::validateSecret('ADMIN', $pw);
        $email = strtolower(trim((string)($in['platform_email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Platform operator email is invalid');
        $ppw = (string)($in['platform_password'] ?? '');
        AuthService::validateSecret('ADMIN', $ppw);
        if (hash_equals($pw, $ppw)) throw new \InvalidArgumentException('Use different passwords for firm admin and platform operator');
        $nameHi = trim((string)($in['firm_name_hi'] ?? '')); $nameEn = trim((string)($in['firm_name_en'] ?? ''));
        $adminName = trim((string)($in['admin_name'] ?? ''));
        if ($nameHi === '' || $nameEn === '' || $adminName === '') throw new \InvalidArgumentException('Firm names and admin name are required');
        $res = $db->tx(function (Db $db) use ($slug, $nameHi, $nameEn, $phone, $pw, $adminName, $email, $ppw, $protection) {
            $tid = Setup::createTenant($slug, mb_substr($nameHi, 0, 160), mb_substr($nameEn, 0, 160)); // joins this transaction
            $uid = Setup::addUser($tid, $phone, mb_substr($adminName, 0, 120), 'ADMIN', [], null, $pw, false);
            $db->insert('platform_admins', ['id' => Util::uuid(), 'email' => $email, 'password_hash' => password_hash($ppw, PASSWORD_DEFAULT), 'status' => 'ACTIVE', 'created_at' => Clock::nowSql()]);
            $db->insert('install_state', ['id' => 1, 'installed_at' => Clock::nowSql(), 'installed_by' => $email, 'protection_check_json' => Util::json($protection),
                'last_protection_ok_at' => $protection['overall'] === 'PASS' ? Clock::nowSql() : null, 'last_protection_fail_at' => null]);
            Audit::log($tid, $uid, 'install.complete', 'install_state', '1', ['protection' => $protection['overall'], 'method' => $protection['method'] ?? null]);
            return ['tenant_id' => $tid, 'admin_user_id' => $uid];
        });
        self::lock();
        return $res;
    }

    public static function lock(): void
    {
        $body = "<?php\n// Lighthouse installer lock — created " . gmdate('c') . ". The installer stays locked while this file exists\n// or while the database contains install_state row 1.\nreturn true;\n";
        file_put_contents(self::lockFile(), $body, LOCK_EX);
        @chmod(self::lockFile(), 0600);
        @unlink(self::tokenFile());
    }
}
