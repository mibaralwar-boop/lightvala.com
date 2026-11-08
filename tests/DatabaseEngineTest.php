<?php
declare(strict_types=1);

use Lighthouse\Core\{Clock, Config, Db, Idempotency, Util};

/**
 * Engine-specific paths that only a REAL MariaDB (or PostgreSQL) server can prove: duplicate-key codes, deadlock retry,
 * concurrent idempotency, optional append-only journal triggers, strict SQL mode, utf8mb4 Hindi round-trip.
 */
final class DatabaseEngineTest extends TestCase
{
    /** A forked child must not run PDO destructors: they would close the parent's inherited DB sockets. */
    private static function hardExit(): never { posix_kill(posix_getpid(), SIGKILL); exit(0); }

    public function testUniqueViolationCodeIsRecognised(): void
    {
        $db = Db::get();
        $db->insert('rate_limits', ['bucket' => 'dup-test', 'hits' => 1, 'window_start' => Clock::nowSql()]);
        try { $db->insert('rate_limits', ['bucket' => 'dup-test', 'hits' => 1, 'window_start' => Clock::nowSql()]); $this->assertTrue(false, 'duplicate accepted'); }
        catch (\PDOException $e) {
            $this->assertTrue(Db::isUniqueViolation($e), 'unique violation recognised: ' . json_encode($e->errorInfo));
            if (TestCase::$driver === 'mysql') $this->assertSame(1062, $e->errorInfo[1], 'MariaDB error 1062');
            else $this->assertSame('23505', $e->errorInfo[0]);
        }
        // insertOrSkip inside a transaction keeps the transaction alive (savepoint)
        $r = $db->tx(function (Db $db) { $a = $db->insertOrSkip('rate_limits', ['bucket' => 'dup-test', 'hits' => 2, 'window_start' => Clock::nowSql()]); $db->insert('rate_limits', ['bucket' => 'after', 'hits' => 1, 'window_start' => Clock::nowSql()]); return $a; });
        $this->assertFalse($r);
        $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM rate_limits WHERE bucket = 'after'"));
    }

    public function testUtf8mb4HindiAndStrictMode(): void
    {
        $f = $this->firm();
        $name = 'झालर 💡 लाइट';
        $w = $this->ok('POST', '/workers', ['name_hi' => $name, 'phone_type' => 'NONE', 'rate_paise' => 70000], $f['admin'])['worker'];
        $this->assertSame($name, $this->db()->val('SELECT name_hi FROM workers WHERE id = ?', [$w['id']]));
        if (TestCase::$driver === 'mysql') {
            $mode = (string)$this->db()->val('SELECT @@SESSION.sql_mode');
            $this->assertTrue(str_contains($mode, 'STRICT_ALL_TABLES'), $mode);
            $this->assertSame('+00:00', $this->db()->val('SELECT @@SESSION.time_zone'));
            $this->assertThrows(fn() => $this->db()->exec("UPDATE workers SET code = ? WHERE id = ?", [str_repeat('x', 200), $w['id']]), '', 'strict mode refuses silent truncation');
        }
    }

    /** Two processes deadlock on purpose; the loser must be retried by Db::tx and succeed. */
    public function testDeadlockIsRetried(): void
    {
        if (!function_exists('pcntl_fork')) throw new SkipTest('pcntl not available');
        $db = Db::get();
        foreach (['dl-a', 'dl-b'] as $b) $db->insert('rate_limits', ['bucket' => $b, 'hits' => 0, 'window_start' => Clock::nowSql()]);
        $flag = sys_get_temp_dir() . '/lh_dl_' . bin2hex(random_bytes(4));
        $pid = pcntl_fork();
        if ($pid === 0) { // child: lock B then A
            Db::setInstance(null); $c = Db::fromConfig();
            try {
                $c->pdo->beginTransaction();
                $c->exec("UPDATE rate_limits SET hits = hits + 1 WHERE bucket = 'dl-b'");
                touch("$flag.child");
                for ($i = 0; $i < 200 && !is_file("$flag.parent"); $i++) usleep(10000);
                usleep(100000);
                $c->exec("UPDATE rate_limits SET hits = hits + 1 WHERE bucket = 'dl-a'");
                $c->pdo->commit();
                file_put_contents("$flag.result", 'child-ok');
            } catch (\Throwable $e) { if ($c->pdo->inTransaction()) $c->pdo->rollBack(); file_put_contents("$flag.result", 'child-' . ($e->errorInfo[1] ?? $e->getCode())); }
            self::hardExit();
        }
        $attempts = 0;
        $fresh = Db::fromConfig();
        $fresh->tx(function (Db $d) use (&$attempts, $flag) {
            $attempts++;
            $d->exec("UPDATE rate_limits SET hits = hits + 1 WHERE bucket = 'dl-a'");
            if ($attempts === 1) {
                for ($i = 0; $i < 200 && !is_file("$flag.child"); $i++) usleep(10000);
                touch("$flag.parent");
                $d->exec("UPDATE rate_limits SET hits = hits + 1 WHERE bucket = 'dl-b'");
            } else {
                $d->exec("UPDATE rate_limits SET hits = hits + 1 WHERE bucket = 'dl-b'");
            }
        });
        pcntl_waitpid($pid, $status);
        $child = (string)@file_get_contents("$flag.result");
        foreach (['child', 'parent', 'result'] as $s) @unlink("$flag.$s");
        // exactly one side was chosen as deadlock victim; whichever it was, both increments of the survivor + retried loser land
        $hits = array_map('intval', array_column($db->all("SELECT bucket, hits FROM rate_limits WHERE bucket IN ('dl-a','dl-b') ORDER BY bucket"), 'hits'));
        if ($child === 'child-ok') {
            $this->assertSame(2, $attempts, 'parent was the deadlock victim and was retried once');
            $this->assertSame([2, 2], $hits);
        } else {
            $this->assertTrue(in_array($child, ['child-1213', 'child-40P01'], true), "child failed with a deadlock code: $child");
            $this->assertSame(1, $attempts);
            $this->assertSame([1, 1], $hits);
        }
    }

    /** Four processes send the same payment with the same Idempotency-Key at the same moment → one journal entry. */
    public function testConcurrentIdempotentPaymentPostsOnce(): void
    {
        if (!function_exists('pcntl_fork')) throw new SkipTest('pcntl not available');
        $f = $this->firm();
        $w = $this->worker($f);
        $go = sys_get_temp_dir() . '/lh_go_' . bin2hex(random_bytes(4));
        $kids = [];
        for ($i = 0; $i < 4; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                Db::setInstance(null); Db::setInstance(Db::fromConfig());
                for ($n = 0; $n < 300 && !is_file($go); $n++) usleep(5000);
                $r = $this->api('POST', '/advances/pay', ['worker_id' => $w, 'amount_paise' => 25000, 'pay_account' => 'CASH'], $f['admin'], ['Idempotency-Key' => 'same-key-concurrent']);
                file_put_contents("$go.$i", (string)$r['status']);
                self::hardExit();
            }
            $kids[] = $pid;
        }
        usleep(150000); touch($go);
        foreach ($kids as $k) pcntl_waitpid($k, $st);
        $codes = [];
        for ($i = 0; $i < 4; $i++) { $codes[] = (string)@file_get_contents("$go.$i"); @unlink("$go.$i"); }
        @unlink($go);
        Db::setInstance(Db::fromConfig());
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM journal_entries WHERE kind = 'ADVANCE_ISSUED'"), 'one posting; responses: ' . implode(',', $codes));
        $this->assertSame(25000, (int)$this->db()->val("SELECT SUM(l.credit_paise) FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE a.code = 'CASH'"));
        foreach ($codes as $c) $this->assertTrue(in_array($c, ['200', '409'], true), "unexpected status $c");
    }

    /** The optional MariaDB triggers (never executed before v0.2.1) apply cleanly and block journal edits, while reversals still work. */
    public function testOptionalJournalTriggersOnMariaDb(): void
    {
        if (TestCase::$driver !== 'mysql') throw new SkipTest('MariaDB/MySQL-only migration');
        $sql = (string)file_get_contents(Config::appRoot() . '/migrations/optional/002_mariadb_journal_triggers.sql');
        $stmts = \Lighthouse\Core\SqlDialect::split($sql);
        $this->assertSame(4, count($stmts));
        $db = Db::get();
        try {
            foreach ($stmts as $s) $db->pdo->exec($s);
            $f = $this->firm();
            $w = $this->worker($f);
            $p = $this->ok('POST', '/advances/pay', ['worker_id' => $w, 'amount_paise' => 10000, 'pay_account' => 'CASH'], $f['admin']);
            $e = $this->assertThrows(fn() => $db->exec('UPDATE journal_entries SET memo = ? WHERE id = ?', ['edited', $p['journal_entry_id']]), 'append-only');
            $this->assertThrows(fn() => $db->exec('DELETE FROM journal_lines WHERE entry_id = ?', [$p['journal_entry_id']]), 'append-only');
            $this->assertSame(2, (int)$db->val('SELECT COUNT(*) FROM journal_lines WHERE entry_id = ?', [$p['journal_entry_id']]));
        } finally {
            foreach (['trg_journal_entries_no_update', 'trg_journal_entries_no_delete', 'trg_journal_lines_no_update', 'trg_journal_lines_no_delete'] as $t) $db->pdo->exec("DROP TRIGGER IF EXISTS $t");
        }
    }

    /** Static guard: application code never updates or deletes posted journal rows (corrections are reversal entries). */
    public function testJournalIsAppendOnlyInCode(): void
    {
        $hits = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(Config::appRoot() . '/src'));
        foreach ($it as $file) {
            if (!str_ends_with((string)$file, '.php')) continue;
            if (preg_match_all('/(UPDATE\s+journal_(entries|lines)|DELETE\s+FROM\s+journal_(entries|lines))/i', (string)file_get_contents((string)$file), $m)) $hits[] = basename((string)$file);
        }
        $this->assertSame([], $hits);
    }

    public function testVideoChunksBoundedByDeclaredSize(): void
    {
        $f = $this->firm();
        $s = $this->site($f);
        $init = $this->ok('POST', '/media/videos/init', ['client_submission_id' => 'vid-1', 'bytes' => 1500000, 'mime' => 'video/mp4', 'event_site_id' => $s['site_id']], $f['admin']);
        $uid = $init['upload_id'];
        $this->ok('POST', "/media/videos/$uid/chunks/1", ['data_b64' => base64_encode(str_repeat('a', 1500000 - 1048576))], $f['admin']);
        $this->assertSame(422, $this->api('POST', "/media/videos/$uid/chunks/2", ['data_b64' => base64_encode('x')], $f['admin'])['status'], 'chunk beyond declared size refused');
        $this->assertSame(422, $this->api('POST', "/media/videos/$uid/chunks/900", ['data_b64' => base64_encode('x')], $f['admin'])['status']);
        $other = $this->firm('firm-b');
        $this->assertSame(404, $this->api('POST', "/media/videos/$uid/chunks/0", ['data_b64' => base64_encode('x')], $other['admin'])['status'], 'another firm cannot write into this upload');
        $this->assertError('incomplete_upload', $this->api('POST', "/media/videos/$uid/complete", [], $f['admin']));
    }
}

