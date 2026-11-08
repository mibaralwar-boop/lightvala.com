<?php
declare(strict_types=1);
namespace Lighthouse\Core;

final class Request
{
    public array $params = [];
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $body = [],
        public readonly array $headers = [],
        public readonly array $files = [],
        public readonly string $ip = '0.0.0.0',
    ) {}

    public static function fromGlobals(string $basePath = ''): self
    {
        $rawPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        if (!is_string($rawPath) || !str_starts_with($rawPath, '/') || preg_match('/%(?![0-9a-f]{2})|%2f|%5c/i', $rawPath)) {
            throw new HttpError(400, 'bad_path', 'गलत पता भेजा गया।', 'Invalid request path');
        }
        $path = rawurldecode($rawPath);
        if (preg_match('/[\x00-\x20\x7f\\\\%]/', $path) || str_contains($path, '//') || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path)) {
            throw new HttpError(400, 'bad_path', 'गलत पता भेजा गया।', 'Ambiguous request path');
        }
        // Only the actual API front-controller alias may be normalized.
        // Previously ANY /index.php segment was removed, even inside an unrelated route.
        // Supported: /api/v1/x and /api/index.php/v1/x; never rewrite /api/v1/x/index.php.
        $basePath = rtrim($basePath, '/');
        if ($basePath !== '') {
            $apiDir = substr($basePath, 0, strrpos($basePath, '/'));
            $alias = $apiDir . '/index.php' . substr($basePath, strlen($apiDir));
            if ($path === $alias || str_starts_with($path, $alias . '/')) {
                $path = $basePath . substr($path, strlen($alias));
            }
            if ($path === $basePath || str_starts_with($path, $basePath . '/')) {
                $path = substr($path, strlen($basePath)) ?: '/';
            }
        }
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
        }
        if (isset($_SERVER['CONTENT_TYPE'])) $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        // Authorization is dropped by Apache/LiteSpeed on rewrites unless api/.htaccess re-exports it (then it arrives as
        // REDIRECT_HTTP_AUTHORIZATION); mod_php also exposes it through apache_request_headers().
        if (!isset($headers['authorization'])) {
            $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
            if ($auth === null && function_exists('apache_request_headers')) {
                foreach ((array)apache_request_headers() as $k => $v) if (strtolower((string)$k) === 'authorization') { $auth = $v; break; }
            }
            if (is_string($auth) && $auth !== '') $headers['authorization'] = $auth;
        }
        $body = [];
        $ct = $headers['content-type'] ?? '';
        if (str_contains($ct, 'application/json')) {
            $raw = file_get_contents('php://input', false, null, 0, 2_000_000) ?: '';
            $body = $raw === '' ? [] : (json_decode($raw, true) ?? throw new HttpError(400, 'bad_json', 'गलत डेटा भेजा गया।', 'Invalid JSON'));
        } elseif ($_POST) {
            $body = $_POST;
        }
        return new self(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), rtrim($path, '/') ?: '/', $_GET, is_array($body) ? $body : [], $headers, $_FILES, $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function header(string $name): ?string { return $this->headers[strtolower($name)] ?? null; }
    public function bearer(): ?string
    {
        $h = $this->header('authorization');
        return ($h && preg_match('/^Bearer\s+(\S+)$/i', $h, $m)) ? $m[1] : null;
    }
    public function idempotencyKey(): ?string
    {
        $k = $this->header('idempotency-key') ?? ($this->body['idempotency_key'] ?? null);
        if ($k === null) return null;
        if (!is_string($k) || !preg_match('/^[A-Za-z0-9_\-:.]{8,100}$/', $k)) throw HttpError::bad('bad_idempotency_key', 'अमान्य अनुरोध कुंजी।', 'Invalid idempotency key');
        return $k;
    }
    public function input(string $k, mixed $default = null): mixed { return $this->body[$k] ?? $this->query[$k] ?? $default; }
}

