<?php
declare(strict_types=1);
// Release runner (CLI only; never reachable over HTTP — app/ is denied and this file refuses non-CLI).
//   php app/bin/release.php run      apply pending migrations for the approved release: lock → encrypted backup + verify →
//                                    migrate (each logged) → health checks → report + Admin notification. Exit 0 = OK.
//   php app/bin/release.php status   JSON: app version, DB version, pending, problems, last run
//   php app/bin/release.php health   JSON: health checks only (read-only)
// Exit codes: 0 SUCCEEDED/NOOP · 2 FAILED · 3 LOCKED (another run active) · 4 usage
require __DIR__ . '/../src/bootstrap.php';
use Lighthouse\Core\{Config, Db, Migrator, ReleaseRunner};
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
Config::load();
$cmd = $argv[1] ?? 'status';
$db = Db::get();
if ($cmd === 'run') {
    $r = ReleaseRunner::run(['trigger' => in_array('--trigger=deploy', $argv, true) ? 'deploy' : 'cli']);
    $out = array_intersect_key($r, array_flip(['id', 'status', 'release_version', 'from_version', 'to_version', 'error', 'log_file']));
    $out['applied'] = array_column(array_filter($r['migrations'] ?? [], fn($m) => $m['status'] === 'APPLIED'), 'version');
    $out['failed'] = array_column(array_filter($r['migrations'] ?? [], fn($m) => $m['status'] === 'FAILED'), 'version');
    $out['backup'] = $r['backup'] ?? null;
    $out['health_failures'] = $r['health']['failures'] ?? null;
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\nRESULT: {$r['status']}\n";
    exit(match ($r['status']) { 'SUCCEEDED', 'NOOP' => 0, 'LOCKED' => 3, default => 2 });
}
if ($cmd === 'status') {
    $st = (new Migrator($db))->status();
    $h = ReleaseRunner::history($db, 1);
    echo json_encode(['release' => ReleaseRunner::release(), 'db_version' => ReleaseRunner::latestApplied($db), 'pending' => array_column($st['pending'], 'version'), 'problems' => $st['problems'],
        'marker' => is_file(ReleaseRunner::markerFile()), 'last_run' => $h['runs'][0] ?? null], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}
if ($cmd === 'health') {
    $h = ReleaseRunner::health($db);
    echo json_encode($h, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\nRESULT: " . ($h['ok'] ? 'HEALTHY' : 'UNHEALTHY') . "\n";
    exit($h['ok'] ? 0 : 2);
}
fwrite(STDERR, "usage: php app/bin/release.php run|status|health\n");
exit(4);
