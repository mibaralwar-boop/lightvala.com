<?php
declare(strict_types=1);
namespace Lighthouse\Auth;

use Lighthouse\Core\{Clock, Db, HttpError};

/** Fixed-window DB rate limiter (works on shared hosting without Redis). */
final class RateLimit
{
    public static function hit(string $bucket, int $max, int $windowSec): void
    {
        $db = Db::get();
        $now = Clock::now();
        $db->tx(function (Db $db) use ($bucket, $max, $windowSec, $now) {
            // Establish the row before locking it; concurrent first hits must also be counted.
            $db->insertOrSkip('rate_limits', ['bucket' => $bucket, 'hits' => 0, 'window_start' => Clock::sql($now)]);
            $row = $db->one('SELECT hits, window_start FROM rate_limits WHERE bucket = ? FOR UPDATE', [$bucket]);
            $start = Clock::parse($row['window_start']);
            if ($now->getTimestamp() - $start->getTimestamp() >= $windowSec) {
                $db->exec('UPDATE rate_limits SET hits = 1, window_start = ? WHERE bucket = ?', [Clock::sql($now), $bucket]);
                return;
            }
            if ((int)$row['hits'] >= $max) throw new HttpError(429, 'rate_limited', 'बहुत ज़्यादा कोशिशें। थोड़ी देर बाद फिर करें।', 'Too many attempts');
            $db->exec('UPDATE rate_limits SET hits = hits + 1 WHERE bucket = ?', [$bucket]);
        });
    }
}

