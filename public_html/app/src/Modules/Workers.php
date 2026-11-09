<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\{AuthService, Perm};
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/** Stable worker identity independent of phone. One-day/temporary workers share the same ledger model. */
final class Workers
{
    public static function create(Ctx $c, array $b): array
    {
        Perm::requireAdmin($c);
        $db = Db::get();
        return $db->tx(function (Db $db) use ($c, $b) {
            $id = Util::uuid();
            $phone = isset($b['phone']) && $b['phone'] !== '' ? AuthService::normalizePhone((string)$b['phone']) : null;
            // v0.7.5 (L01): same phone already on a worker of this firm -> ask; never create a silent duplicate, never auto-merge
            if ($phone && empty($b['confirm_new'])) {
                $dup = $db->all('SELECT * FROM workers WHERE tenant_id = ? AND phone = ? LIMIT 5', [$c->tid(), $phone]);
                if ($dup) throw HttpError::conflict('duplicate_worker', 'इस फ़ोन नंबर से एक लेबर पहले से है। वही हैं तो पुरानी प्रोफ़ाइल खोलें; नए हैं तो "फिर भी नया बनाएँ" चुनें।',
                    'A worker with this phone already exists', ['matches' => array_map([self::class, 'pub'], $dup)]);
            }
            $category = V::enum($b, 'category', ['PERMANENT', 'TEMPORARY', 'ONE_DAY'], false) ?? 'PERMANENT';
            $code = V::str($b, 'code', 30, false) ?? Staff::nextCode($c->tid()); // MAX-based: never collides after deletions/imports
            $db->insert('workers', ['id' => $id, 'tenant_id' => $c->tid(), 'code' => $code, 'name_hi' => V::str($b, 'name_hi', 120), 'name_en' => V::str($b, 'name_en', 120, false), 'phone' => $phone,
                'phone_type' => V::enum($b, 'phone_type', ['SMARTPHONE', 'FEATURE', 'NONE'], false) ?? ($phone ? 'SMARTPHONE' : 'NONE'), 'category' => $category, 'photo_media_id' => null,
                'status' => 'ACTIVE', 'created_by' => $c->uid(), 'created_at' => Clock::nowSql()]);
            $rate = V::int($b, 'rate_paise', 100, 10_000_000, false);
            if ($rate) $db->insert('worker_rates', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'worker_id' => $id, 'rate_paise' => $rate, 'effective_from' => V::date($b, 'rate_from', false) ?? '2000-01-01', 'created_by' => $c->uid(), 'created_at' => Clock::nowSql()]);
            $userId = null;
            if ($phone && ($b['phone_type'] ?? 'SMARTPHONE') === 'SMARTPHONE' && !empty($b['create_login'])) {
                $userId = Setup::addUser($c->tid(), $phone, V::str($b, 'name_hi', 120), 'LABOUR', [], $id, (string)V::str($b, 'pin', 8), !empty($b['pin_must_change']));
            }
            Audit::log($c->tid(), $c->uid(), 'worker.create', 'worker', $id, ['category' => $category, 'rate_paise' => $rate, 'login' => (bool)$userId], $c->ip);
            return ['worker' => self::pub(Repo::must('workers', $c->tid(), $id)), 'user_id' => $userId];
        });
    }

    /** Quick One-Day worker: name + date + site + shift + rate. Phone/photo optional. Suggests possible existing matches first. */
    public static function quickOneDay(Ctx $c, array $b): array
    {
        Perm::requireAdmin($c);
        $matches = self::matches($c, ['name' => $b['name_hi'] ?? '', 'phone' => $b['phone'] ?? null]);
        if ($matches['matches'] && empty($b['confirm_new'])) {
            return ['needs_decision' => true, 'question_hi' => 'पुराने मजदूर का रिकॉर्ड मिला। क्या यही हैं?', 'matches' => $matches['matches']];
        }
        return Db::get()->tx(function () use ($c, $b) {
            $w = self::create($c, $b + ['category' => 'ONE_DAY']);
            $a = Masters::assign($c, ['worker_id' => $w['worker']['id'], 'event_site_id' => $b['event_site_id'] ?? null, 'business_date' => $b['business_date'] ?? null, 'shift_kind' => $b['shift_kind'] ?? 'DAY']);
            return $w + ['assignment' => $a];
        });
    }

    /** Repeat-worker matching: never auto-merge; returns candidates with the evidence that matched. */
    public static function matches(Ctx $c, array $q): array
    {
        Perm::requireStaff($c);
        $name = trim((string)($q['name'] ?? ''));
        $phone = null;
        if (!empty($q['phone'])) { try { $phone = AuthService::normalizePhone((string)$q['phone']); } catch (HttpError) {} }
        $out = [];
        foreach (Db::get()->all('SELECT * FROM workers WHERE tenant_id = ? LIMIT 2000', [$c->tid()]) as $w) {
            $evidence = [];
            if ($phone && $w['phone'] === $phone) $evidence[] = 'PHONE';
            if ($name !== '' && (mb_strtolower($w['name_hi']) === mb_strtolower($name) || mb_strtolower((string)$w['name_en']) === mb_strtolower($name))) $evidence[] = 'SAME_NAME';
            if ($evidence) $out[] = ['worker' => self::pub($w), 'evidence' => $evidence, 'note' => in_array('PHONE', $evidence, true) ? 'strong' : 'name only — verify by photo/ID'];
        }
        return ['matches' => $out];
    }

    public static function list(Ctx $c, array $q): array
    {
        Perm::requireStaff($c);
        $cat = $q['category'] ?? 'PERMANENT';
        $sql = 'SELECT * FROM workers WHERE tenant_id = ? AND status = ?'; $p = [$c->tid(), $q['status'] ?? 'ACTIVE'];
        if ($cat !== 'ALL') { $sql .= ' AND category = ?'; $p[] = $cat; }
        $rows = Db::get()->all($sql . ' ORDER BY name_hi LIMIT 1000', $p);
        $canPay = $c->isAdmin() || Perm::has($c, 'payroll.view');
        $bal = $canPay ? Payroll::balancesFor($c->tid(), array_column($rows, 'id')) : [];
        return ['workers' => array_map(fn($w) => self::pub($w) + ($canPay ? ['balance' => $bal[$w['id']]] : []), $rows)];
    }

    public static function setCategory(Ctx $c, string $id, array $b): array
    {
        Perm::requireAdmin($c);
        Repo::must('workers', $c->tid(), $id);
        $cat = V::enum($b, 'category', ['PERMANENT', 'TEMPORARY', 'ONE_DAY']);
        Db::get()->exec('UPDATE workers SET category = ? WHERE id = ?', [$cat, $id]);
        Audit::log($c->tid(), $c->uid(), 'worker.category', 'worker', $id, ['category' => $cat], $c->ip);
        return ['worker' => self::pub(Repo::must('workers', $c->tid(), $id))];
    }

    /** Later smartphone activation: same worker_id, history preserved. Device binding happens at the first PIN login. */
    public static function linkLogin(Ctx $c, string $id, array $b): array
    {
        Perm::requireAdmin($c);
        $w = Repo::must('workers', $c->tid(), $id);
        $phone = AuthService::normalizePhone(V::str($b, 'phone', 20));
        $db = Db::get();
        if ($db->val('SELECT 1 FROM users WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $id])) throw HttpError::conflict('login_exists', 'इस लेबर का लॉगिन पहले से है।', 'Login already exists');
        $uid = Setup::addUser($c->tid(), $phone, $w['name_hi'], 'LABOUR', [], $id, (string)V::str($b, 'pin', 8), !empty($b['pin_must_change']));
        $db->exec("UPDATE workers SET phone = ?, phone_type = 'SMARTPHONE' WHERE id = ?", [$phone, $id]);
        Audit::log($c->tid(), $c->uid(), 'worker.link_login', 'worker', $id, ['user_id' => $uid], $c->ip);
        return ['user_id' => $uid];
    }

    public static function setCapabilities(Ctx $c, string $userId, array $b): array
    {
        Perm::requireAdmin($c);
        $u = Repo::must('users', $c->tid(), $userId);
        if ($u['role'] !== 'MANAGER') throw HttpError::bad('not_manager', 'अनुमतियाँ सिर्फ़ मैनेजर खाते पर।', 'Capabilities apply to MANAGER only');
        $caps = [];
        if (!empty($b['template'])) $caps = Perm::TEMPLATES[$b['template']] ?? V::invalid('template');
        if (isset($b['capabilities'])) $caps = array_merge($caps, is_array($b['capabilities']) ? $b['capabilities'] : V::invalid('capabilities'));
        $caps = Perm::normalizeCaps($caps);
        Db::get()->exec('UPDATE users SET capabilities_json = ? WHERE id = ?', [Util::json($caps), $userId]);
        Audit::log($c->tid(), $c->uid(), 'permissions.set', 'user', $userId, ['capabilities' => $caps], $c->ip);
        return ['capabilities' => $caps];
    }

    public static function createStaff(Ctx $c, array $b): array
    {
        Perm::requireAdmin($c);
        $role = V::enum($b, 'role', ['ADMIN', 'MANAGER']);
        $caps = $role === 'MANAGER' ? Perm::normalizeCaps(array_merge(Perm::TEMPLATES[$b['template'] ?? ''] ?? [], is_array($b['capabilities'] ?? null) ? $b['capabilities'] : [])) : [];
        $worker = Repo::ref('workers', $c->tid(), $b, 'worker_id');
        if ($worker && Db::get()->val('SELECT 1 FROM users WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $worker['id']])) throw HttpError::conflict('login_exists', 'इस लेबर का लॉगिन पहले से है।', 'Worker already linked to a login');
        $uid = Setup::addUser($c->tid(), AuthService::normalizePhone(V::str($b, 'phone', 20)), V::str($b, 'name', 120), $role, $caps, $worker['id'] ?? null, (string)V::str($b, 'password', 200), true);
        Audit::log($c->tid(), $c->uid(), 'staff.create', 'user', $uid, ['role' => $role, 'caps' => $caps], $c->ip);
        return ['user_id' => $uid, 'capabilities' => $caps];
    }

    public static function pub(array $w): array
    {
        return ['id' => $w['id'], 'code' => $w['code'], 'name_hi' => $w['name_hi'], 'name_en' => $w['name_en'], 'phone_type' => $w['phone_type'], 'category' => $w['category'], 'status' => $w['status'], 'photo_media_id' => $w['photo_media_id']];
    }
}
