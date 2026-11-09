<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\{AuthService, Perm};
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/**
 * Staff & Labour management (Admin). One employee profile (`workers` row) per person, phone optional; an optional login
 * (`users` row: ADMIN / MANAGER / LABOUR only) linked by worker_id. "Driver", "Electrician", ... are staff types or
 * MANAGER capability templates, never login roles. Everything is scoped to the caller's firm; ids from other firms → 404.
 */
final class Staff
{
    public const STAFF_TYPES = ['ELECTRICIAN', 'LIGHT_TECHNICIAN', 'PAR_LIGHT', 'TRUSS', 'MOVING_HEAD', 'LED', 'DRIVER', 'GENERAL_LABOUR', 'SUPERVISOR', 'OFFICE', 'OTHER'];
    private const PROFILE_FIELDS = ['name_hi', 'name_en', 'display_name', 'staff_type', 'skills', 'joined_on', 'notes', 'shift_preference', 'pickup_available', 'phone_type', 'category'];

    // ---------------------------------------------------------------- onboarding wizard (one transaction)
    /**
     * Step A profile + Step B pay + Step C optional login, created atomically. Called through Idempotency (same key → same
     * result, no duplicate). Possible duplicates inside the firm are reported, never silently created or merged.
     */
    public static function onboard(Ctx $c, array $b): array
    {
        Perm::requireAdmin($c);
        $db = Db::get();
        $name = V::str($b, 'name_hi', 120);
        $phone = isset($b['phone']) && trim((string)$b['phone']) !== '' ? AuthService::normalizePhone((string)$b['phone']) : null;
        $phoneType = V::enum($b, 'phone_type', ['SMARTPHONE', 'FEATURE', 'NONE'], false) ?? ($phone ? 'SMARTPHONE' : 'NONE');
        if ($phoneType !== 'NONE' && !$phone) throw HttpError::bad('phone_required', 'फ़ोन वाले कर्मचारी का मोबाइल नंबर लिखें, या "फ़ोन नहीं" चुनें।', 'Enter the mobile number, or choose "no phone"');
        $login = is_array($b['login'] ?? null) ? $b['login'] : [];
        $loginOn = !empty($login['enabled']);
        $role = $loginOn ? V::enum($login, 'role', ['LABOUR', 'MANAGER', 'ADMIN']) : null;
        if ($loginOn) {
            if (!$phone) throw HttpError::bad('phone_required', 'लॉगिन के लिए मोबाइल नंबर ज़रूरी है।', 'A mobile number is required for a login');
            if ($role === 'LABOUR' && $phoneType !== 'SMARTPHONE') throw HttpError::bad('smartphone_required', 'लेबर ऐप लॉगिन के लिए Android स्मार्टफ़ोन ज़रूरी है।', 'Labour app login needs an Android smartphone');
            AuthService::validateSecret($role, (string)V::str($login, 'secret', 200));
        }
        $caps = [];
        if ($role === 'MANAGER') {
            $tpl = V::str($login, 'template', 30, false);
            if ($tpl !== null && !isset(Perm::TEMPLATES[$tpl])) V::invalid('template');
            $caps = Perm::normalizeCaps(array_merge($tpl ? Perm::TEMPLATES[$tpl] : [], is_array($login['capabilities'] ?? null) ? $login['capabilities'] : []));
        }
        $profile = self::profileFields($b, true);
        $rate = V::int($b, 'rate_paise', 100, 10_000_000, false);
        $rateFrom = V::date($b, 'rate_from', false) ?? Clock::localDate($c->tz());

        if ($phone && $loginOn && $db->val('SELECT 1 FROM users WHERE tenant_id = ? AND phone = ?', [$c->tid(), $phone])) {
            throw HttpError::conflict('phone_in_use', 'इस मोबाइल नंबर का लॉगिन इस फर्म में पहले से है। उसी कर्मचारी की प्रोफ़ाइल खोलें।', 'This mobile already has a login in this firm');
        }
        if (empty($b['confirm_duplicate'])) {
            $m = Workers::matches($c, ['name' => $name, 'phone' => $phone])['matches'];
            if ($m) return ['needs_decision' => true, 'question_hi' => 'इसी नाम/नंबर का कर्मचारी पहले से है। फिर भी नया बनाएँ?', 'matches' => $m];
        }
        return $db->tx(function (Db $db) use ($c, $b, $name, $phone, $phoneType, $profile, $rate, $rateFrom, $loginOn, $role, $caps, $login) {
            $id = Util::uuid();
            $code = self::nextCode($c->tid());
            $db->insert('workers', ['id' => $id, 'tenant_id' => $c->tid(), 'code' => $code, 'name_hi' => $name, 'name_en' => $profile['name_en'] ?? null, 'phone' => $phone,
                'phone_type' => $phoneType, 'category' => $profile['category'] ?? 'PERMANENT', 'photo_media_id' => null, 'status' => 'ACTIVE', 'created_by' => $c->uid(), 'created_at' => Clock::nowSql(),
                'staff_type' => $profile['staff_type'] ?? null, 'skills_json' => $profile['skills_json'] ?? null, 'display_name' => $profile['display_name'] ?? null,
                'joined_on' => $profile['joined_on'] ?? Clock::localDate($c->tz()), 'notes' => $profile['notes'] ?? null, 'shift_preference' => $profile['shift_preference'] ?? null,
                'pickup_available' => (int)($profile['pickup_available'] ?? 0), 'updated_at' => Clock::nowSql(), 'deactivated_at' => null]);
            if ($rate) $db->insert('worker_rates', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'worker_id' => $id, 'rate_paise' => $rate, 'effective_from' => $rateFrom, 'created_by' => $c->uid(), 'created_at' => Clock::nowSql()]);
            $userId = null;
            if ($loginOn) {
                // Admin-set PIN/password: always changed by the person at first login; never shown again, never recoverable.
                $userId = Setup::addUser($c->tid(), $phone, $profile['display_name'] ?? $name, $role, $caps, $id, (string)$login['secret'], true);
            }
            Audit::log($c->tid(), $c->uid(), 'staff.onboard', 'worker', $id, ['code' => $code, 'staff_type' => $profile['staff_type'] ?? null, 'phone_type' => $phoneType, 'rate_paise' => $rate,
                'rate_from' => $rate ? $rateFrom : null, 'login_role' => $role, 'capabilities' => $caps, 'user_id' => $userId], $c->ip);
            return ['worker' => self::pubWorker(Repo::must('workers', $c->tid(), $id)), 'user' => $userId ? self::pubUser(Repo::must('users', $c->tid(), $userId)) : null,
                'rate_paise' => $rate, 'rate_from' => $rate ? $rateFrom : null];
        });
    }

    /** Next free employee code LB-NNN for the firm (MAX-based, so deletions/imports never cause a collision). */
    public static function nextCode(string $tid): string
    {
        $max = 100;
        foreach (Db::get()->all("SELECT code FROM workers WHERE tenant_id = ? AND code LIKE 'LB-%'", [$tid]) as $r) {
            if (preg_match('/^LB-(\d+)$/', $r['code'], $m)) $max = max($max, (int)$m[1]);
        }
        return 'LB-' . str_pad((string)($max + 1), 3, '0', STR_PAD_LEFT);
    }

    /** Validated profile columns from a request. $create: missing fields allowed (defaults); update: only given keys. */
    private static function profileFields(array $b, bool $create): array
    {
        $o = [];
        if (array_key_exists('name_en', $b)) $o['name_en'] = V::str($b, 'name_en', 120, false);
        if (array_key_exists('display_name', $b)) $o['display_name'] = V::str($b, 'display_name', 120, false);
        if (array_key_exists('staff_type', $b)) $o['staff_type'] = V::enum($b, 'staff_type', self::STAFF_TYPES, false);
        if (array_key_exists('skills', $b)) {
            if (!is_array($b['skills'])) V::invalid('skills');
            $sk = [];
            foreach ($b['skills'] as $s) { $s = trim((string)$s); if ($s === '' ) continue; if (mb_strlen($s) > 40 || count($sk) >= 20) V::invalid('skills'); $sk[] = $s; }
            $o['skills_json'] = $sk ? Util::json(array_values(array_unique($sk))) : null;
        }
        if (array_key_exists('joined_on', $b)) $o['joined_on'] = V::date($b, 'joined_on', false);
        if (array_key_exists('notes', $b)) $o['notes'] = V::str($b, 'notes', 500, false);
        if (array_key_exists('shift_preference', $b)) $o['shift_preference'] = V::enum($b, 'shift_preference', ['DAY', 'NIGHT', 'ANY'], false);
        if (array_key_exists('pickup_available', $b)) $o['pickup_available'] = !empty($b['pickup_available']) ? 1 : 0;
        if (array_key_exists('category', $b)) $o['category'] = V::enum($b, 'category', ['PERMANENT', 'TEMPORARY', 'ONE_DAY'], false) ?? 'PERMANENT';
        if (!$create && array_key_exists('name_hi', $b)) $o['name_hi'] = V::str($b, 'name_hi', 120);
        if (!$create && array_key_exists('phone_type', $b)) $o['phone_type'] = V::enum($b, 'phone_type', ['SMARTPHONE', 'FEATURE', 'NONE']);
        return $o;
    }

    // ---------------------------------------------------------------- bulk import (CSV parsed in the browser → rows)
    public const IMPORT_MAX = 500;
    /**
     * Validate import rows WITHOUT writing. Each row: OK / DUPLICATE (same phone or name already in this firm, or repeated in
     * the file) / ERROR (with messages). Profiles only: logins are enabled per person afterwards (no bulk PIN handling).
     */
    public static function importPreview(Ctx $c, array $b): array
    {
        Perm::requireAdmin($c);
        $rows = $b['rows'] ?? null;
        if (!is_array($rows) || !$rows) V::missing('rows');
        if (count($rows) > self::IMPORT_MAX) throw HttpError::bad('too_many_rows', 'एक बार में ज़्यादा से ज़्यादा ' . self::IMPORT_MAX . ' लोग।', 'At most ' . self::IMPORT_MAX . ' rows per import');
        $db = Db::get();
        $existingPhones = array_flip(array_filter(array_column($db->all('SELECT phone FROM workers WHERE tenant_id = ? AND phone IS NOT NULL', [$c->tid()]), 'phone')));
        $existingNames = array_flip(array_map('mb_strtolower', array_column($db->all('SELECT name_hi FROM workers WHERE tenant_id = ?', [$c->tid()]), 'name_hi')));
        $seenPhones = []; $seenNames = []; $out = [];
        foreach (array_values($rows) as $i => $r) {
            $n = $i + 1; $errors = []; $dup = []; $clean = null;
            try {
                if (!is_array($r)) throw HttpError::bad('invalid_row', 'गलत पंक्ति', 'Invalid row');
                $name = trim((string)($r['name_hi'] ?? ''));
                if ($name === '') $errors[] = 'name_hi'; elseif (mb_strlen($name) > 120) $errors[] = 'name_hi too long';
                $nameEn = trim((string)($r['name_en'] ?? ''));
                if (mb_strlen($nameEn) > 120) $errors[] = 'name_en too long';
                $phone = null;
                if (trim((string)($r['phone'] ?? '')) !== '') { try { $phone = AuthService::normalizePhone((string)$r['phone']); } catch (HttpError) { $errors[] = 'phone'; } }
                $pt = strtoupper(trim((string)($r['phone_type'] ?? ''))) ?: ($phone ? 'SMARTPHONE' : 'NONE');
                if (!in_array($pt, ['SMARTPHONE', 'FEATURE', 'NONE'], true)) $errors[] = 'phone_type';
                if ($pt !== 'NONE' && !$phone) $errors[] = 'phone required for phone_type ' . $pt;
                $type = strtoupper(trim((string)($r['staff_type'] ?? ''))) ?: null;
                if ($type !== null && !in_array($type, self::STAFF_TYPES, true)) $errors[] = 'staff_type';
                $rate = null;
                if (trim((string)($r['rate'] ?? '')) !== '') { $rv = str_replace(',', '', (string)$r['rate']); if (!is_numeric($rv) || (float)$rv <= 0 || (float)$rv > 100000) $errors[] = 'rate'; else $rate = (int)round((float)$rv * 100); }
                foreach (['rate_from', 'joined_on'] as $dk) {
                    $dv = trim((string)($r[$dk] ?? ''));
                    if ($dv !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dv) || !checkdate((int)substr($dv, 5, 2), (int)substr($dv, 8, 2), (int)substr($dv, 0, 4)))) {
                        $errors[] = $dk . ' (valid YYYY-MM-DD)';
                    }
                }
                $skills = array_values(array_filter(array_map('trim', preg_split('/[;,]/', (string)($r['skills'] ?? '')) ?: [])));
                if ($phone && isset($existingPhones[$phone])) $dup[] = 'PHONE_IN_FIRM';
                if ($phone && isset($seenPhones[$phone])) $dup[] = 'PHONE_REPEATED_IN_FILE_ROW_' . $seenPhones[$phone];
                $nameKey = mb_strtolower($name);
                if ($name !== '' && isset($existingNames[$nameKey])) $dup[] = 'SAME_NAME_IN_FIRM';
                if ($name !== '' && isset($seenNames[$nameKey])) $dup[] = 'SAME_NAME_REPEATED_IN_FILE_ROW_' . $seenNames[$nameKey];
                if ($phone) $seenPhones[$phone] ??= $n;
                if ($name !== '') $seenNames[$nameKey] ??= $n;
                $clean = ['name_hi' => $name, 'name_en' => $nameEn ?: null, 'phone' => $phone, 'phone_type' => $pt, 'staff_type' => $type, 'skills' => $skills,
                    'rate_paise' => $rate, 'rate_from' => trim((string)($r['rate_from'] ?? '')) ?: null, 'joined_on' => trim((string)($r['joined_on'] ?? '')) ?: null, 'notes' => mb_substr(trim((string)($r['notes'] ?? '')), 0, 500) ?: null];
            } catch (HttpError $e) { $errors[] = $e->errorCode; }
            $out[] = ['row' => $n, 'status' => $errors ? 'ERROR' : ($dup ? 'DUPLICATE' : 'OK'), 'errors' => $errors, 'duplicate' => $dup, 'data' => $clean];
        }
        $cnt = fn($st) => count(array_filter($out, fn($x) => $x['status'] === $st));
        return ['rows' => $out, 'ok' => $cnt('OK'), 'duplicates' => $cnt('DUPLICATE'), 'errors' => $cnt('ERROR')];
    }

    /** Create OK rows (+ duplicates the Admin explicitly ticked) in ONE transaction; ERROR rows are never imported. */
    public static function importCommit(Ctx $c, array $b): array
    {
        $pre = self::importPreview($c, $b);
        $allow = array_flip(array_map('intval', is_array($b['allow_duplicate_rows'] ?? null) ? $b['allow_duplicate_rows'] : []));
        $take = array_values(array_filter($pre['rows'], fn($r) => $r['status'] === 'OK' || ($r['status'] === 'DUPLICATE' && isset($allow[$r['row']]) && !array_filter($r['duplicate'], fn($d) => str_starts_with($d, 'PHONE_REPEATED')))));
        if (!$take) throw HttpError::bad('nothing_to_import', 'इम्पोर्ट के लिए कोई सही पंक्ति नहीं।', 'No valid rows to import');
        return Db::get()->tx(function (Db $db) use ($c, $take, $pre) {
            $created = [];
            foreach ($take as $r) {
                $d = $r['data']; $id = Util::uuid(); $code = self::nextCode($c->tid());
                $db->insert('workers', ['id' => $id, 'tenant_id' => $c->tid(), 'code' => $code, 'name_hi' => $d['name_hi'], 'name_en' => $d['name_en'], 'phone' => $d['phone'], 'phone_type' => $d['phone_type'],
                    'category' => 'PERMANENT', 'photo_media_id' => null, 'status' => 'ACTIVE', 'created_by' => $c->uid(), 'created_at' => Clock::nowSql(), 'staff_type' => $d['staff_type'],
                    'skills_json' => $d['skills'] ? Util::json($d['skills']) : null, 'display_name' => null, 'joined_on' => $d['joined_on'] ?? Clock::localDate($c->tz()), 'notes' => $d['notes'],
                    'shift_preference' => null, 'pickup_available' => 0, 'updated_at' => Clock::nowSql(), 'deactivated_at' => null]);
                if ($d['rate_paise']) $db->insert('worker_rates', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'worker_id' => $id, 'rate_paise' => $d['rate_paise'], 'effective_from' => $d['rate_from'] ?? Clock::localDate($c->tz()), 'created_by' => $c->uid(), 'created_at' => Clock::nowSql()]);
                $created[] = ['row' => $r['row'], 'worker_id' => $id, 'code' => $code];
            }
            Audit::log($c->tid(), $c->uid(), 'staff.import', 'worker', null, ['created' => count($created), 'rows' => count($pre['rows']), 'error_rows' => $pre['errors'], 'duplicate_rows' => $pre['duplicates']], $c->ip);
            return ['created' => $created, 'skipped' => count($pre['rows']) - count($created)];
        });
    }

    // ---------------------------------------------------------------- list + profile
    /** Everyone of the firm: employee profiles (with their optional login) + logins that have no profile (older staff). */
    public static function list(Ctx $c, array $q): array
    {
        Perm::requireStaff($c);
        $db = Db::get();
        $status = in_array($q['status'] ?? 'ACTIVE', ['ACTIVE', 'INACTIVE', 'ALL'], true) ? ($q['status'] ?? 'ACTIVE') : 'ACTIVE';
        $sql = 'SELECT w.*, u.id AS user_id, u.role AS user_role, u.status AS user_status, u.capabilities_json, u.locked_until, u.must_change_secret,
                (SELECT COUNT(*) FROM device_bindings d WHERE d.user_id = u.id AND d.status = \'PENDING\') AS device_pending
                FROM workers w LEFT JOIN users u ON u.tenant_id = w.tenant_id AND u.worker_id = w.id WHERE w.tenant_id = ?';
        $p = [$c->tid()];
        if ($status !== 'ALL') { $sql .= ' AND w.status = ?'; $p[] = $status; }
        $rows = $db->all($sql . ' ORDER BY w.name_hi LIMIT 2000', $p);
        $canPay = $c->isAdmin() || Perm::has($c, 'payroll.view');
        $bal = $canPay ? Payroll::balancesFor($c->tid(), array_column($rows, 'id')) : [];
        // Today board (3 grouped queries, not per person): on duty / attendance status / assigned but not reported
        $today = Clock::localDate($c->tz());
        $onDuty = array_flip(array_column($db->all("SELECT DISTINCT worker_id FROM duty_sessions WHERE tenant_id = ? AND status = 'ACTIVE' AND worker_id IS NOT NULL", [$c->tid()]), 'worker_id'));
        $attToday = [];
        foreach ($db->all('SELECT a.worker_id, a.status FROM attendance a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND s.business_date = ?', [$c->tid(), $today]) as $a) {
            $attToday[$a['worker_id']] = ($attToday[$a['worker_id']] ?? null) === 'APPROVED' ? 'APPROVED' : $a['status'];
        }
        $assigned = array_flip(array_column($db->all('SELECT DISTINCT a.worker_id FROM assignments a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND s.business_date = ?', [$c->tid(), $today]), 'worker_id'));
        $out = [];
        foreach ($rows as $r) {
            $item = self::pubWorker($r) + ['login' => $r['user_id'] ? ['user_id' => $r['user_id'], 'role' => $r['user_role'], 'status' => $r['user_status'], 'template' => self::templateOf($r['user_role'], $r['capabilities_json']),
                'locked' => $r['locked_until'] !== null && Clock::parse($r['locked_until']) > Clock::now(), 'must_change' => (int)$r['must_change_secret'] === 1, 'device_pending' => (int)$r['device_pending'] > 0] : null];
            $item['today'] = isset($onDuty[$r['id']]) ? 'ON_DUTY' : (isset($attToday[$r['id']]) ? ($attToday[$r['id']] === 'APPROVED' ? 'PRESENT' : 'PENDING') : (isset($assigned[$r['id']]) ? 'NOT_REPORTED' : null));
            if (!$c->isAdmin()) unset($item['phone']); // managers: names/codes only (privacy)
            if ($canPay) $item['balance'] = $bal[$r['id']] ?? null;
            $out[] = $item;
        }
        $loginOnly = [];
        if ($c->isAdmin()) {
            $us = $db->all("SELECT * FROM users WHERE tenant_id = ? AND worker_id IS NULL" . ($status === 'ALL' ? '' : ($status === 'ACTIVE' ? " AND status = 'ACTIVE'" : " AND status <> 'ACTIVE'")) . ' ORDER BY role, name', [$c->tid()]);
            foreach ($us as $u) $loginOnly[] = self::pubUser($u);
        }
        $count = fn(callable $f) => count(array_filter($out, $f));
        $summary = ['on_duty' => $count(fn($x) => $x['today'] === 'ON_DUTY'), 'present' => $count(fn($x) => $x['today'] === 'PRESENT'), 'pending' => $count(fn($x) => $x['today'] === 'PENDING'),
            'not_reported' => $count(fn($x) => $x['today'] === 'NOT_REPORTED'), 'no_phone' => $count(fn($x) => $x['phone_type'] === 'NONE'), 'device_pending' => $count(fn($x) => !empty($x['login']['device_pending']))];
        return ['today' => $today, 'summary' => $summary, 'staff' => $out, 'logins_without_profile' => $loginOnly, 'staff_types' => self::STAFF_TYPES, 'templates' => array_keys(Perm::TEMPLATES)];
    }

    public static function profile(Ctx $c, string $workerId): array
    {
        Perm::requireAdmin($c);
        $db = Db::get();
        $w = Repo::must('workers', $c->tid(), $workerId);
        $u = $db->one('SELECT * FROM users WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $workerId]);
        $att = $db->all('SELECT a.id, a.status, a.source, a.created_at, s.business_date, s.kind FROM attendance a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.worker_id = ? ORDER BY s.starts_at DESC LIMIT 60', [$c->tid(), $workerId]);
        $jobs = $db->all('SELECT s.business_date, s.kind, es.code, v.name_hi FROM assignments a JOIN shift_instances s ON s.id = a.shift_instance_id JOIN event_sites es ON es.id = a.event_site_id JOIN venues v ON v.id = es.venue_id
            WHERE a.tenant_id = ? AND a.worker_id = ? ORDER BY s.starts_at DESC LIMIT 60', [$c->tid(), $workerId]);
        $rates = $db->all('SELECT rate_paise, effective_from, created_at FROM worker_rates WHERE tenant_id = ? AND worker_id = ? ORDER BY effective_from DESC, created_at DESC', [$c->tid(), $workerId]);
        $adv = $db->all('SELECT * FROM advance_requests WHERE tenant_id = ? AND worker_id = ? ORDER BY created_at DESC LIMIT 50', [$c->tid(), $workerId]);
        $devices = $u ? $db->all('SELECT id, device_label, platform, status, requested_at, decided_at FROM device_bindings WHERE tenant_id = ? AND user_id = ? ORDER BY requested_at DESC LIMIT 20', [$c->tid(), $u['id']]) : [];
        $audit = $db->all('SELECT action, actor_user_id, detail_json, created_at FROM audit_log WHERE tenant_id = ? AND ((entity_type = ? AND entity_id = ?) OR (entity_type = ? AND entity_id = ?)) ORDER BY id DESC LIMIT 100',
            [$c->tid(), 'worker', $workerId, 'user', $u['id'] ?? '-']);
        $names = $db->all('SELECT id, name FROM users WHERE tenant_id = ?', [$c->tid()]);
        $byId = array_column($names, 'name', 'id');
        return ['worker' => self::pubWorker($w), 'user' => $u ? self::pubUser($u) : null, 'rates' => $rates, 'current_rate_paise' => $rates[0]['rate_paise'] ?? null,
            'balance' => Payroll::balance($c->tid(), $workerId), 'attendance' => $att, 'jobs' => $jobs, 'advances' => array_map([Payroll::class, 'publicAdvance'], $adv), 'devices' => $devices,
            'audit' => array_map(fn($a) => ['action' => $a['action'], 'by' => $byId[$a['actor_user_id']] ?? ($a['actor_user_id'] ? '—' : 'system'), 'at' => $a['created_at'], 'detail' => Util::dejson($a['detail_json'], new \stdClass())], $audit)];
    }

    // ---------------------------------------------------------------- lifecycle
    /** Edit profile fields (Admin). Every change is audited with old → new values. Phone changes go through the login. */
    public static function update(Ctx $c, string $workerId, array $b): array
    {
        Perm::requireAdmin($c);
        $w = Repo::must('workers', $c->tid(), $workerId);
        $set = self::profileFields($b, false);
        $phone = null;
        if (array_key_exists('phone', $b)) {
            $phone = trim((string)$b['phone']) === '' ? null : AuthService::normalizePhone((string)$b['phone']);
            if (Db::get()->val('SELECT 1 FROM users WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $workerId])) throw HttpError::bad('phone_has_login', 'लॉगिन वाले कर्मचारी का नंबर बदलने के लिए पहले लॉगिन बंद करें।', 'Phone of an account with a login cannot be edited here');
            $set['phone'] = $phone;
        }
        if (!$set) return ['worker' => self::pubWorker($w), 'changed' => []];
        $reason = V::str($b, 'reason', 255, false);
        $changes = [];
        foreach ($set as $k => $v) if ((string)($w[$k] ?? '') !== (string)($v ?? '')) $changes[$k] = ['old' => $w[$k] ?? null, 'new' => $v];
        if ($changes) {
            $cols = array_keys($set);
            Db::get()->exec('UPDATE workers SET ' . implode(', ', array_map(fn($k) => "$k = ?", $cols)) . ', updated_at = ? WHERE id = ? AND tenant_id = ?', [...array_values($set), Clock::nowSql(), $workerId, $c->tid()]);
            Audit::log($c->tid(), $c->uid(), 'staff.update', 'worker', $workerId, ['changes' => $changes, 'reason' => $reason], $c->ip);
        }
        return ['worker' => self::pubWorker(Repo::must('workers', $c->tid(), $workerId)), 'changed' => array_keys($changes)];
    }

    /** Deactivate (offboard) or rehire. Deactivation also suspends the login and ends its sessions; history is kept. */
    public static function setWorkerStatus(Ctx $c, string $workerId, array $b): array
    {
        Perm::requireAdmin($c);
        $w = Repo::must('workers', $c->tid(), $workerId);
        $status = V::enum($b, 'status', ['ACTIVE', 'INACTIVE']);
        $reason = V::str($b, 'reason', 255, false);
        $db = Db::get();
        return $db->tx(function (Db $db) use ($c, $w, $status, $reason, $workerId) {
            $u = $db->one('SELECT * FROM users WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $workerId]);
            if ($status === 'INACTIVE' && $u && $u['id'] === $c->uid()) throw HttpError::bad('self_deactivate', 'आप खुद को बंद नहीं कर सकते।', 'You cannot deactivate yourself');
            if ($status === 'INACTIVE' && $u && $u['role'] === 'ADMIN') self::assertNotLastAdmin($c, $u['id']);
            $db->exec('UPDATE workers SET status = ?, deactivated_at = ?, updated_at = ? WHERE id = ? AND tenant_id = ?', [$status, $status === 'INACTIVE' ? Clock::nowSql() : null, Clock::nowSql(), $workerId, $c->tid()]);
            $revoked = 0;
            if ($status === 'INACTIVE' && $u) $revoked = self::suspendUser($c, $u['id']);
            Audit::log($c->tid(), $c->uid(), $status === 'INACTIVE' ? 'staff.deactivate' : 'staff.rehire', 'worker', $workerId, ['old' => $w['status'], 'new' => $status, 'reason' => $reason, 'login_suspended' => $status === 'INACTIVE' && $u, 'sessions_revoked' => $revoked], $c->ip);
            return ['worker' => self::pubWorker(Repo::must('workers', $c->tid(), $workerId)), 'login' => $u ? self::pubUser(Repo::must('users', $c->tid(), $u['id'])) : null];
        });
    }

    /** Suspend / re-activate a login (any role). Suspension ends every session; the password/PIN hash is kept. */
    public static function setUserStatus(Ctx $c, string $userId, array $b): array
    {
        Perm::requireAdmin($c);
        $u = Repo::must('users', $c->tid(), $userId);
        $status = V::enum($b, 'status', ['ACTIVE', 'SUSPENDED']);
        $reason = V::str($b, 'reason', 255, false);
        if ($status === 'SUSPENDED') {
            if ($userId === $c->uid()) throw HttpError::bad('self_suspend', 'आप अपना खुद का लॉगिन बंद नहीं कर सकते।', 'You cannot suspend your own login');
            if ($u['role'] === 'ADMIN') self::assertNotLastAdmin($c, $userId);
        } elseif ($u['worker_id'] && Db::get()->val("SELECT status FROM workers WHERE id = ?", [$u['worker_id']]) !== 'ACTIVE') {
            throw HttpError::bad('worker_inactive', 'पहले कर्मचारी को फिर से चालू (rehire) करें।', 'Rehire the employee first');
        }
        return Db::get()->tx(function (Db $db) use ($c, $u, $status, $reason, $userId) {
            $revoked = $status === 'SUSPENDED' ? self::suspendUser($c, $userId) : 0;
            if ($status === 'ACTIVE') $db->exec("UPDATE users SET status = 'ACTIVE', failed_logins = 0, locked_until = NULL WHERE id = ? AND tenant_id = ?", [$userId, $c->tid()]);
            Audit::log($c->tid(), $c->uid(), $status === 'ACTIVE' ? 'login.activate' : 'login.suspend', 'user', $userId, ['old' => $u['status'], 'new' => $status, 'reason' => $reason, 'sessions_revoked' => $revoked], $c->ip);
            return ['user' => self::pubUser(Repo::must('users', $c->tid(), $userId))];
        });
    }

    /** Admin revokes the registered phone (lost/stolen/replaced): its sessions end; the next login binds the new phone. */
    public static function revokeDevice(Ctx $c, string $userId, array $b): array
    {
        Perm::requireAdmin($c);
        Repo::must('users', $c->tid(), $userId);
        $reason = V::str($b, 'reason', 255, false);
        return Db::get()->tx(function (Db $db) use ($c, $userId, $reason) {
            $act = $db->one("SELECT id FROM device_bindings WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE' FOR UPDATE", [$c->tid(), $userId]);
            if (!$act) throw HttpError::notFound('active_device');
            $db->exec("UPDATE device_bindings SET status = 'REVOKED', active_flag = NULL, decided_by = ?, decided_at = ?, reason = ? WHERE id = ?", [$c->uid(), Clock::nowSql(), $reason ?? 'admin_revoke', $act['id']]);
            $n = $db->exec('UPDATE sessions SET revoked_at = ? WHERE device_binding_id = ? AND revoked_at IS NULL', [Clock::nowSql(), $act['id']]);
            $db->exec("UPDATE duty_sessions SET status = 'ENDED', active_flag = NULL, ended_at = ?, end_reason = 'DEVICE_REVOKED' WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE'", [Clock::nowSql(), $c->tid(), $userId]);
            Audit::log($c->tid(), $c->uid(), 'device.revoke', 'user', $userId, ['binding_id' => $act['id'], 'sessions_revoked' => $n, 'reason' => $reason], $c->ip);
            return ['revoked_binding_id' => $act['id'], 'sessions_revoked' => $n];
        });
    }

    private static function suspendUser(Ctx $c, string $userId): int
    {
        $db = Db::get();
        $db->exec("UPDATE users SET status = 'SUSPENDED' WHERE id = ? AND tenant_id = ?", [$userId, $c->tid()]);
        // end through Duty::end so the open attendance is checked out too (v0.7.5: it stayed open before)
        foreach ($db->all("SELECT * FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE'", [$c->tid(), $userId]) as $d) Duty::end($c->tid(), $d, 'ENDED', 'LOGIN_SUSPENDED');
        return $db->exec('UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', [Clock::nowSql(), $userId]);
    }

    private static function assertNotLastAdmin(Ctx $c, string $userId): void
    {
        $n = (int)Db::get()->val("SELECT COUNT(*) FROM users WHERE tenant_id = ? AND role = 'ADMIN' AND status = 'ACTIVE' AND id <> ?", [$c->tid(), $userId]);
        if ($n === 0) throw HttpError::bad('last_admin', 'फर्म का आखिरी एडमिन बंद नहीं हो सकता।', 'The last active Admin cannot be suspended');
    }

    // ---------------------------------------------------------------- public shapes
    public static function pubWorker(array $w): array
    {
        return Workers::pub($w) + ['phone' => $w['phone'] ?? null, 'staff_type' => $w['staff_type'] ?? null, 'skills' => Util::dejson($w['skills_json'] ?? null, []), 'display_name' => $w['display_name'] ?? null,
            'joined_on' => $w['joined_on'] ?? null, 'notes' => $w['notes'] ?? null, 'shift_preference' => $w['shift_preference'] ?? null, 'pickup_available' => (int)($w['pickup_available'] ?? 0) === 1,
            'deactivated_at' => $w['deactivated_at'] ?? null];
    }

    public static function pubUser(array $u): array
    {
        return ['user_id' => $u['id'], 'name' => $u['name'], 'phone' => $u['phone'], 'role' => $u['role'], 'status' => $u['status'], 'worker_id' => $u['worker_id'],
            'template' => self::templateOf($u['role'], $u['capabilities_json']), 'capabilities' => Util::dejson($u['capabilities_json'], []),
            'locked' => $u['locked_until'] !== null && Clock::parse($u['locked_until']) > Clock::now(), 'must_change' => (int)($u['must_change_secret'] ?? 0) === 1, 'has_secret' => !empty($u['secret_hash'])];
    }

    private static function templateOf(?string $role, ?string $capsJson): ?string
    {
        if ($role !== 'MANAGER') return null;
        $caps = Util::dejson($capsJson, []); sort($caps);
        foreach (Perm::TEMPLATES as $k => $t) { $tt = $t; sort($tt); if ($tt === $caps) return $k; }
        return 'custom';
    }
}
