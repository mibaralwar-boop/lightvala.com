<?php
declare(strict_types=1);
// public_html/api/index.php — the only PHP entry point for the API. App code lives in public_html/app (HTTP-blocked).
$appRoot = getenv('LIGHTHOUSE_APP_ROOT') ?: dirname(__DIR__) . '/app';
if (!is_file($appRoot . '/src/bootstrap.php')) $appRoot = dirname(__DIR__); // source-tree layout (local development)
require $appRoot . '/src/bootstrap.php';
\Lighthouse\Core\Config::load();
header('X-Content-Type-Options: nosniff');
if (\Lighthouse\Core\Config::isStaging()) header('X-Robots-Tag: noindex, nofollow'); // staging must never be indexed
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; } // same-origin app: no CORS needed
try {
    $req = \Lighthouse\Core\Request::fromGlobals(\Lighthouse\Core\Config::get('API_BASE_PATH', '/api/v1'));
} catch (\Lighthouse\Core\HttpError $e) {
    \Lighthouse\Core\Response::error($e)->send();
    exit;
}
\Lighthouse\App::handle($req)->send();
