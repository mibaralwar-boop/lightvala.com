<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Config, Ctx, Db, HttpError, Repo, Util, V};

/**
 * Private media storage OUTSIDE the web root. Photos are re-encoded (EXIF stripped, max side bounded) to save
 * shared-hosting disk; device metadata is kept separately as *claimed* provenance, never as proof.
 * Video: optional, size-limited, chunked/resumable upload. Download only via short-lived HMAC-signed URLs.
 */
final class Media
{
    private const PHOTO_MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const VIDEO_MIME = ['video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'video/webm' => 'webm'];

    public static function root(): string { return rtrim(Config::get('MEDIA_ROOT', dirname(__DIR__, 2) . '/storage/media'), '/'); }

    private static function checkTarget(Ctx $c, ?string $siteId, ?string $taskId): void
    {
        if ($taskId) { $t = Repo::must('work_tasks', $c->tid(), $taskId); if ($siteId && $t['event_site_id'] !== $siteId) V::invalid('task_id'); $siteId = $t['event_site_id']; }
        if (!$siteId) return;
        Repo::must('event_sites', $c->tid(), $siteId);
        if ($c->isLabour()) {
            // labour may attach evidence only to sites they are assigned to / on duty at (today or the last 2 days)
            $ok = Db::get()->val('SELECT 1 FROM assignments a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.worker_id = ? AND a.event_site_id = ? AND s.ends_at >= ?',
                [$c->tid(), $c->workerId(), $siteId, Clock::sql(Clock::now()->modify('-2 days'))])
                || Db::get()->val("SELECT 1 FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND confirmed_event_site_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid(), $siteId]);
            if (!$ok) throw HttpError::forbidden('site_not_assigned');
        } elseif (!$c->isAdmin()) {
            Perm::requireSite($c, $siteId);
        }
    }

    /** Single-request photo upload (multipart field "file"). Idempotent by client_submission_id. */
    public static function uploadPhoto(Ctx $c, array $b, array $files): array
    {
        $sub = V::str($b, 'client_submission_id', 64);
        $purpose = V::enum($b, 'purpose', ['PROGRESS', 'COMPLETION', 'RECEIPT', 'PROFILE', 'STOCK']);
        $siteId = V::uuid($b, 'event_site_id', false);
        $taskId = V::uuid($b, 'task_id', false);
        self::checkTarget($c, $siteId, $taskId);
        if ($taskId && !$siteId) $siteId = Repo::must('work_tasks', $c->tid(), $taskId)['event_site_id'];
        $db = Db::get();
        if ($ex = $db->one('SELECT * FROM media WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $sub])) {
            if ($ex['uploaded_by'] !== $c->uid()) throw HttpError::conflict('submission_used', 'अनुरोध पहले इस्तेमाल हो चुका है।', 'Submission ID already used');
            return ['media' => self::pub($ex), '_replayed' => true];
        }
        $f = $files['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_file($f['tmp_name'])) throw HttpError::bad('upload_failed', 'फोटो अपलोड नहीं हुई। फिर कोशिश करें।', 'Upload failed');
        $actualSize = filesize($f['tmp_name']);
        if ($actualSize === false || $actualSize < 1 || $actualSize > 8 * 1024 * 1024) throw HttpError::bad('too_large', 'फोटो बहुत बड़ी है।', 'Photo too large (max 8 MB)');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        if (!isset(self::PHOTO_MIME[$mime])) throw HttpError::bad('bad_type', 'सिर्फ़ फोटो (JPG/PNG/WebP) भेजें।', 'Only JPEG/PNG/WebP');
        $exif = [];
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $raw = @exif_read_data($f['tmp_name']);
            if (is_array($raw)) $exif = array_filter(['device_datetime' => $raw['DateTimeOriginal'] ?? null, 'make' => $raw['Make'] ?? null, 'model' => $raw['Model'] ?? null, 'has_gps' => isset($raw['GPSLatitude'])]);
        }
        $id = Util::uuid();
        $gps = null;
        if (isset($b['lat'], $b['lng'])) $gps = ['lat' => V::float($b, 'lat', -90, 90), 'lng' => V::float($b, 'lng', -180, 180), 'accuracy_m' => V::int($b, 'accuracy_m', 0, 100000, false), 'source' => 'app_reported'];
        $capturedAt = V::datetime($b, 'captured_at', false);
        [$path, $bytes, $outMime] = self::reencode($c, $f['tmp_name'], $mime);
        try {
            $db->insert('media', ['id' => $id, 'tenant_id' => $c->tid(), 'uploaded_by' => $c->uid(), 'worker_id' => $c->workerId(), 'kind' => 'PHOTO', 'purpose' => $purpose, 'event_site_id' => $siteId, 'task_id' => $taskId,
                'storage_path' => $path, 'sha256' => hash_file('sha256', self::root() . '/' . $path), 'mime' => $outMime, 'bytes' => $bytes, 'device_captured_at' => $capturedAt,
                'gps_json' => $gps ? Util::json($gps) : null, 'provenance_json' => Util::json(['exif_claimed' => $exif, 'note' => 'Device metadata is claimed by the device and may be absent or altered.']),
                'client_submission_id' => $sub, 'created_at' => Clock::nowSql()]);
        } catch (\Throwable $e) {
            @unlink(self::root() . '/' . $path);
            if (!$e instanceof \PDOException || !Db::isUniqueViolation($e)) throw $e;
            $ex = $db->one('SELECT * FROM media WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $sub]);
            if (!$ex || $ex['uploaded_by'] !== $c->uid()) throw HttpError::conflict('submission_used', 'अनुरोध पहले इस्तेमाल हो चुका है।', 'Submission ID already used');
            return ['media' => self::pub($ex), '_replayed' => true];
        }
        Audit::log($c->tid(), $c->uid(), 'media.upload', 'media', $id, ['purpose' => $purpose, 'site' => $siteId], $c->ip);
        return ['media' => self::pub(Repo::must('media', $c->tid(), $id))];
    }

    private static function reencode(Ctx $c, string $tmp, string $mime): array
    {
        // Check compressed-image dimensions BEFORE asking GD to allocate its full bitmap.
        $info = @getimagesize($tmp);
        if (!$info || ($info['mime'] ?? '') !== $mime || $info[0] < 1 || $info[1] < 1) throw HttpError::bad('bad_image', 'फोटो खराब है।', 'Corrupt image');
        [$w, $h] = $info;
        $max = max(256, min(4096, (int)$c->setting('photo_max_px', 1600)));
        if ($w > 12000 || $h > 12000 || $w * $h > 20_000_000) throw HttpError::bad('image_dimensions', 'फोटो का आकार बहुत बड़ा है।', 'Image dimensions exceed the safe limit');
        $scale = min(1.0, $max / max($w, $h));
        $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
        $limit = trim((string)ini_get('memory_limit'));
        $budget = (int)$limit;
        if (preg_match('/([kmg])$/i', $limit, $m)) $budget *= 1024 ** (array_search(strtolower($m[1]), ['k', 'm', 'g'], true) + 1);
        if ($budget > 0 && memory_get_usage(true) + ($w * $h + $nw * $nh) * 8 + 16 * 1024 * 1024 > $budget) throw HttpError::bad('image_dimensions', 'फोटो छोटी करके फिर भेजें।', 'Image exceeds the available memory budget');
        $dir = $c->tid() . '/' . gmdate('Y/m');
        self::ensureDir(self::root() . '/' . $dir);
        $rel = $dir . '/' . Util::uuid() . '.jpg';
        $path = self::root() . '/' . $rel;
        $img = match ($mime) { 'image/jpeg' => @imagecreatefromjpeg($tmp), 'image/png' => @imagecreatefrompng($tmp), 'image/webp' => @imagecreatefromwebp($tmp), default => false };
        if (!$img) throw HttpError::bad('bad_image', 'फोटो खराब है।', 'Corrupt image');
        try {
            if ($scale < 1.0) {
                $dst = imagecreatetruecolor($nw, $nh);
                if (!$dst) throw self::storageError();
                if (!imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h)) { imagedestroy($dst); throw self::storageError(); }
                imagedestroy($img); $img = $dst;
            }
            if (!@imagejpeg($img, $path, 78)) throw self::storageError(); // re-encode strips EXIF
            clearstatcache(true, $path);
            $bytes = filesize($path);
            if ($bytes === false || $bytes < 1) throw self::storageError();
            return [$rel, $bytes, 'image/jpeg'];
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        } finally { imagedestroy($img); }
    }

    private const CHUNK_BYTES = 1024 * 1024;
    private const UPLOAD_TTL = 86400;

    private static function storageError(): HttpError { return new HttpError(503, 'media_storage', 'फ़ाइल सेव नहीं हुई। फिर कोशिश करें।', 'Media storage unavailable'); }
    private static function ensureDir(string $dir): void { if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw self::storageError(); }
    private static function atomicWrite(string $path, string $data): void
    {
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(8));
        try {
            if (@file_put_contents($tmp, $data, LOCK_EX) !== strlen($data) || !@rename($tmp, $path)) throw self::storageError();
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }

    /** One stable lock per firm serializes init/chunk/complete/cleanup without holding a DB transaction. */
    private static function videoLock(Ctx $c, callable $fn): array
    {
        self::ensureDir(self::root() . '/_chunks');
        $lock = @fopen(self::root() . '/_chunks/.tenant-' . $c->tid() . '.lock', 'c');
        if (!$lock) throw self::storageError();
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) throw HttpError::conflict('upload_busy', 'अपलोड चल रहा है। फिर कोशिश करें।', 'Upload busy; retry this request');
            return $fn();
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    private static function clearParts(string $dir): void
    {
        foreach (glob($dir . '/part_*') ?: [] as $part) if (is_file($part)) @unlink($part);
    }

    // ---------------------------------------------------------------- chunked (resumable) video
    public static function videoInit(Ctx $c, array $b): array
    {
        $sub = V::str($b, 'client_submission_id', 64);
        $maxMb = max(1, min(100, (int)$c->setting('video_max_mb', 50)));
        $size = V::int($b, 'bytes', 1, $maxMb * self::CHUNK_BYTES);
        $mime = V::enum($b, 'mime', array_keys(self::VIDEO_MIME));
        $siteId = V::uuid($b, 'event_site_id', false); $taskId = V::uuid($b, 'task_id', false);
        self::checkTarget($c, $siteId, $taskId);
        if ($taskId && !$siteId) $siteId = Repo::must('work_tasks', $c->tid(), $taskId)['event_site_id'];
        $uploadId = Util::sha($c->tid() . '|' . $c->uid() . '|' . $sub);
        return self::videoLock($c, function () use ($c, $sub, $size, $mime, $siteId, $taskId, $uploadId) {
            $dir = self::root() . '/_chunks/' . $uploadId;
            $wanted = ['sub' => $sub, 'size' => $size, 'mime' => $mime, 'site' => $siteId, 'task' => $taskId, 'user' => $c->uid(), 'tenant' => $c->tid()];
            if (is_file($dir . '/meta.json')) {
                [$meta] = self::meta($c, $uploadId);
                foreach ($wanted as $key => $value) if (($meta[$key] ?? null) !== $value) throw HttpError::conflict('upload_metadata_changed', 'उसी अपलोड की जानकारी बदली है। नया अनुरोध बनाएँ।', 'Upload metadata differs from original initialization');
            } else {
                $active = 0; $own = 0; $reserved = 0; $now = Clock::now()->getTimestamp();
                // Only this firm's temporary uploads can be expired or counted by this request.
                foreach (glob(self::root() . '/_chunks/*/meta.json') ?: [] as $file) {
                    $m = Util::dejson((string)file_get_contents($file), null);
                    if (!is_array($m) || ($m['tenant'] ?? '') !== $c->tid()) continue;
                    if ($now - (int)($m['created_at'] ?? filemtime($file)) >= self::UPLOAD_TTL) {
                        self::clearParts(dirname($file)); @unlink($file); @rmdir(dirname($file)); continue;
                    }
                    if (empty($m['completed'])) { $active++; $reserved += (int)$m['size']; if ($m['user'] === $c->uid()) $own++; }
                }
                if ($own >= 8 || $active >= 64 || $reserved + $size > 512 * self::CHUNK_BYTES) throw new HttpError(429, 'upload_quota', 'बहुत सारे अपलोड बाकी हैं। पहले उन्हें पूरा करें।', 'Active upload quota reached');
                self::ensureDir($dir);
                self::atomicWrite($dir . '/meta.json', Util::json($wanted + ['created_at' => $now]));
            }
            $have = [];
            foreach (glob($dir . '/part_*') ?: [] as $part) {
                if (preg_match('/^part_([0-9]+)$/', basename($part), $m) && filesize($part) === self::chunkLength($size, (int)$m[1])) $have[] = (int)$m[1];
            }
            sort($have);
            return ['upload_id' => $uploadId, 'chunk_bytes' => self::CHUNK_BYTES, 'received_chunks' => $have];
        });
    }

    private static function chunkLength(int $size, int $index): int
    {
        if ($index < 0 || $index > intdiv($size - 1, self::CHUNK_BYTES)) return 0;
        return min(self::CHUNK_BYTES, $size - $index * self::CHUNK_BYTES);
    }

    public static function videoChunk(Ctx $c, string $uploadId, int $index, string $data): array
    {
        return self::videoLock($c, function () use ($c, $uploadId, $index, $data) {
            [$meta, $dir] = self::meta($c, $uploadId);
            if (!empty($meta['completed'])) throw HttpError::conflict('upload_completed', 'वीडियो पहले ही सेव हो गया है।', 'Upload already completed');
            $expected = self::chunkLength((int)$meta['size'], $index);
            if ($expected === 0 || strlen($data) !== $expected) V::invalid('chunk');
            $part = $dir . '/part_' . $index;
            if (is_file($part) && !hash_equals(hash_file('sha256', $part), hash('sha256', $data))) throw HttpError::conflict('chunk_changed', 'यह हिस्सा पहले भेजे हिस्से से अलग है।', 'Chunk retry has different content');
            self::atomicWrite($part, $data);
            return ['index' => $index, 'stored' => strlen($data)];
        });
    }

    public static function videoComplete(Ctx $c, string $uploadId, array $b): array
    {
        return self::videoLock($c, function () use ($c, $uploadId, $b) {
            [$meta, $dir] = self::meta($c, $uploadId);
            $db = Db::get();
            if ($ex = $db->one('SELECT * FROM media WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $meta['sub']])) {
                if ($ex['uploaded_by'] !== $c->uid()) throw HttpError::conflict('submission_used', 'अनुरोध पहले इस्तेमाल हो चुका है।', 'Submission ID already used');
                return ['media' => self::pub($ex), '_replayed' => true];
            }
            self::checkTarget($c, $meta['site'], $meta['task']);
            if (isset($b['sha256']) && (!is_string($b['sha256']) || !preg_match('/^[a-f0-9]{64}$/i', $b['sha256']))) V::invalid('sha256');
            $parts = [];
            $count = intdiv((int)$meta['size'] - 1, self::CHUNK_BYTES) + 1;
            for ($i = 0; $i < $count; $i++) {
                $part = $dir . '/part_' . $i;
                clearstatcache(true, $part);
                if (!is_file($part) || filesize($part) !== self::chunkLength((int)$meta['size'], $i)) throw HttpError::bad('incomplete_upload', 'वीडियो पूरा नहीं पहुँचा।', 'Missing or invalid video chunk', ['missing_index' => $i]);
                $parts[] = $part;
            }
            $rel = $c->tid() . '/' . gmdate('Y/m') . '/' . Util::uuid() . '.' . self::VIDEO_MIME[$meta['mime']];
            $path = self::root() . '/' . $rel;
            self::ensureDir(dirname($path));
            $out = @fopen($path, 'xb');
            if (!$out) throw self::storageError();
            try {
                foreach ($parts as $part) {
                    $in = @fopen($part, 'rb');
                    if (!$in) throw self::storageError();
                    try { if (stream_copy_to_stream($in, $out) !== filesize($part)) throw self::storageError(); }
                    finally { fclose($in); }
                }
                if (!fflush($out)) throw self::storageError();
                fclose($out); $out = null;
                clearstatcache(true, $path);
                $bytes = filesize($path); $sha = hash_file('sha256', $path);
                if ($bytes !== $meta['size'] || (isset($b['sha256']) && !hash_equals(strtolower($b['sha256']), $sha))) throw HttpError::bad('incomplete_upload', 'वीडियो पूरा नहीं पहुँचा।', 'Size/hash mismatch', ['received_bytes' => $bytes]);
                $sniff = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
                if (!isset(self::VIDEO_MIME[$sniff])) throw HttpError::bad('bad_type', 'यह वीडियो फ़ाइल नहीं है।', 'Not a video');
                $id = Util::uuid();
                $db->insert('media', ['id' => $id, 'tenant_id' => $c->tid(), 'uploaded_by' => $c->uid(), 'worker_id' => $c->workerId(), 'kind' => 'VIDEO', 'purpose' => 'PROGRESS', 'event_site_id' => $meta['site'], 'task_id' => $meta['task'],
                    'storage_path' => $rel, 'sha256' => $sha, 'mime' => $sniff, 'bytes' => $bytes, 'device_captured_at' => null, 'gps_json' => null, 'provenance_json' => null, 'client_submission_id' => $meta['sub'], 'created_at' => Clock::nowSql()]);
            } catch (\Throwable $e) { if (is_resource($out)) fclose($out); @unlink($path); throw $e; }
            // Keep small metadata for idempotent completion retries until TTL; never delete the persistent lock.
            self::atomicWrite($dir . '/meta.json', Util::json(array_replace($meta, ['completed' => true])));
            self::clearParts($dir);
            Audit::log($c->tid(), $c->uid(), 'media.upload', 'media', $id, ['kind' => 'VIDEO', 'bytes' => $bytes], $c->ip);
            return ['media' => self::pub(Repo::must('media', $c->tid(), $id))];
        });
    }

    private static function meta(Ctx $c, string $uploadId): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $uploadId)) V::invalid('upload_id');
        $dir = self::root() . '/_chunks/' . $uploadId;
        $meta = is_file($dir . '/meta.json') ? Util::dejson((string)file_get_contents($dir . '/meta.json'), null) : null;
        if (!is_array($meta) || ($meta['tenant'] ?? '') !== $c->tid() || ($meta['user'] ?? '') !== $c->uid()) throw HttpError::notFound('upload');
        if (Clock::now()->getTimestamp() - (int)($meta['created_at'] ?? filemtime($dir . '/meta.json')) >= self::UPLOAD_TTL) throw new HttpError(410, 'upload_expired', 'अपलोड का समय खत्म हुआ। नया अपलोड शुरू करें।', 'Upload expired');
        return [$meta, $dir];
    }

    // ---------------------------------------------------------------- access
    public static function canView(Ctx $c, array $m): bool
    {
        if ($m['tenant_id'] !== $c->tid()) return false;
        if ($c->isAdmin()) return true;
        if ($c->isLabour()) return $m['uploaded_by'] === $c->uid();
        return $m['event_site_id'] ? Perm::canSite($c, $m['event_site_id']) : $m['uploaded_by'] === $c->uid();
    }

    public static function signedUrl(Ctx $c, string $id): array
    {
        $m = Repo::must('media', $c->tid(), $id);
        if (!self::canView($c, $m)) throw HttpError::forbidden('media');
        $exp = Clock::now()->getTimestamp() + 300;
        $sig = hash_hmac('sha256', $id . '|' . $exp . '|' . $c->tid(), Config::require('APP_KEY'));
        return ['url' => '/media/' . $id . '/file?exp=' . $exp . '&t=' . $c->tid() . '&sig=' . $sig, 'expires_at' => gmdate('c', $exp)];
    }

    /** Serves the file if the signature is valid and unexpired. No session needed (works in <img>), but URL lives 5 minutes. */
    public static function serve(string $id, array $q): array
    {
        $exp = (int)($q['exp'] ?? 0); $t = (string)($q['t'] ?? ''); $sig = (string)($q['sig'] ?? '');
        if ($exp < Clock::now()->getTimestamp() || !Util::isUuid($t)) throw HttpError::forbidden('url_expired');
        if (!hash_equals(hash_hmac('sha256', $id . '|' . $exp . '|' . $t, Config::require('APP_KEY')), $sig)) throw HttpError::forbidden('bad_signature');
        $m = Repo::must('media', $t, $id);
        return ['path' => self::root() . '/' . $m['storage_path'], 'mime' => $m['mime']];
    }

    public static function pub(array $m): array
    {
        return ['id' => $m['id'], 'kind' => $m['kind'], 'purpose' => $m['purpose'], 'event_site_id' => $m['event_site_id'], 'task_id' => $m['task_id'], 'bytes' => (int)$m['bytes'], 'mime' => $m['mime'],
            'created_at' => $m['created_at'], 'gps' => Util::dejson($m['gps_json'], null), 'provenance' => Util::dejson($m['provenance_json'], null)];
    }
}

