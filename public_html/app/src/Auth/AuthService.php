<?php
declare(strict_types=1);
namespace Lighthouse\Auth;

use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Request, Util, V};
use Lighthouse\Modules\Notify;

final class AuthService
{
    public static function normalizePhone(string $p): string
    {
        // Hindi input keyboards can produce Devanagari digits for the mobile number too.
        // Transliterate before stripping separators; never silently drop those digits.
        $p = strtr($p, ['०'=>'0','१'=>'1','२'=>'2','३'=>'3','४'=>'4','५'=>'5','६'=>'6','७'=>'7','८'=>'8','९'=>'9']);
        $d = preg_replace('/\D+/', '', $p);
        if (strlen($d) === 12 && str_starts_with($d, '91')) $d = substr($d, 2);
        if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
        if (!preg_match('/^[6-9]\d{9}$/', $d)) throw HttpError::bad('bad_phone', 'मोबाइल नंबर सही नहीं है।', 'Invalid Indian mobile number');
        return $d;
    }

    public const MAX_FAILED = 8;          // then the account is locked for LOCK_MINUTES
    public const LOCK_MINUTES = 15;
    public const MAX_FIRMS_PER_PHONE = 10;
    /** What a Labour may do in a WEB session: read own data, ask for an advance, language, PIN change, logout. Nothing else. */
    public const LABOUR_WEB_ROUTES = [
        'GET' => ['#^/me$#', '#^/me/(dashboard|calendar|jobs|attendance|ledger|advances|media|notifications|meals|disputes|work-updates)$#', '#^/duty/state$#', '#^/media/[0-9a-f-]{36}/url$#'],
        'POST' => ['#^/me/advances$#', '#^/me/lang$#', '#^/me/disputes$#', '#^/me/disputes/[0-9a-f-]{36}/reply$#', '#^/me/notifications/([0-9a-f-]{36}/read|read-all)$#', '#^/auth/secret/change$#', '#^/auth/logout$#', '#^/auth/logout-all$#'],
    ];
    public static function labourWebAllowed(string $method, string $path): bool
    {
        foreach (self::LABOUR_WEB_ROUTES[strtoupper($method)] ?? [] as $re) if (preg_match($re, $path)) return true;
        return false;
    } // a phone may work for several firms; firm-less login checks at most this many
    private static ?string $dummy = null;
    /** A real hash, so password_verify costs the same for unknown users (no timing-based enumeration). */
    private static function dummyHash(): string { return self::$dummy ??= password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT); }

    /** Labour: 6–8 digit PIN. Staff (Admin/Manager): ≥ 10 chars with a letter and a digit. */
    /**
     * v0.7.0: a PIN typed on a Hindi keyboard arrives as Devanagari digits (१२३४५६). PINs are stored as ASCII digits,
     * so such a correct PIN always failed as "wrong PIN". A secret made ONLY of digits is mapped to ASCII digits;
     * anything else (passwords with letters) is left exactly as typed. Applied wherever a secret is set or checked.
     */
    public static function canonicalSecret(string $secret): string
    {
        if ($secret !== '' && preg_match('/^[0-9\x{0966}-\x{096F}]+$/u', $secret)) {
            return strtr($secret, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9']);
        }
        return $secret;
    }

    public static function validateSecret(string $role, string $secret): void
    {
        $secret = self::canonicalSecret($secret);
        if ($role === 'LABOUR') {
            if (!preg_match('/^\d{6,8}$/', $secret)) throw HttpError::bad('weak_pin', 'PIN 6 से 8 अंकों का होना चाहिए।', 'PIN must be 6-8 digits');
            if (preg_match('/^(\d)\1+$/', $secret) || in_array($secret, ['123456', '1234567', '12345678', '654321', '000000', '111111'], true)) throw HttpError::bad('weak_pin', 'बहुत आसान PIN है, दूसरा चुनें।', 'PIN too easy');
            return;
        }
        if (mb_strlen($secret) < 10 || !preg_match('/[A-Za-z]/', $secret) || !preg_match('/\d/', $secret)) {
            throw HttpError::bad('weak_password', 'पासवर्ड कम से कम 10 अक्षर का हो, उसमें अक्षर और अंक दोनों हों।', 'Password: at least 10 characters with letters and digits');
        }
    }

    public static function hashSecret(string $secret): string { return password_hash(self::canonicalSecret($secret), PASSWORD_DEFAULT); }

    /**
     * Password / PIN login (no OTP). Same error for unknown phone, wrong secret, inactive user (no enumeration).
     * Mobile: one ACTIVE device binding per user; a different phone creates a PENDING change request and NO session.
     * Web: only ADMIN / MANAGER.
     */
    public static function login(Request $r): array
    {
        $b = $r->body;
        // Firm code is OPTIONAL: one website, one login. Without it the firm is found from the mobile number + secret.
        $slug = strtolower((string)V::str($b, 'firm', 60, false));
        $phone = self::normalizePhone(V::str($b, 'phone', 20));
        $secret = self::canonicalSecret((string)V::str($b, 'secret', 200));
        $client = V::enum($b, 'client', ['mobile', 'web']);
        RateLimit::hit('login:ip:' . $r->ip, 40, 900);
        RateLimit::hit('login:acct:' . ($slug !== '' ? $slug : '*') . ':' . $phone, 20, 900);
        if ($slug !== '') RateLimit::hit('login:acct:*:' . $phone, 20, 900); // one budget per phone across both forms
        $db = Db::get();
        $candidates = $slug !== ''
            ? $db->all("SELECT u.* FROM users u JOIN tenants t ON t.id = u.tenant_id WHERE t.slug = ? AND u.phone = ? AND u.status = 'ACTIVE'", [$slug, $phone])
            : $db->all("SELECT u.* FROM users u JOIN tenants t ON t.id = u.tenant_id WHERE u.phone = ? AND u.status = 'ACTIVE' ORDER BY t.created_at LIMIT " . self::MAX_FIRMS_PER_PHONE, [$phone]);
        [$tenant, $user] = self::verifyCandidates($candidates, $secret, $client, $r->ip);
        if ($tenant['status'] !== 'ACTIVE') throw new HttpError(402, 'firm_suspended', 'फर्म की सेवा बंद है। एडमिन से संपर्क करें।', 'Firm suspended'); // no session for a suspended firm
        if (password_needs_rehash($user['secret_hash'], PASSWORD_DEFAULT)) $db->exec('UPDATE users SET secret_hash = ? WHERE id = ?', [self::hashSecret($secret), $user['id']]);
        $db->exec('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?', [$user['id']]);
        $user = $db->one('SELECT * FROM users WHERE id = ?', [$user['id']]);
        return Db::get()->tx(function (Db $db) use ($tenant, $user, $client, $b, $r) {
            if ($client === 'web') {
                // Labour may use the website too, but only for their OWN data (see LABOUR_WEB_ROUTES in guard()).
                // Duty/GPS/attendance/voice/photos stay on the one Admin-approved phone (One Labour – One Device).
                return self::openSession($tenant, $user, null, 'WEB', ($user['role'] === 'LABOUR' ? 8 : 12) * 3600);
            }
            $installId = V::str($b, 'install_id', 100);
            if (strlen($installId) < 16) V::invalid('install_id');
            $label = V::str($b, 'device_label', 120, false);
            $hash = Util::sha($tenant['id'] . '|' . $installId);
            $active = $db->one("SELECT * FROM device_bindings WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE' FOR UPDATE", [$tenant['id'], $user['id']]);
            if (!$active) {
                $id = Util::uuid();
                $db->insert('device_bindings', ['id' => $id, 'tenant_id' => $tenant['id'], 'user_id' => $user['id'], 'install_id_hash' => $hash, 'credential_hash' => null,
                    'device_label' => $label, 'platform' => 'android', 'status' => 'ACTIVE', 'active_flag' => 1, 'push_token' => null, 'reason' => 'first_device', 'requested_at' => Clock::nowSql(), 'decided_by' => null, 'decided_at' => Clock::nowSql()]);
                Audit::log($tenant['id'], $user['id'], 'device.bind_first', 'device_binding', $id, ['label' => $label], $r->ip);
                return self::openSession($tenant, $user, $id, 'MOBILE', 30 * 86400);
            }
            if (hash_equals($active['install_id_hash'], $hash)) return self::openSession($tenant, $user, $active['id'], 'MOBILE', 30 * 86400);
            // Different phone: create or reuse a pending change request. No session, no data access.
            $pending = $db->one("SELECT id FROM device_bindings WHERE tenant_id = ? AND user_id = ? AND status = 'PENDING' AND install_id_hash = ?", [$tenant['id'], $user['id'], $hash]);
            $reqId = $pending['id'] ?? Util::uuid();
            if (!$pending) {
                $db->insert('device_bindings', ['id' => $reqId, 'tenant_id' => $tenant['id'], 'user_id' => $user['id'], 'install_id_hash' => $hash, 'credential_hash' => null,
                    'device_label' => $label, 'platform' => 'android', 'status' => 'PENDING', 'active_flag' => null, 'push_token' => null, 'reason' => V::str($b, 'reason', 255, false), 'requested_at' => Clock::nowSql(), 'decided_by' => null, 'decided_at' => null]);
                Audit::log($tenant['id'], $user['id'], 'device.change_requested', 'device_binding', $reqId, ['label' => $label, 'previous' => $active['device_label']], $r->ip);
                Notify::admins($tenant['id'], 'DEVICE_CHANGE', 'device:' . $reqId, ['user_name' => $user['name'], 'new_device' => $label, 'old_device' => $active['device_label']]);
            }
            $db->pdo->commit(); $db->pdo->beginTransaction(); // keep the pending request, then refuse
            throw new HttpError(403, 'device_change_pending', 'नया फोन है। एडमिन की मंज़ूरी के बाद ही लॉगिन होगा।', 'New device needs Admin approval', ['request_id' => $reqId]);
        });
    }

    /**
     * Picks the ONE account (among the phone's active accounts, optionally narrowed to one firm) whose secret matches.
     * - none known / none match: the same generic 401 (no enumeration); every unlocked candidate counts one failure
     * - all candidates locked: 423 (a locked account's secret is never checked, so lockout cannot be probed)
     * - several firms match the same phone + secret: 409 choose_firm with only those firms; no session
     * @return array{0: array, 1: array} [tenant row, user row]
     */
    private static function verifyCandidates(array $cands, string $secret, string $client, ?string $ip): array
    {
        $fail = fn() => new HttpError(401, 'login_failed', 'मोबाइल नंबर या पासवर्ड/PIN गलत है।', 'Invalid phone or password/PIN');
        $db = Db::get();
        $cands = array_values(array_filter($cands, fn($u) => !empty($u['secret_hash'])));
        if (!$cands) { password_verify($secret, self::dummyHash()); throw $fail(); }
        $now = Clock::now();
        $open = array_values(array_filter($cands, fn($u) => $u['locked_until'] === null || Clock::parse($u['locked_until']) <= $now));
        if (!$open) {
            password_verify($secret, self::dummyHash());
            throw new HttpError(423, 'account_locked', 'बहुत बार गलत कोशिश हुई। ' . self::LOCK_MINUTES . ' मिनट बाद फिर करें या एडमिन से PIN/पासवर्ड रीसेट करवाएँ।', 'Account temporarily locked');
        }
        $match = array_values(array_filter($open, fn($u) => password_verify($secret, $u['secret_hash'])));
        if (!$match) {
            foreach ($open as $u) {
                $n = (int)$u['failed_logins'] + 1;
                $lock = $n >= self::MAX_FAILED ? Clock::sql(Clock::now()->modify('+' . self::LOCK_MINUTES . ' minutes')) : null;
                $db->exec('UPDATE users SET failed_logins = ?, locked_until = COALESCE(?, locked_until) WHERE id = ?', [$n, $lock, $u['id']]);
                Audit::log($u['tenant_id'], $u['id'], $lock ? 'login.locked' : 'login.failed', 'user', $u['id'], ['client' => $client], $ip);
            }
            throw $fail();
        }
        if (count($match) > 1) {
            $firms = [];
            foreach ($match as $u) {
                $t = $db->one('SELECT slug, name_hi, name_en FROM tenants WHERE id = ?', [$u['tenant_id']]);
                $firms[] = ['slug' => $t['slug'], 'name_hi' => $t['name_hi'], 'name_en' => $t['name_en']];
            }
            throw new HttpError(409, 'choose_firm', 'यह नंबर एक से ज़्यादा फर्म में है। अपनी फर्म चुनें।', 'This number belongs to more than one firm: choose yours', ['firms' => $firms]);
        }
        return [$db->one('SELECT * FROM tenants WHERE id = ?', [$match[0]['tenant_id']]), $match[0]];
    }

    /** Admin sets / resets a user's password or PIN. Revokes that user's sessions. Managers cannot do this. */
    public static function setSecret(Ctx $c, string $userId, array $b): array
    {
        Perm::requireAdmin($c);
        $u = Db::get()->one('SELECT * FROM users WHERE id = ? AND tenant_id = ?', [$userId, $c->tid()]) ?? throw HttpError::notFound('user');
        $secret = (string)V::str($b, 'secret', 200);
        self::validateSecret($u['role'], $secret);
        $must = isset($b['must_change']) ? (bool)$b['must_change'] : $u['role'] !== 'LABOUR';
        Db::get()->exec('UPDATE users SET secret_hash = ?, must_change_secret = ?, failed_logins = 0, locked_until = NULL, secret_changed_at = ? WHERE id = ?', [self::hashSecret($secret), $must ? 1 : 0, Clock::nowSql(), $userId]);
        $revoked = Db::get()->exec('UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL' . ($userId === $c->uid() ? ' AND id <> ?' : ''), $userId === $c->uid() ? [Clock::nowSql(), $userId, $c->sessionId] : [Clock::nowSql(), $userId]);
        Audit::log($c->tid(), $c->uid(), 'secret.reset', 'user', $userId, ['must_change' => $must, 'sessions_revoked' => $revoked], $c->ip); // never logs the secret
        return ['ok' => true, 'must_change' => $must, 'sessions_revoked' => $revoked];
    }

    /** Self-service change (also clears must_change). Requires the current secret. Other sessions are revoked. */
    public static function changeOwnSecret(Ctx $c, array $b): array
    {
        $cur = self::canonicalSecret((string)V::str($b, 'current', 200));
        $new = self::canonicalSecret((string)V::str($b, 'new', 200));
        RateLimit::hit('secretchg:' . $c->uid(), 10, 900);
        $u = Db::get()->one('SELECT * FROM users WHERE id = ?', [$c->uid()]);
        if (!$u['secret_hash'] || !password_verify($cur, $u['secret_hash'])) throw new HttpError(401, 'login_failed', 'पुराना पासवर्ड/PIN गलत है।', 'Current password/PIN is wrong');
        if (hash_equals($cur, $new)) throw HttpError::bad('same_secret', 'नया पासवर्ड पुराने से अलग रखें।', 'New must differ from current');
        self::validateSecret($u['role'], $new);
        Db::get()->exec('UPDATE users SET secret_hash = ?, must_change_secret = 0, secret_changed_at = ? WHERE id = ?', [self::hashSecret($new), Clock::nowSql(), $c->uid()]);
        Db::get()->exec('UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND id <> ? AND revoked_at IS NULL', [Clock::nowSql(), $c->uid(), $c->sessionId]);
        Audit::log($c->tid(), $c->uid(), 'secret.change', 'user', $c->uid(), [], $c->ip);
        return ['ok' => true];
    }

    private static function openSession(array $tenant, array $user, ?string $bindingId, string $kind, int $ttl): array
    {
        $token = Util::token(32);
        $id = Util::uuid();
        Db::get()->insert('sessions', ['id' => $id, 'tenant_id' => $tenant['id'], 'user_id' => $user['id'], 'device_binding_id' => $bindingId, 'kind' => $kind,
            'token_hash' => Util::sha($token), 'expires_at' => Clock::sql(Clock::now()->modify("+$ttl seconds")), 'revoked_at' => null, 'created_at' => Clock::nowSql(), 'last_used_at' => null]);
        Audit::log($tenant['id'], $user['id'], 'session.open', 'session', $id, ['kind' => $kind]);
        $response = ['token' => $token, 'expires_in' => $ttl, 'user' => self::publicUser($user, $tenant)];
        if ($user['role'] === 'ADMIN') {
            // A fast, read-only version check on every successful Admin login.
            // Upgrades are exclusively run by the existing locked/backup-verified CLI cron runner;
            // never apply DDL in an HTTP login or bypass the approved-release workflow.
            $response['db_upgrade'] = ['check_on_login' => true, 'pending' => \Lighthouse\Core\ReleaseRunner::due(), 'runner' => 'cron'];
        }
        if ($kind === 'MOBILE') {
            $response['mobile_update'] = \Lighthouse\Modules\MobileUpdates::policyFromSettings(
                Util::dejson($tenant['settings_json'] ?? null, []));
        }
        return $response;
    }

    public static function publicUser(array $u, array $t): array
    {
        return ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role'], 'capabilities' => Util::dejson($u['capabilities_json'], []), 'worker_id' => $u['worker_id'], 'lang' => $u['lang'],
            'firm' => ['slug' => $t['slug'], 'name_hi' => $t['name_hi'], 'name_en' => $t['name_en'], 'branding' => Util::dejson($t['branding_json'], new \stdClass()), 'timezone' => $t['timezone']], 'must_change_secret' => (int)($u['must_change_secret'] ?? 0) === 1];
    }

    /** Resolve bearer token -> Ctx. Mobile sessions must also present the bound install id (X-Device-Id). */
    public static function guard(Request $r): Ctx
    {
        $token = $r->bearer() ?? throw new HttpError(401, 'unauthenticated', 'कृपया फिर से लॉगिन करें।', 'Login required');
        $db = Db::get();
        $s = $db->one('SELECT * FROM sessions WHERE token_hash = ?', [Util::sha($token)]);
        if (!$s || $s['revoked_at'] !== null || Clock::parse($s['expires_at']) < Clock::now()) throw new HttpError(401, 'session_invalid', 'कृपया फिर से लॉगिन करें।', 'Session expired or revoked');
        $tenant = $db->one('SELECT * FROM tenants WHERE id = ?', [$s['tenant_id']]);
        $user = $db->one('SELECT * FROM users WHERE id = ? AND tenant_id = ?', [$s['user_id'], $s['tenant_id']]);
        if (!$tenant || !$user || $user['status'] !== 'ACTIVE') throw new HttpError(401, 'session_invalid', 'कृपया फिर से लॉगिन करें।', 'User inactive');
        if ($s['kind'] === 'MOBILE') {
            $binding = $db->one('SELECT * FROM device_bindings WHERE id = ? AND tenant_id = ?', [$s['device_binding_id'], $tenant['id']]);
            $dev = $r->header('x-device-id');
            if (!$binding || $binding['status'] !== 'ACTIVE' || $dev === null || !hash_equals($binding['install_id_hash'], Util::sha($tenant['id'] . '|' . $dev))) {
                throw new HttpError(401, 'device_not_active', 'यह फोन अब इस खाते से जुड़ा नहीं है।', 'Device binding not active');
            }
        }
        $readOnly = false;
        if ($tenant['status'] !== 'ACTIVE') throw new HttpError(402, 'firm_suspended', 'फर्म की सेवा बंद है। एडमिन से संपर्क करें।', 'Firm suspended');
        $exp = $tenant['service_expires_at'] ?? null;
        if ($exp !== null && Clock::parse($exp) < Clock::now()) $readOnly = true; // expired plan: reads only
        if ($readOnly && $r->method !== 'GET') throw new HttpError(402, 'subscription_expired', 'प्लान की अवधि खत्म। केवल देख सकते हैं।', 'Subscription expired: read-only');
        if ($s['last_used_at'] === null || Clock::now()->getTimestamp() - Clock::parse($s['last_used_at'])->getTimestamp() > 300) {
            $db->exec('UPDATE sessions SET last_used_at = ? WHERE id = ?', [Clock::nowSql(), $s['id']]);
        }
        if ($user['role'] === 'LABOUR' && $s['kind'] === 'WEB' && !self::labourWebAllowed($r->method, $r->path)) {
            throw new HttpError(403, 'labour_app_only', 'यह काम सिर्फ़ आपके रजिस्टर्ड फ़ोन के ऐप से होगा।', 'Only from your registered phone (Lighthouse app)');
        }
        if ((int)($user['must_change_secret'] ?? 0) === 1 && !in_array($r->path, ['/me', '/auth/secret/change', '/auth/logout'], true)) {
            throw new HttpError(403, 'secret_change_required', 'पहले अपना पासवर्ड/PIN बदलें।', 'Change your password/PIN first');
        }
        $caps = $user['role'] === 'MANAGER' ? Util::dejson($user['capabilities_json'], []) : [];
        return new Ctx($tenant, $user, $caps, $s['id'], $s['device_binding_id'], $r->ip, $readOnly);
    }

    /** v0.7.4 Admin: end every session of one user of THIS firm (device binding is kept; next login on the bound phone works). */
    public static function revokeUserSessions(Ctx $c, string $userId): array
    {
        Perm::requireAdmin($c);
        $u = Db::get()->one('SELECT id FROM users WHERE id = ? AND tenant_id = ?', [$userId, $c->tid()]) ?? throw HttpError::notFound('user');
        $self = $u['id'] === $c->uid(); // an Admin never logs themselves out of the session they are using
        $n = Db::get()->exec('UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND tenant_id = ? AND revoked_at IS NULL' . ($self ? ' AND id <> ?' : ''),
            $self ? [Clock::nowSql(), $userId, $c->tid(), $c->sessionId] : [Clock::nowSql(), $userId, $c->tid()]);
        Audit::log($c->tid(), $c->uid(), 'sessions.revoke_all', 'user', $userId, ['sessions_revoked' => $n, 'kept_current' => $self], $c->ip);
        return ['sessions_revoked' => $n];
    }

    /** v0.7.4 self-service: log out all my OTHER sessions (lost phone, shared computer). */
    public static function logoutOtherSessions(Ctx $c): array
    {
        $n = Db::get()->exec('UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND tenant_id = ? AND id <> ? AND revoked_at IS NULL', [Clock::nowSql(), $c->uid(), $c->tid(), $c->sessionId]);
        Audit::log($c->tid(), $c->uid(), 'sessions.logout_others', 'user', $c->uid(), ['sessions_revoked' => $n], $c->ip);
        return ['sessions_revoked' => $n];
    }

    public static function logout(Ctx $c): array
    {
        Db::get()->exec('UPDATE sessions SET revoked_at = ? WHERE id = ?', [Clock::nowSql(), $c->sessionId]);
        return ['logged_out' => true];
    }

    // ---------------------------------------------------------------- device change decisions (Admin only)
    public static function pendingDevices(Ctx $c): array
    {
        Perm::requireAdmin($c);
        $rows = Db::get()->all("SELECT d.id, d.user_id, u.name, d.device_label, d.reason, d.requested_at,
                (SELECT a.device_label FROM device_bindings a WHERE a.user_id = d.user_id AND a.status = 'ACTIVE') AS current_device
            FROM device_bindings d JOIN users u ON u.id = d.user_id WHERE d.tenant_id = ? AND d.status = 'PENDING' ORDER BY d.requested_at", [$c->tid()]);
        return ['requests' => $rows];
    }

    public static function decideDevice(Ctx $c, string $id, string $decision, ?string $reason): array
    {
        Perm::requireAdmin($c);
        return Db::get()->tx(function (Db $db) use ($c, $id, $decision, $reason) {
            $req = $db->one('SELECT * FROM device_bindings WHERE id = ? AND tenant_id = ? FOR UPDATE', [$id, $c->tid()]) ?? throw HttpError::notFound('device request');
            if ($req['status'] !== 'PENDING') throw HttpError::conflict('already_decided', 'यह अनुरोध पहले ही तय हो चुका है।', 'Already decided');
            if ($decision === 'reject') {
                $db->exec("UPDATE device_bindings SET status = 'REJECTED', decided_by = ?, decided_at = ?, reason = ? WHERE id = ?", [$c->uid(), Clock::nowSql(), $reason, $id]);
                Audit::log($c->tid(), $c->uid(), 'device.reject', 'device_binding', $id, ['reason' => $reason], $c->ip);
                return ['status' => 'REJECTED'];
            }
            $old = $db->one("SELECT id FROM device_bindings WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE' FOR UPDATE", [$c->tid(), $req['user_id']]);
            if ($old) {
                $db->exec("UPDATE device_bindings SET status = 'REVOKED', active_flag = NULL, decided_by = ?, decided_at = ? WHERE id = ?", [$c->uid(), Clock::nowSql(), $old['id']]);
                $db->exec('UPDATE sessions SET revoked_at = ? WHERE device_binding_id = ? AND revoked_at IS NULL', [Clock::nowSql(), $old['id']]);
            }
            // end any active duty from the old phone so it cannot keep streaming GPS
            $db->exec("UPDATE duty_sessions SET status = 'ENDED', active_flag = NULL, ended_at = ?, end_reason = 'DEVICE_CHANGED' WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE'", [Clock::nowSql(), $c->tid(), $req['user_id']]);
            $db->exec("UPDATE device_bindings SET status = 'ACTIVE', active_flag = 1, decided_by = ?, decided_at = ? WHERE id = ?", [$c->uid(), Clock::nowSql(), $id]);
            Audit::log($c->tid(), $c->uid(), 'device.approve', 'device_binding', $id, ['revoked' => $old['id'] ?? null], $c->ip);
            return ['status' => 'ACTIVE', 'revoked_binding_id' => $old['id'] ?? null];
        });
    }
}
