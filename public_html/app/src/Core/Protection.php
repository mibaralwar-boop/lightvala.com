<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * Verifies ON THE REAL HOST that private folders are not downloadable over HTTP.
 *
 * How: writes a fresh random sentinel file into every protected folder (and checks a few real private files),
 * then requests each one through the public site URL. A target is PROTECTED only if the response status is
 * 401/403/404 AND the body does not contain the sentinel. Anything else (200, 5xx, redirect elsewhere, timeout)
 * is NOT confirmed. Sentinel files are deleted afterwards.
 *
 * Results: PASS (all protected) · FAIL (at least one leak — hard stop) · UNREACHABLE (server could not reach its
 * own URL; the installer then asks the browser to run the same probes, see install/).
 */
final class Protection
{
    /** Folders inside the app directory that must never be served. '' = the app folder itself. */
    public const PRIVATE_DIRS = ['', 'config', 'src', 'bin', 'migrations', 'storage', 'storage/media', 'storage/backups', 'storage/logs', 'docs'];
    /** Real private files inside the app directory that must also be blocked (checked only if they exist). */
    public const PRIVATE_FILES = ['config/config.php', 'migrations/001_core_schema.sql', 'src/bootstrap.php', 'bin/cron.php', '.htaccess'];
    /** Private files at the web root. */
    public const ROOT_PRIVATE_FILES = ['.user.ini', '.htaccess'];

    /** Folder name of the app directory relative to public_html ("app" in the deployment ZIP). */
    public static function appRel(): string { return basename(Config::appRoot()); }

    /** @var null|callable(string $url): array{status:int, body:string, error:?string} test hook */
    public static $fetcher = null;

    public static function publicRoot(): string { return dirname(Config::appRoot()); }

    /** Create sentinel files; returns [relativePath => token]. */
    public static function plant(): array
    {
        $root = self::publicRoot();
        $out = [];
        foreach (self::PRIVATE_DIRS as $sub) {
            $d = rtrim(self::appRel() . '/' . $sub, '/');
            if (!is_dir("$root/$d")) continue;
            $token = 'LHPROBE-' . bin2hex(random_bytes(12));
            $rel = "$d/_lh_probe_" . bin2hex(random_bytes(6)) . '.txt';
            if (@file_put_contents("$root/$rel", $token) !== false) $out[$rel] = $token;
        }
        return $out;
    }

    public static function cleanup(array $planted): void
    {
        $root = self::publicRoot();
        foreach (array_keys($planted) as $rel) @unlink("$root/$rel");
    }

    /** Server-side check against $baseUrl (e.g. https://lightvala.com). */
    public static function check(string $baseUrl): array
    {
        $baseUrl = rtrim($baseUrl, '/');
        $planted = self::plant();
        $targets = [];
        foreach ($planted as $rel => $tok) $targets[$rel] = $tok;
        foreach (self::PRIVATE_FILES as $f) { $rel = self::appRel() . "/$f"; if (is_file(self::publicRoot() . "/$rel")) $targets[$rel] = null; }
        foreach (self::ROOT_PRIVATE_FILES as $rel) if (is_file(self::publicRoot() . "/$rel")) $targets[$rel] = null;
        $results = [];
        try {
            foreach ($targets as $rel => $tok) $results[] = self::evaluate($rel, $tok, self::fetch("$baseUrl/" . str_replace('%2F', '/', rawurlencode($rel))));
        } finally {
            self::cleanup($planted);
        }
        return self::summarise($results, 'server');
    }

    /** Evaluate one probe response. */
    public static function evaluate(string $rel, ?string $token, array $r): array
    {
        $leak = $token !== null && $r['body'] !== '' && str_contains($r['body'], $token);
        $blocked = in_array($r['status'], [401, 403, 404], true) && !$leak;
        $state = $r['status'] === 0 ? 'UNREACHABLE' : ($blocked ? 'PROTECTED' : 'EXPOSED');
        return ['path' => $rel, 'status' => $r['status'], 'state' => $state, 'leaked_content' => $leak, 'error' => $r['error'] ?? null];
    }

    public static function summarise(array $results, string $method): array
    {
        $states = array_column($results, 'state');
        $overall = in_array('EXPOSED', $states, true) ? 'FAIL' : (in_array('UNREACHABLE', $states, true) || !$results ? 'UNREACHABLE' : 'PASS');
        return ['overall' => $overall, 'method' => $method, 'checked_at' => gmdate('c'), 'results' => $results];
    }

    private static function fetch(string $url): array
    {
        if (self::$fetcher) return (self::$fetcher)($url);
        if (!function_exists('curl_init')) return ['status' => 0, 'body' => '', 'error' => 'curl extension missing'];
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'Lighthouse-ProtectionCheck/1', CURLOPT_SSL_VERIFYPEER => true, CURLOPT_RANGE => '0-4095']);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_errno($ch) ? curl_error($ch) : null;
        curl_close($ch);
        return ['status' => $body === false ? 0 : $status, 'body' => is_string($body) ? $body : '', 'error' => $err];
    }

    /**
     * Browser fallback (installer only): the browser fetched the same planted URLs (same origin) and reports
     * status + whether the token appeared. Only accepted when the server itself got UNREACHABLE (never overrides FAIL).
     */
    public static function evaluateBrowserReport(array $planted, array $report): array
    {
        $results = [];
        foreach ($planted as $rel => $tok) {
            $r = $report[$rel] ?? null;
            if (!is_array($r)) { $results[] = ['path' => $rel, 'status' => 0, 'state' => 'UNREACHABLE', 'leaked_content' => false, 'error' => 'no browser result']; continue; }
            $results[] = self::evaluate($rel, $tok, ['status' => (int)($r['status'] ?? 0), 'body' => (string)($r['body'] ?? '')]);
        }
        return self::summarise($results, 'browser');
    }
}
