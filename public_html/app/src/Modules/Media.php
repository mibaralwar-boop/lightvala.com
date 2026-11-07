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
        } elseif (!$c->isAdmin() && !Perm::has($c, 'driver')) {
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
        if ($ex = $db->one('SELECT * FROM media WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $sub])) return ['media' => self::pub($ex), '_replayed' => true];
        $f = $files['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_file($f['tmp_name'])) throw HttpError::bad('upload_failed', 'फोटो अपलोड नहीं हुई। फिर कोशिश करें।', 'Upload failed');
        if ($f['size'] > 8 * 1024 * 1024) throw HttpError::bad('too_large', 'फोटो बहुत बड़ी है।', 'Photo too large (max 8 MB)');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        if (!isset(self::PHOTO_MIME[$mime])) throw HttpError::bad('bad_type', 'सिर्फ़ फोटो (JPG/PNG/WebP) भेजें।', 'Only JPEG/PNG/WebP');
        $exif = [];
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $raw = @exif_read_data($f['tmp_name']);
            if (is_array($raw)) $exif = array_filter(['device_datetime' => $raw['DateTimeOriginal'] ?? null, 'make' => $raw['Make'] ?? null, 'model' => $raw['Model'] ?? null, 'has_gps' => isset($raw['GPSLatitude'])]);
        }
        [$path, $bytes, $outMime] = self::reencode($c, $f['tmp_name'], $mime);
        $id = Util::uuid();
        $gps = null;
        if (isset($b['lat'], $b['lng'])) $gps = ['lat' => V::float($b, 'lat', -90, 90), 'lng' => V::float($b, 'lng', -180, 180), 'accuracy_m' => V::int($b, 'accuracy_m', 0, 100000, false), 'source' => 'app_reported'];
        try {
            $db->insert('media', ['id' => $id, 'tenant_id' => $c->tid(), 'uploaded_by' => $c->uid(), 'worker_id' => $c->workerId(), 'kind' => 'PHOTO', 'purpose' => $purpose, 'event_site_id' => $siteId, 'task_id' => $taskId,
                'storage_path' => $path, 'sha256' => hash_file('sha256', self::root() . '/' . $path), 'mime' => $outMime, 'bytes' => $bytes, 'device_captured_at' => V::datetime($b, 'captured_at', false),
                'gps_json' => $gps ? Util::json($gps) : null, 'provenance_json' => Util::json(['exif_claimed' => $exif, 'note' => 'Device metadata is claimed by the device and may be absent or altered.']),
                'client_submission_id' => $sub, 'created_at' => Clock::nowSql()]);
        } catch (\PDOException $e) {
            @unlink(self::root() . '/' . $path);
            if (!Db::isUniqueViolation($e)) throw $e;
            return ['media' => self::pub($db->one('SELECT * FROM media WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $sub])), '_replayed' => true];
        }
        Audit::log($c->tid(), $c->uid(), 'media.upload', 'media', $id, ['purpose' => $purpose, 'site' => $siteId], $c->ip);
        return ['media' => self::pub(Repo::must('media', $c->tid(), $id))];
    }

    private static function reencode(Ctx $c, string $tmp, string $mime): array
    {
        $dir = $c->tid() . '/' . gmdate('Y/m');
        @mkdir(self::root() . '/' . $dir, 0750, true);
        $rel = $dir . '/' . Util::uuid() . '.jpg';
        $max = (int)$c->setting('photo_max_px', 1600);
        $img = match ($mime) { 'image/jpeg' => @imagecreatefromjpeg($tmp), 'image/png' => @imagecreatefrompng($tmp), 'image/webp' => @imagecreatefromwebp($tmp), default => false };
        if (!$img) throw HttpError::bad('bad_image', 'फोटो खराब है।', 'Corrupt image');
        $w = imagesx($img); $h = imagesy($img);
        $scale = min(1.0, $max / max($w, $h));
        if ($scale < 1.0) {
            $nw = (int)round($w * $scale); $nh = (int)round($h * $scale);
            $dst = imagecreatetruecolor($nw, $nh);
            imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($img); $img = $dst;
        }
        imagejpeg($img, self::root() . '/' . $rel, 78); // re-encode drops EXIF (incl. embedded GPS)
        imagedestroy($img);
        return [$rel, filesize(self::root() . '/' . $rel), 'image/jpeg'];
    }

    // ---------------------------------------------------------------- chunked (resumable) video
    public static function videoInit(Ctx $c, array $b): array
    {
        $sub = V::str($b, 'client_submission_id', 64);
        $size = V::int($b, 'bytes', 1, ((int)$c->setting('video_max_mb', 50)) * 1024 * 1024);
        $mime = V::enum($b, 'mime', array_keys(self::VIDEO_MIME));
        $siteId = V::uuid($b, 'event_site_id', false); $taskId = V::uuid($b, 'task_id', false);
        self::checkTarget($c, $siteId, $taskId);
        $uploadId = Util::sha($c->tid() . '|' . $c->uid() . '|' . $sub);
        $dir = self::root() . '/_chunks/' . $uploadId;
        @mkdir($dir, 0750, true);
        file_put_contents($dir . '/meta.json', Util::json(['sub' => $sub, 'size' => $size, 'mime' => $mime, 'site' => $siteId, 'task' => $taskId, 'user' => $c->uid(), 'tenant' => $c->tid()]));
        $have = [];
        foreach (glob($dir . '/part_*') ?: [] as $p) $have[] = (int)substr(basename($p), 5);
        sort($have);
        return ['upload_id' => $uploadId, 'chunk_bytes' => 1024 * 1024, 'received_chunks' => $have];
    }

    public static function videoChunk(Ctx $c, string $uploadId, int $index, string $data): array
    {
        [$meta, $dir] = self::meta($c, $uploadId);
        // v0.2.1: only as many 1 MB chunks as the declared size needs (was: up to 1001 chunks ≈ 1 GB per upload on shared disk)
        $maxIndex = intdiv(max(1, (int)$meta['size']) - 1, 1024 * 1024);
        if ($index < 0 || $index > $maxIndex || strlen($data) === 0 || strlen($data) > 1024 * 1024) V::invalid('chunk');
        file_put_contents($dir . '/part_' . $index, $data); // re-sending a chunk just overwrites it (idempotent)
        return ['index' => $index, 'stored' => strlen($data)];
    }

    public static function videoComplete(Ctx $c, string $uploadId, array $b): array
    {
        [$meta, $dir] = self::meta($c, $uploadId);
        $db = Db::get();
        if ($ex = $db->one('SELECT * FROM media WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $meta['sub']])) return ['media' => self::pub($ex), '_replayed' => true];
        $parts = glob($dir . '/part_*') ?: [];
        usort($parts, fn($a, $b) => (int)substr(basename($a), 5) <=> (int)substr(basename($b), 5));
        $rel = $c->tid() . '/' . gmdate('Y/m') . '/' . Util::uuid() . '.' . self::VIDEO_MIME[$meta['mime']];
        @mkdir(dirname(self::root() . '/' . $rel), 0750, true);
        $out = fopen(self::root() . '/' . $rel, 'wb');
        foreach ($parts as $p) fwrite($out, file_get_contents($p));
        fclose($out);
        $bytes = filesize(self::root() . '/' . $rel);
        $sha = hash_file('sha256', self::root() . '/' . $rel);
        if ($bytes !== $meta['size'] || (isset($b['sha256']) && !hash_equals((string)$b['sha256'], $sha))) { @unlink(self::root() . '/' . $rel); throw HttpError::bad('incomplete_upload', 'वीडियो पूरा नहीं पहुँचा।', 'Size/hash mismatch', ['received_bytes' => $bytes]); }
        $sniff = (new \finfo(FILEINFO_MIME_TYPE))->file(self::root() . '/' . $rel);
        if (!isset(self::VIDEO_MIME[$sniff])) { @unlink(self::root() . '/' . $rel); throw HttpError::bad('bad_type', 'यह वीडियो फ़ाइल नहीं है।', 'Not a video'); }
        $id = Util::uuid();
        $db->insert('media', ['id' => $id, 'tenant_id' => $c->tid(), 'uploaded_by' => $c->uid(), 'worker_id' => $c->workerId(), 'kind' => 'VIDEO', 'purpose' => 'PROGRESS', 'event_site_id' => $meta['site'], 'task_id' => $meta['task'],
            'storage_path' => $rel, 'sha256' => $sha, 'mime' => $sniff, 'bytes' => $bytes, 'device_captured_at' => null, 'gps_json' => null, 'provenance_json' => null, 'client_submission_id' => $meta['sub'], 'created_at' => Clock::nowSql()]);
        foreach ($parts as $p) @unlink($p);
        @unlink($dir . '/meta.json'); @rmdir($dir);
        return ['media' => self::pub(Repo::must('media', $c->tid(), $id))];
    }

    private static function meta(Ctx $c, string $uploadId): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $uploadId)) V::invalid('upload_id');
        $dir = self::root() . '/_chunks/' . $uploadId;
        $meta = is_file($dir . '/meta.json') ? Util::dejson(file_get_contents($dir . '/meta.json')) : null;
        if (!$meta || $meta['tenant'] !== $c->tid() || $meta['user'] !== $c->uid()) throw HttpError::notFound('upload');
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
