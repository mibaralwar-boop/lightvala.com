<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * Configuration.
 * Production (Hostinger, inside public_html): app/config/config.php — a PHP file that *returns an array*.
 * Even if web-server protection failed, requesting it executes PHP and prints nothing, so secrets cannot be read as text.
 * Development: a KEY=VALUE .env file may be passed explicitly (LIGHTHOUSE_CONFIG=... or load($file)).
 */
final class Config
{
    private static array $v = [];
    private static bool $loaded = false;

    public static function appRoot(): string { return dirname(__DIR__, 2); }
    public static function configFile(): string { return self::appRoot() . '/config/config.php'; }

    public static function load(?string $file = null): void
    {
        $file ??= getenv('LIGHTHOUSE_CONFIG') ?: self::configFile();
        self::$v = [];
        if (is_file($file)) {
            if (str_ends_with($file, '.php')) {
                $arr = (static fn($f) => require $f)($file);
                if (is_array($arr)) foreach ($arr as $k => $val) self::$v[(string)$k] = is_bool($val) ? ($val ? '1' : '0') : (string)$val;
            } else {
                foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
                    [$k, $val] = explode('=', $line, 2);
                    self::$v[trim($k)] = trim(trim($val), "\"'");
                }
            }
            self::$loaded = true;
            // Optional operational settings beside config.php (written by an operator; config.php itself stays untouched).
            // Only these prefixes are accepted, so it can never change DB access, APP_KEY or anything else.
            $extra = dirname($file) . '/config.extra.php';
            if (str_ends_with($file, '.php') && is_file($extra)) {
                $ex = (static fn($f) => require $f)($extra);
                if (is_array($ex)) foreach ($ex as $k => $val) if (preg_match('/^(RESTORE_TEST_|OFFSITE_|BACKUP_KEEP_)[A-Z0-9_]+$/', (string)$k)) self::$v[(string)$k] = is_bool($val) ? ($val ? '1' : '0') : (string)$val;
            }
        }
        foreach ($_ENV + (getenv() ?: []) as $k => $val) {
            if (str_starts_with((string)$k, 'LH_')) self::$v[substr((string)$k, 3)] = $val;
        }
    }
    public static function isInstalled(): bool { return self::$loaded && isset(self::$v['DB_NAME']); }
    public static function set(string $k, string $v): void { self::$v[$k] = $v; self::$loaded = true; }
    public static function get(string $k, ?string $default = null): ?string { return self::$v[$k] ?? $default; }
    public static function int(string $k, int $default): int { return isset(self::$v[$k]) ? (int)self::$v[$k] : $default; }
    public static function bool(string $k, bool $default = false): bool
    {
        return isset(self::$v[$k]) ? in_array(strtolower((string)self::$v[$k]), ['1','true','yes','on'], true) : $default;
    }
    public static function require(string $k): string
    {
        $v = self::$v[$k] ?? null;
        if ($v === null || $v === '') throw new \RuntimeException("Missing config $k");
        return $v;
    }
    public static function isProd(): bool { return self::get('APP_ENV', 'production') === 'production'; }
    public static function env(): string { return (string)self::get('APP_ENV', 'production'); }
    public static function isStaging(): bool { return self::env() === 'staging'; }
    /** Exception class/message/file:line in API errors: ONLY for local development and the test suite. Never staging/production. */
    public static function showDebug(): bool { return in_array(self::env(), ['local', 'test'], true); }

    /** Atomically write config.php (installer only). Values are var_export-ed; file mode 0600. */
    public static function writePhp(string $file, array $values): void
    {
        $body = "<?php\n// Lighthouse configuration — written by the installer. Contains secrets: never share, never commit.\n"
            . "// This is PHP on purpose: if requested over HTTP it executes and prints nothing.\nreturn " . var_export($values, true) . ";\n";
        $tmp = $file . '.tmp' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $body, LOCK_EX) === false) throw new \RuntimeException('Cannot write config');
        @chmod($tmp, 0600);
        if (!rename($tmp, $file)) { @unlink($tmp); throw new \RuntimeException('Cannot move config into place'); }
    }
}
