<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Core\{Audit, Clock, Db, HttpError, Request, Util, V};
use Lighthouse\Auth\{AuthService, RateLimit};

/** SaaS operator control plane. Separate login and session table; not a firm role; cannot read firm operational data. */
final class Platform
{
    public static function login(Request $r): array
    {
        RateLimit::hit('plogin:' . $r->ip, 10, 900);
        $email = strtolower(trim(V::str($r->body, 'email', 190)));
        $password = V::str($r->body, 'password', 200);
        $accountHash = Util::sha($email);
        try {
            // Same bucket for existing/unknown accounts; rotating IPs cannot bypass this limit.
            RateLimit::hit('plogin-account:' . $accountHash, 20, 900);
        } catch (HttpError $e) {
            Audit::log(null, null, 'platform.login_throttled', 'platform_admin', null, ['account_hash' => $accountHash], $r->ip);
            throw $e;
        }
        $a = Db::get()->one("SELECT * FROM platform_admins WHERE email = ? AND status = 'ACTIVE'", [$email]);
        $valid = password_verify($password, $a['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi');
        if (!$a || !$valid) throw new HttpError(401, 'bad_login', 'लॉगिन गलत है।', 'Invalid credentials');
        $token = Util::token();
        Db::get()->insert('platform_sessions', ['id' => Util::uuid(), 'platform_admin_id' => $a['id'], 'token_hash' => Util::sha($token), 'expires_at' => Clock::sql(Clock::now()->modify('+8 hours')), 'revoked_at' => null, 'created_at' => Clock::nowSql()]);
        Audit::log(null, null, 'platform.login', 'platform_admin', $a['id'], [], $r->ip);
        return ['token' => $token];
    }

    public static function guard(Request $r): string
    {
        $t = $r->bearer() ?? throw new HttpError(401, 'unauthenticated', 'लॉगिन ज़रूरी है।', 'Login required');
        $s = Db::get()->one('SELECT * FROM platform_sessions WHERE token_hash = ? AND revoked_at IS NULL', [Util::sha($t)]);
        if (!$s || Clock::parse($s['expires_at']) < Clock::now()) throw new HttpError(401, 'session_invalid', 'फिर से लॉगिन करें।', 'Session invalid');
        return $s['platform_admin_id'];
    }

    public static function logout(Request $r): array
    {
        self::guard($r);
        Db::get()->exec('UPDATE platform_sessions SET revoked_at = ? WHERE token_hash = ?', [Clock::nowSql(), Util::sha((string)$r->bearer())]);
        return ['logged_out' => true];
    }

    public static function createTenant(string $pa, array $b): array
    {
        $slug = V::str($b, 'slug', 60);
        if (!preg_match('/^[a-z0-9][a-z0-9\-]{2,59}$/', $slug)) V::invalid('slug');
        $plan = V::uuid($b, 'plan_id', false);
        if ($plan !== null && !Db::get()->val('SELECT 1 FROM plans WHERE id = ?', [$plan])) throw HttpError::notFound('plan');
        $id = Setup::createTenant($slug, V::str($b, 'name_hi', 160), V::str($b, 'name_en', 160), $plan);
        $trialDays = V::int($b, 'trial_days', 0, 365, false);
        if ($trialDays) Db::get()->exec('UPDATE tenants SET trial_ends_at = ?, service_expires_at = ? WHERE id = ?', [Clock::sql(Clock::now()->modify("+$trialDays days")), Clock::sql(Clock::now()->modify("+$trialDays days")), $id]);
        $adminUser = Setup::addUser($id, AuthService::normalizePhone(V::str($b, 'admin_phone', 20)), V::str($b, 'admin_name', 120), 'ADMIN', [], null, (string)V::str($b, 'admin_password', 200), true);
        Audit::log($id, null, 'platform.tenant_create', 'tenant', $id, ['by' => $pa, 'slug' => $slug]);
        return ['tenant_id' => $id, 'admin_user_id' => $adminUser];
    }

    public static function setStatus(string $pa, string $id, array $b): array
    {
        $status = V::enum($b, 'status', ['ACTIVE', 'SUSPENDED']);
        $exp = V::datetime($b, 'service_expires_at', false);
        $n = Db::get()->exec('UPDATE tenants SET status = ?, service_expires_at = COALESCE(?, service_expires_at) WHERE id = ?', [$status, $exp, $id]);
        if (!$n) throw HttpError::notFound('tenant');
        Audit::log($id, null, 'platform.tenant_status', 'tenant', $id, ['by' => $pa, 'status' => $status, 'expires' => $exp]);
        return ['ok' => true];
    }

    public static function listTenants(): array
    {
        return ['tenants' => Db::get()->all('SELECT t.id, t.slug, t.name_hi, t.name_en, t.status, t.trial_ends_at, t.service_expires_at, p.code AS plan, (SELECT COUNT(*) FROM users u WHERE u.tenant_id = t.id) AS users FROM tenants t LEFT JOIN plans p ON p.id = t.plan_id ORDER BY t.created_at')];
    }

    public static function upsertPlan(string $pa, array $b): array
    {
        $code = V::str($b, 'code', 40);
        $ent = isset($b['entitlements']) && is_array($b['entitlements']) ? $b['entitlements'] : [];
        $db = Db::get();
        $id = $db->val('SELECT id FROM plans WHERE code = ?', [$code]);
        if ($id) $db->exec('UPDATE plans SET name = ?, entitlements_json = ?, price_paise = ?, trial_days = ? WHERE id = ?', [V::str($b, 'name', 120), Util::json($ent), V::int($b, 'price_paise', 0, 100_000_000_00, false), V::int($b, 'trial_days', 0, 365, false), $id]);
        else { $id = Util::uuid(); $db->insert('plans', ['id' => $id, 'code' => $code, 'name' => V::str($b, 'name', 120), 'entitlements_json' => Util::json($ent), 'price_paise' => V::int($b, 'price_paise', 0, 100_000_000_00, false), 'trial_days' => V::int($b, 'trial_days', 0, 365, false), 'created_at' => Clock::nowSql()]); }
        return ['plan_id' => $id];
    }
}

