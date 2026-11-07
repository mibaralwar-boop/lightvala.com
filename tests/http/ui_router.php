<?php
// Router for `php -S` in local browser tests only: mimics public_html/.htaccess rule 5 (unknown non-file paths →
// index.html). API calls go to the built-in server as usual (/api/index.php/v1 fallback). Never used on a real host.
$p = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($p, '/api/') || ($p !== '/' && is_file($_SERVER['DOCUMENT_ROOT'] . $p))) return false;
header('Content-Type: text/html; charset=utf-8');
readfile($_SERVER['DOCUMENT_ROOT'] . '/index.html');
return true;
