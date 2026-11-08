<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Ctx, Db, HttpError, Util};

/**
 * Android update policy is controlled by each firm's ADMIN only.
 * This is an advisory app version contract; a Flutter client MUST enforce it.
 * A tenant admin can never modify other firms or the platform-wide release.
 * No APK or binary is ever uploaded through this endpoint.
 */
final class MobileUpdates
{
    public const DEFAULT_POLICY = [
        'enabled' => false,
        'force_update' => false,
        'latest_build' => 1,
        'minimum_build' => 1,
        'download_url' => '',
        'message_hi' => 'ऐप का नया संस्करण उपलब्ध है।',
        'message_en' => 'A new version of the app is available.',
    ];

    public static function policyFromSettings(array $settings): array
    {
        $p = $settings['android_update'] ?? [];
        if (!is_array($p)) $p = [];
        return array_replace(self::DEFAULT_POLICY, array_intersect_key($p, self::DEFAULT_POLICY));
    }

    public static function check(Ctx $c, ?int $installed = null): array
    {
        $settings = Util::dejson($c->tenant['settings_json'] ?? null, []);
        $p = self::policyFromSettings(is_array($settings) ? $settings : []);
        $enabled = $p['enabled'] === true;
        return [
            'platform' => 'android',
            'enabled' => $enabled,
            'latest_build' => $p['latest_build'],
            'minimum_build' => $p['minimum_build'],
            'force_update' => $enabled && $p['force_update'] === true,
            'must_update' => $enabled && $p['force_update'] === true && $installed !== null && $installed < $p['minimum_build'],
            'update_available' => $enabled && $installed !== null && $installed < $p['latest_build'],
            'download_url' => $p['download_url'],
            'message_hi' => $p['message_hi'],
            'message_en' => $p['message_en'],
        ];
    }

    public static function admin(Ctx $c): array
    {
        Perm::requireAdmin($c);
        return self::check($c);
    }

    /** Validation is deliberately strict; no arbitrary URL, domain or field names allowed. */
    public static function validated(array $input): array
    {
        $required = array_keys(self::DEFAULT_POLICY);
        foreach ($required as $key) if (!array_key_exists($key, $input)) {
            throw HttpError::bad('missing_field', 'सभी अपडेट फ़ील्ड भरें।', 'All update policy fields are required');
        }
        foreach ($input as $key => $_) if (!in_array($key, $required, true)) {
            throw HttpError::bad('invalid_field', 'अमान्य अपडेट सेटिंग।', 'Unknown update policy setting');
        }
        foreach (['enabled', 'force_update'] as $key) if (!is_bool($input[$key])) {
            throw HttpError::bad('invalid_field', 'हाँ/नहीं सही चुनें।', "Invalid Boolean for $key");
        }
        foreach (['minimum_build', 'latest_build'] as $key) if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > 2147483647) {
            throw HttpError::bad('invalid_build', 'ऐप बिल्ड नंबर सही नहीं है।', "Invalid $key");
        }
        if ($input['latest_build'] < $input['minimum_build']) {
            throw HttpError::bad('invalid_build', 'Latest Build कम से कम Minimum Build जितना हो।', 'Latest build must be at least minimum build');
        }
        foreach (['message_hi', 'message_en'] as $key) {
            if (!is_string($input[$key]) || (function_exists('mb_strlen') ? mb_strlen($input[$key]) : strlen($input[$key])) > 300 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $input[$key])) {
                throw HttpError::bad('invalid_message', 'संदेश अधिकतम 300 अक्षरों का रखें।', 'Invalid update message');
            }
        }
        $url = $input['download_url'];
        if (!is_string($url) || strlen($url) > 500) throw HttpError::bad('invalid_url', 'डाउनलोड लिंक सही नहीं है।', 'Invalid download URL');
        if ($url !== '') {
            $u = parse_url($url);
            $host = strtolower((string)($u['host'] ?? ''));
            if (!is_array($u) || ($u['scheme'] ?? '') !== 'https' ||
                !in_array($host, ['lightvala.com', 'play.google.com'], true) ||
                isset($u['user']) || isset($u['pass']) || isset($u['port']) || isset($u['fragment'])) {
                throw HttpError::bad('invalid_url', 'केवल lightvala.com या Google Play का सुरक्षित HTTPS लिंक दें।', 'Use only HTTPS links on lightvala.com or Google Play');
            }
        }
        if ($input['enabled'] && $input['force_update'] && $url === '') {
            throw HttpError::bad('missing_url', 'Force Update के लिए वैध Download लिंक जरूरी है।', 'A trusted download URL is required for a forced update');
        }
        return $input;
    }

    public static function save(Ctx $c, array $body): array
    {
        Perm::requireAdmin($c);
        $policy = self::validated($body);
        $db = Db::get();
        $tenant = $db->one('SELECT settings_json FROM tenants WHERE id = ?', [$c->tid()]);
        if (!$tenant) throw HttpError::notFound('tenant');
        $s = Util::dejson($tenant['settings_json'], []);
        if (!is_array($s)) $s = [];
        $before = self::policyFromSettings($s);
        $s['android_update'] = $policy;
        $db->exec('UPDATE tenants SET settings_json = ? WHERE id = ?', [Util::json($s), $c->tid()]);
        Audit::log($c->tid(), $c->uid(), 'mobile.update_policy.changed', 'tenant', $c->tid(),
            ['before' => $before, 'after' => $policy], $c->ip);
        return ['policy' => $policy, 'note' => 'Policy saved. The native Android app must implement /mobile/update-policy enforcement.'];
    }
}
