<?php
declare(strict_types=1);
// Lighthouse bootstrap: dependency-free PSR-4 autoloader (no Composer needed on shared hosting).
spl_autoload_register(function (string $class): void {
    if (!str_starts_with($class, 'Lighthouse\\')) return;
    $rel = str_replace('\\', '/', substr($class, strlen('Lighthouse\\')));
    $file = __DIR__ . '/' . $rel . '.php';
    if (is_file($file)) require $file;
});
date_default_timezone_set('UTC'); // all DB timestamps are UTC; firm timezone applied at the edges
mb_internal_encoding('UTF-8');
// Never print PHP errors to HTTP clients (they can reveal paths). Errors go to the host's PHP error log.
if (PHP_SAPI !== 'cli') { ini_set('display_errors', '0'); ini_set('display_startup_errors', '0'); }
ini_set('log_errors', '1');
