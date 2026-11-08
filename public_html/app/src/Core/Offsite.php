<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * Optional offsite copy of ENCRYPTED backups to any S3-compatible object storage (AWS S3, Cloudflare R2, Backblaze B2,
 * Wasabi, …) over HTTPS with AWS Signature V4. Disabled unless all OFFSITE_S3_* settings exist in config.php.
 * Only already-encrypted files (*.enc) and backup.json (no data) leave the server; the key (APP_KEY) never does.
 * Remote retention is left to the bucket's lifecycle rules (documented), nothing is deleted remotely by the app.
 */
final class Offsite
{
    public static function configured(): bool
    {
        foreach (['OFFSITE_S3_ENDPOINT', 'OFFSITE_S3_BUCKET', 'OFFSITE_S3_REGION', 'OFFSITE_S3_KEY', 'OFFSITE_S3_SECRET'] as $k) if (!Config::get($k)) return false;
        return true;
    }

    public static function categories(): array
    {
        return array_values(array_intersect(Backup::CATEGORIES, array_map('trim', explode(',', (string)(Config::get('OFFSITE_CATEGORIES') ?? 'scheduled,preupgrade')))));
    }

    /** Upload one backup folder; every object is checked with HEAD (size) afterwards. */
    public static function upload(string $dir): array
    {
        $files = array_merge(glob("$dir/*.enc") ?: [], is_file("$dir/backup.json") ? ["$dir/backup.json"] : []);
        if (!$files) throw new \RuntimeException('nothing to upload');
        $prefix = trim((string)(Config::get('OFFSITE_S3_PREFIX') ?? 'lightvala'), '/');
        $n = 0; $bytes = 0;
        foreach ($files as $f) {
            $key = ($prefix !== '' ? "$prefix/" : '') . basename($dir) . '/' . basename($f);
            $body = (string)file_get_contents($f);
            $r = self::request('PUT', $key, $body);
            if ($r['status'] !== 200) throw new \RuntimeException("PUT $key → HTTP {$r['status']}");
            $h = self::request('HEAD', $key, '');
            if ($h['status'] !== 200 || (int)($h['headers']['content-length'] ?? -1) !== strlen($body)) throw new \RuntimeException("HEAD $key did not confirm the upload");
            $n++; $bytes += strlen($body);
        }
        return ['status' => 'OK', 'objects' => $n, 'bytes' => $bytes];
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    public static function request(string $method, string $key, string $body): array
    {
        $endpoint = rtrim((string)Config::get('OFFSITE_S3_ENDPOINT'), '/');
        $host = (string)parse_url($endpoint, PHP_URL_HOST) . (parse_url($endpoint, PHP_URL_PORT) ? ':' . parse_url($endpoint, PHP_URL_PORT) : '');
        $path = '/' . rawurlencode((string)Config::get('OFFSITE_S3_BUCKET')) . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $amzDate = gmdate('Ymd\THis\Z');
        $hdr = self::sign($method, $host, $path, '', ['x-amz-content-sha256' => hash('sha256', $body), 'x-amz-date' => $amzDate] + ($method === 'PUT' ? ['content-type' => 'application/octet-stream'] : []),
            hash('sha256', $body), (string)Config::get('OFFSITE_S3_REGION'), (string)Config::get('OFFSITE_S3_KEY'), (string)Config::get('OFFSITE_S3_SECRET'), $amzDate);
        $ch = curl_init($endpoint . $path);
        $respHeaders = [];
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_HTTPHEADER => array_map(fn($k, $v) => "$k: $v", array_keys($hdr), $hdr),
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$respHeaders) { $p = strpos($line, ':'); if ($p) $respHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); return strlen($line); }]);
        if ($method === 'PUT') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch); curl_close($ch);
        if ($out === false && $err) throw new \RuntimeException('offsite connection failed: ' . $err);
        return ['status' => $code, 'headers' => $respHeaders, 'body' => (string)$out];
    }

    /**
     * AWS Signature Version 4 (header-based). Returns the headers to send (incl. Authorization).
     * Verified against the AWS documentation example in tests (OffsiteSigV4Test).
     */
    public static function sign(string $method, string $host, string $path, string $query, array $headers, string $payloadHash, string $region, string $accessKey, string $secret, string $amzDate): array
    {
        $headers = array_change_key_case($headers + ['host' => $host], CASE_LOWER);
        ksort($headers);
        $canonHeaders = ''; foreach ($headers as $k => $v) $canonHeaders .= $k . ':' . trim((string)$v) . "\n";
        $signed = implode(';', array_keys($headers));
        $canonical = "$method\n$path\n$query\n$canonHeaders\n$signed\n$payloadHash";
        $date = substr($amzDate, 0, 8);
        $scope = "$date/$region/s3/aws4_request";
        $toSign = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canonical);
        $k = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $sig = hash_hmac('sha256', $toSign, $k);
        $headers['authorization'] = "AWS4-HMAC-SHA256 Credential=$accessKey/$scope, SignedHeaders=$signed, Signature=$sig";
        return $headers;
    }
}
