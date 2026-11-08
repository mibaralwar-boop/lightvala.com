<?php
declare(strict_types=1);

use Lighthouse\Core\{Clock, Config, HttpError, Request, Util};

/** Regression tests use the real router/DB and private temporary files; never production. */
final class HardeningTest extends TestCase
{
    private function video(array $f, string $sub = 'video-hardening', int $size = 1048583): array
    {
        return $this->ok('POST', '/media/videos/init', ['client_submission_id' => $sub, 'bytes' => $size, 'mime' => 'video/mp4'], $f['admin']);
    }
    private function chunk(array $f, string $id, int $index, string $data): array
    {
        return $this->api('POST', "/media/videos/$id/chunks/$index", ['data_b64' => base64_encode($data)], $f['admin']);
    }

    public function testRequestAliasesAndBaseBoundaries(): void
    {
        $old = $_SERVER; $get = $_GET; $post = $_POST; $files = $_FILES;
        try {
            $_GET = $_POST = $_FILES = [];
            foreach ([ '/api/v1/health' => '/health', '/api/index.php/v1/health' => '/health', '/api/v1' => '/', '/api/v1/' => '/', '/api/v1evil/health' => '/api/v1evil/health', '/other/v1/health' => '/other/v1/health', '/media/id/file?sig=a%2fb' => '/media/id/file' ] as $uri => $expected) {
                $_SERVER = ['REQUEST_URI' => $uri, 'REQUEST_METHOD' => 'GET'];
                $this->assertSame($expected, Request::fromGlobals('/api/v1')->path, $uri);
            }
            $_SERVER['REQUEST_URI'] = '/nested/api/index.php/v1/health';
            $this->assertSame('/health', Request::fromGlobals('/nested/api/v1')->path);
        } finally { $_SERVER = $old; $_GET = $get; $_POST = $post; $_FILES = $files; }
    }

    public function testAmbiguousPathsRejected(): void
    {
        $old = $_SERVER;
        try {
            foreach (['/api/v1%2fhealth', '/api/v1/%5chealth', '/api/v1/%252fhealth', '/api/v1/%00health', '/api/v1/%ZZ', '/api//v1/health', '/api/v1/../health', '/api/v1/%2e%2e/health', '/api/v1/health%20'] as $uri) {
                $_SERVER = ['REQUEST_URI' => $uri];
                $e = $this->assertThrows(fn() => Request::fromGlobals('/api/v1'));
                $this->assertTrue($e instanceof HttpError, $uri);
                $this->assertSame('bad_path', $e->errorCode, $uri);
            }
        } finally { $_SERVER = $old; }
    }

    public function testExactChunksAndImmutableRetries(): void
    {
        $f = $this->firm(); $id = $this->video($f)['upload_id'];
        foreach (['abc' => 422, '1.5' => 404, '-1' => 422] as $index => $status) $this->assertStatus($status, $this->api('POST', "/media/videos/$id/chunks/$index", ['data_b64' => base64_encode(str_repeat('a', 1048576))], $f['admin']));
        $this->assertFalse(is_file(Config::get('MEDIA_ROOT') . "/_chunks/$id/part_0"));
        $this->assertStatus(422, $this->chunk($f, $id, 0, 'short'));
        $this->assertStatus(422, $this->chunk($f, $id, 1, 'eight888'));
        $this->assertStatus(200, $this->chunk($f, $id, 1, '1234567'));
        $this->assertStatus(200, $this->chunk($f, $id, 1, '1234567'));
        $this->assertStatus(409, $this->chunk($f, $id, 1, 'changed'));
        $this->assertSame('1234567', file_get_contents(Config::get('MEDIA_ROOT') . "/_chunks/$id/part_1"));
        $this->assertSame([1], $this->video($f)['received_chunks']);
        $this->assertError('incomplete_upload', $this->api('POST', "/media/videos/$id/complete", [], $f['admin']));
    }

    public function testReinitializationCannotRewriteMetadata(): void
    {
        $f = $this->firm(); $id = $this->video($f)['upload_id'];
        $file = Config::get('MEDIA_ROOT') . "/_chunks/$id/meta.json";
        $before = file_get_contents($file);
        $this->assertSame($id, $this->video($f)['upload_id']);
        $this->assertSame($before, file_get_contents($file));
        $this->assertError('upload_metadata_changed', $this->api('POST', '/media/videos/init', ['client_submission_id' => 'video-hardening', 'bytes' => 42, 'mime' => 'video/mp4'], $f['admin']));
        $this->assertSame($before, file_get_contents($file));
    }

    public function testActiveUploadQuotaAndExpiryCleanup(): void
    {
        $f = $this->firm(); $ids = [];
        for ($i = 0; $i < 8; $i++) $ids[] = $this->video($f, 'quota-' . $i, 7)['upload_id'];
        $this->assertSame(429, $this->api('POST', '/media/videos/init', ['client_submission_id' => 'quota-9', 'bytes' => 7, 'mime' => 'video/mp4'], $f['admin'])['status']);
        $this->assertStatus(200, $this->chunk($f, $ids[0], 0, '1234567'));
        $file = Config::get('MEDIA_ROOT') . '/_chunks/' . $ids[0] . '/meta.json';
        $meta = json_decode(file_get_contents($file), true); $meta['created_at'] -= 86401; file_put_contents($file, json_encode($meta));
        $this->assertSame(410, $this->chunk($f, $ids[0], 0, '1234567')['status']);
        $this->video($f, 'quota-after-expiry', 7);
        $this->assertFalse(is_file($file));
        $this->assertFalse(is_file(dirname($file) . '/part_0'));
    }

    public function testUploadLockRejectsConcurrentWriter(): void
    {
        $f = $this->firm(); $id = $this->video($f, 'lock', 7)['upload_id'];
        $lock = fopen(Config::get('MEDIA_ROOT') . '/_chunks/.tenant-' . $f['tid'] . '.lock', 'c');
        flock($lock, LOCK_EX);
        try { $this->assertError('upload_busy', $this->chunk($f, $id, 0, '1234567')); }
        finally { flock($lock, LOCK_UN); fclose($lock); }
        $this->assertStatus(200, $this->chunk($f, $id, 0, '1234567'));
    }

    public function testMissingNonContiguousAndCorruptPartsAreRefused(): void
    {
        $f = $this->firm(); $id = $this->video($f)['upload_id'];
        $dir = Config::get('MEDIA_ROOT') . "/_chunks/$id";
        file_put_contents($dir . '/part_0', str_repeat('a', 1048575));
        file_put_contents($dir . '/part_2', '12345678'); // equal total bytes cannot hide a missing part
        $r = $this->api('POST', "/media/videos/$id/complete", [], $f['admin']);
        $this->assertError('incomplete_upload', $r);
        $this->assertSame(0, (int)$this->db()->val('SELECT COUNT(*) FROM media'));
    }

    public function testCompletedVideoReplayAndHashMismatch(): void
    {
        $f = $this->firm();
        $data = pack('N', 24) . 'ftypisom' . pack('N', 0) . 'isomavc1' . str_repeat('x', 64);
        $id = $this->video($f, 'complete', strlen($data))['upload_id'];
        $this->assertStatus(200, $this->chunk($f, $id, 0, $data));
        $this->assertError('incomplete_upload', $this->api('POST', "/media/videos/$id/complete", ['sha256' => str_repeat('0', 64)], $f['admin']));
        $one = $this->ok('POST', "/media/videos/$id/complete", ['sha256' => hash('sha256', $data)], $f['admin']);
        $two = $this->ok('POST', "/media/videos/$id/complete", [], $f['admin']);
        $this->assertSame($one['media']['id'], $two['media']['id']);
        $this->assertTrue($two['_replayed']);
        $this->assertSame(1, (int)$this->db()->val('SELECT COUNT(*) FROM media'));
        $this->assertError('upload_completed', $this->chunk($f, $id, 0, $data));
    }

    public function testVideoOwnerAndFirmIsolation(): void
    {
        $a = $this->firm(); $id = $this->video($a, 'owner', 7)['upload_id'];
        $b = $this->firm('other-firm'); $mgr = $this->manager($a);
        foreach ([$b['admin'], $mgr] as $who) {
            $this->assertStatus(404, $this->api('POST', "/media/videos/$id/chunks/0", ['data_b64' => base64_encode('1234567')], $who));
            $this->assertStatus(404, $this->api('POST', "/media/videos/$id/complete", [], $who));
        }
    }

    public function testDriverCannotAttachMediaToUngrantSite(): void
    {
        $f = $this->firm(); $site = $this->site($f); $driver = $this->manager($f, 'driver');
        $body = ['client_submission_id' => 'driver-site-media', 'bytes' => 7, 'mime' => 'video/mp4', 'event_site_id' => $site['site_id']];
        $this->assertError('site_out_of_scope', $this->api('POST', '/media/videos/init', $body, $driver));
        $this->ok('POST', '/manager-sites', ['user_id' => $driver['user_id'], 'event_site_id' => $site['site_id']], $f['admin']);
        $this->assertStatus(200, $this->api('POST', '/media/videos/init', $body, $driver));
    }

    public function testPhotoDimensionsRejectedBeforeBitmapDecode(): void
    {
        $f = $this->firm();
        $path = tempnam(sys_get_temp_dir(), 'lh-pixel-');
        $ihdr = 'IHDR' . pack('NNCCCCC', 30000, 30000, 8, 2, 0, 0, 0);
        file_put_contents($path, "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr)));
        try {
            $r = $this->api('POST', '/media/photos', ['client_submission_id' => 'pixels', 'purpose' => 'PROGRESS'], $f['admin'], [], [], ['file' => ['tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)]]);
            $this->assertError('image_dimensions', $r);
            $this->assertSame(0, (int)$this->db()->val('SELECT COUNT(*) FROM media'));
        } finally { unlink($path); }
    }

    public function testStorageFailureAndCrossUserPhotoReplay(): void
    {
        $f = $this->firm(); $files = $this->jpeg(); $body = ['client_submission_id' => 'same-photo', 'purpose' => 'PROGRESS'];
        $one = $this->assertStatus(200, $this->api('POST', '/media/photos', $body, $f['admin'], [], [], $files));
        $again = $this->assertStatus(200, $this->api('POST', '/media/photos', $body, $f['admin'], [], [], $files));
        $this->assertSame($one['media']['id'], $again['media']['id']);
        $this->assertError('submission_used', $this->api('POST', '/media/photos', $body, $this->manager($f), [], [], $files));
        $root = Config::get('MEDIA_ROOT'); $notDir = tempnam(sys_get_temp_dir(), 'lh-no-dir-');
        Config::set('MEDIA_ROOT', $notDir);
        try { $this->assertError('media_storage', $this->api('POST', '/media/photos', ['client_submission_id' => 'write-failure', 'purpose' => 'PROGRESS'], $f['admin'], [], [], $files)); }
        finally { Config::set('MEDIA_ROOT', $root); unlink($notDir); unlink($files['file']['tmp_name']); }
    }

    public function testOperatorAccountThrottleAcrossDifferentIPsAndAudit(): void
    {
        $id = Util::uuid();
        $this->db()->insert('platform_admins', ['id' => $id, 'email' => 'operator@example.test', 'password_hash' => password_hash('Synthetic-Operator-Password', PASSWORD_DEFAULT), 'status' => 'ACTIVE', 'created_at' => Clock::nowSql()]);
        for ($i = 0; $i < 20; $i++) $this->assertStatus(401, $this->api('POST', '/platform/login', ['email' => ' Operator@Example.Test ', 'password' => 'wrong'], null, [], [], [], '192.0.2.' . ($i + 1)));
        $this->assertStatus(429, $this->api('POST', '/platform/login', ['email' => 'operator@example.test', 'password' => 'Synthetic-Operator-Password'], null, [], [], [], '192.0.2.222'));
        $audit = $this->db()->one("SELECT * FROM audit_log WHERE action = 'platform.login_throttled'");
        $this->assertTrue($audit !== null);
        $this->assertStringNotContains('operator@example.test', $audit['detail_json']);
        Clock::freeze(Clock::now()->modify('+901 seconds')->format('c'));
        $this->assertStatus(200, $this->api('POST', '/platform/login', ['email' => 'operator@example.test', 'password' => 'Synthetic-Operator-Password'], null, [], [], [], '192.0.2.223'));
    }

    public function testUnknownOperatorUsesSameThrottleAndGenericError(): void
    {
        for ($i = 0; $i < 20; $i++) $this->assertError('bad_login', $this->api('POST', '/platform/login', ['email' => 'missing@example.test', 'password' => 'wrong'], null, [], [], [], '198.51.100.' . ($i + 1)));
        $this->assertStatus(429, $this->api('POST', '/platform/login', ['email' => 'missing@example.test', 'password' => 'wrong'], null, [], [], [], '198.51.100.222'));
    }
}
