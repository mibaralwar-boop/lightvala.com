<?php
declare(strict_types=1);

use Lighthouse\Core\{Config, Protection};

/** v0.2.1 fix 1.5: exception details only in local/test, never on staging or production. */
final class ErrorDisclosureTest extends TestCase
{
    private function boom(array $who): array
    {
        Protection::$fetcher = function () { throw new \RuntimeException('SECRET-INTERNAL-DETAIL in /home/u123/public_html/app/src/Core/Db.php'); };
        return $this->api('GET', '/admin/security-check', [], $who);
    }

    public function testDebugOnlyInLocalAndTest(): void
    {
        $f = $this->firm();
        foreach (['production' => false, 'staging' => false, 'test' => true, 'local' => true, '' => false, 'prod' => false] as $env => $shown) {
            Config::set('APP_ENV', $env);
            $r = $this->boom($f['admin']);
            $this->assertSame(500, $r['status'], "env=$env");
            $this->assertSame('server_error', $r['body']['error']['code']);
            $json = json_encode($r['body']);
            if ($shown) $this->assertTrue(isset($r['body']['error']['debug']), "env=$env shows debug");
            else {
                $this->assertFalse(isset($r['body']['error']['debug']), "env=$env must hide debug");
                $this->assertStringNotContains('SECRET-INTERNAL-DETAIL', (string)$json, "env=$env leaks message");
                $this->assertStringNotContains('public_html', (string)$json, "env=$env leaks path");
                $this->assertStringNotContains('.php', (string)$json, "env=$env leaks file");
            }
        }
        $this->assertSame('सर्वर में दिक्कत है। थोड़ी देर बाद फिर करें।', $r['body']['error']['message_hi']);
    }

    public function testValidationErrorsCarryNoInternals(): void
    {
        $f = $this->firm();
        Config::set('APP_ENV', 'production');
        $r = $this->api('POST', '/venues', ['name_hi' => str_repeat('x', 500), 'name_en' => 'x'], $f['admin']);
        $this->assertSame(422, $r['status']);
        $this->assertSame(['code', 'message_hi', 'message_en', 'field'], array_keys($r['body']['error']));
    }
}
