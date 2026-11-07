<?php
declare(strict_types=1);
// Hostinger hPanel → Advanced → Cron Jobs: every 5 minutes
//   /usr/bin/php /home/u000000000/lighthouse_app/bin/cron.php >> /home/u000000000/lighthouse_app/storage/cron.log 2>&1
require __DIR__ . '/../src/bootstrap.php';
\Lighthouse\Core\Config::load();
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('cli only'); }
$t0 = microtime(true);
$res = \Lighthouse\Modules\Cron::runAll();
echo gmdate('c'), ' ', json_encode($res, JSON_UNESCAPED_UNICODE), ' ', round((microtime(true) - $t0) * 1000), "ms\n";
