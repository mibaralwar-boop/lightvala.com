<?php
// Minimal S3-compatible mock for tests only (php -S 127.0.0.1:<port> tests/http/mock_s3.php). Env: MOCK_S3_DIR, MOCK_S3_KEY,
// MOCK_S3_SECRET, MOCK_S3_REGION. Recomputes the AWS SigV4 signature of every request from what arrived on the wire and
// answers 403 SignatureDoesNotMatch on any difference; PUT stores the object, HEAD returns its Content-Length.
require dirname(__DIR__, 2) . '/public_html/app/src/Core/Offsite.php';
$dir = getenv('MOCK_S3_DIR'); $m = $_SERVER['REQUEST_METHOD']; $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$hdr = array_change_key_case(getallheaders(), CASE_LOWER);
$auth = $hdr['authorization'] ?? '';
if (!preg_match('~Credential=([^/]+)/(\d{8})/([^/]+)/s3/aws4_request, SignedHeaders=([^,]+), Signature=([0-9a-f]{64})~', $auth, $a) || $a[1] !== getenv('MOCK_S3_KEY')) { http_response_code(403); exit('AccessDenied'); }
$body = file_get_contents('php://input');
if ($m === 'PUT' && hash('sha256', $body) !== ($hdr['x-amz-content-sha256'] ?? '')) { http_response_code(400); exit('XAmzContentSHA256Mismatch'); }
$signed = []; foreach (explode(';', $a[4]) as $h) if ($h !== 'host') $signed[$h] = $hdr[$h] ?? '';
$re = \Lighthouse\Core\Offsite::sign($m, $hdr['host'], $path, '', $signed, $hdr['x-amz-content-sha256'] ?? '', $a[3], $a[1], getenv('MOCK_S3_SECRET'), $hdr['x-amz-date'] ?? '');
if (!hash_equals($re['authorization'], $auth)) { http_response_code(403); exit('SignatureDoesNotMatch'); }
$file = $dir . '/' . str_replace('/', '__', ltrim($path, '/'));
if ($m === 'PUT') { file_put_contents($file, $body); http_response_code(200); exit; }
if ($m === 'HEAD') { if (!is_file($file)) { http_response_code(404); exit; } header('Content-Length: ' . filesize($file)); http_response_code(200); exit; }
http_response_code(405);
