<?php
declare(strict_types=1);
namespace Lighthouse;

use Lighthouse\Auth\{AuthService, Perm};
use Lighthouse\Core\{Config, Ctx, Db, HttpError, Idempotency, Request, Response, Router, Util, V};
use Lighthouse\Modules\{AdminOverview, Attendance, Duty, Expenses, Finance, Food, Masters, Me, Media, Payroll, Platform, Stock, Suggestions, Transport, Workers, Staff, MobileUpdates, Labour};
use Lighthouse\Modules\Voice\{AiGateway, VoiceService};

final class App
{
    private static ?Router $router = null;

    public static function router(): Router
    {
        if (self::$router) return self::$router;
        $r = new Router();
        $auth = fn(callable $h) => function (Request $q, array $p) use ($h) { return $h(AuthService::guard($q), $q, $p); };
        $idem = fn(string $scope, callable $h) => function (Request $q, array $p) use ($scope, $h) {
            $c = AuthService::guard($q);
            return Idempotency::run($c->tid(), $scope, $q->idempotencyKey(), $q->body + $p, fn() => $h($c, $q, $p, $q->idempotencyKey()));
        };
        $plat = fn(callable $h) => function (Request $q, array $p) use ($h) { return $h(Platform::guard($q), $q, $p); };

        $r->get('/health', fn() => ['status' => 'ok', 'db' => (bool)Db::get()->val('SELECT 1'), 'time' => gmdate('c'), 'api' => 'v1', 'upgrade_pending' => !\Lighthouse\Core\SchemaState::satisfies(self::SCHEMA_REQUIRED)]);
        // auth
        $r->post('/auth/login', fn(Request $q) => AuthService::login($q));
        $r->post('/auth/secret/change', $auth(fn(Ctx $c, Request $q) => AuthService::changeOwnSecret($c, $q->body)));
        $r->get('/users', $auth(function (Ctx $c) {
            Perm::requireAdmin($c);
            return ['users' => Db::get()->all("SELECT u.id, u.name, u.phone, u.role, u.status, u.must_change_secret, u.locked_until, u.worker_id, (u.secret_hash IS NOT NULL) AS has_secret, w.code AS worker_code
                FROM users u LEFT JOIN workers w ON w.id = u.worker_id WHERE u.tenant_id = ? ORDER BY u.role, u.name", [$c->tid()])];
        }));
        $r->post('/users/{id}/secret', $auth(fn(Ctx $c, Request $q, array $p) => AuthService::setSecret($c, $p['id'], $q->body)));
        $r->post('/auth/logout', $auth(fn(Ctx $c) => AuthService::logout($c)));
        $r->get('/me', $auth(fn(Ctx $c) => ['user' => AuthService::publicUser($c->user, $c->tenant), 'read_only' => $c->readOnly]));
        // self-service (labour)
        $r->get('/me/dashboard', $auth(fn(Ctx $c) => Me::dashboard($c)));
        $r->get('/me/calendar', $auth(fn(Ctx $c, Request $q) => Me::calendar($c, $q->query)));
        $r->get('/me/jobs', $auth(fn(Ctx $c, Request $q) => Me::jobs($c, $q->query['from'] ?? null, $q->query['to'] ?? null)));
        $r->get('/me/attendance', $auth(fn(Ctx $c) => Me::attendance($c)));
        $r->get('/me/ledger', $auth(fn(Ctx $c) => Me::ledger($c)));
        $r->get('/me/advances', $auth(fn(Ctx $c) => Me::advances($c)));
        $r->post('/me/advances', $auth(fn(Ctx $c, Request $q) => Payroll::requestAdvance($c, $q->body, 'TAP')));
        $r->get('/me/media', $auth(fn(Ctx $c) => Me::media($c)));
        $r->get('/me/notifications', $auth(fn(Ctx $c) => Me::notifications($c)));
        $r->post('/me/lang', $auth(fn(Ctx $c, Request $q) => Me::setLang($c, $q->body)));
        $r->post('/me/notifications/{id}/read', $auth(fn(Ctx $c, Request $q, array $p) => Me::markRead($c, $p['id'])));
        $r->post('/me/notifications/read-all', $auth(fn(Ctx $c) => Me::markRead($c, null)));
        // v0.7.5 Labour 360 — own tiffin, correction requests, work updates (worker id from the session only)
        $r->get('/me/meals', $auth(fn(Ctx $c, Request $q) => Labour::myMeals($c, $q->query)));
        $r->post('/me/meals', $auth(fn(Ctx $c, Request $q) => Labour::mySubmitMeal($c, $q->body)));
        $r->get('/me/disputes', $auth(fn(Ctx $c) => Labour::myDisputes($c)));
        $r->post('/me/disputes', $auth(fn(Ctx $c, Request $q) => Labour::mySubmitDispute($c, $q->body)));
        $r->post('/me/disputes/{id}/reply', $auth(fn(Ctx $c, Request $q, array $p) => Labour::myReplyDispute($c, $p['id'], $q->body)));
        $r->get('/me/work-updates', $auth(fn(Ctx $c) => Labour::myWork($c)));
        $r->post('/me/work-updates', $auth(fn(Ctx $c, Request $q) => Labour::mySubmitWork($c, $q->body)));
        // v0.7.5 Labour 360 — Admin / scoped manager
        $r->get('/labour/overview', $auth(fn(Ctx $c, Request $q) => Labour::overview($c, $q->query)));
        $r->get('/labour/attendance-review', $auth(fn(Ctx $c, Request $q) => Labour::attendanceReview($c, $q->query)));
        $r->get('/labour/meals', $auth(fn(Ctx $c, Request $q) => Labour::meals($c, $q->query)));
        $r->post('/labour/meals/assisted', $auth(fn(Ctx $c, Request $q) => Labour::assistedMeal($c, $q->body)));
        $r->post('/labour/meals/{id}/verify', $auth(fn(Ctx $c, Request $q, array $p) => Labour::verifyMeal($c, $p['id'], $q->body)));
        $r->get('/labour/disputes', $auth(fn(Ctx $c, Request $q) => Labour::disputes($c, $q->query)));
        $r->post('/labour/disputes/{id}/decide', $auth(fn(Ctx $c, Request $q, array $p) => Labour::decideDispute($c, $p['id'], $q->body)));
        $r->get('/labour/work-updates', $auth(fn(Ctx $c, Request $q) => Labour::workUpdates($c, $q->query)));
        $r->post('/labour/work-updates/{id}/decide', $auth(fn(Ctx $c, Request $q, array $p) => Labour::decideWork($c, $p['id'], $q->body)));
        $r->get('/admin/labour-settings', $auth(fn(Ctx $c) => Labour::settingsView($c)));
        $r->post('/admin/labour-settings', $auth(fn(Ctx $c, Request $q) => Labour::saveSettings($c, $q->body)));
        // duty + GPS
        $r->get('/duty/state', $auth(fn(Ctx $c) => Duty::state($c)));
        $r->post('/duty/start', $auth(fn(Ctx $c, Request $q) => Duty::start($c, $q->body)));
        $r->post('/duty/confirm-site', $auth(fn(Ctx $c, Request $q) => Duty::confirmSite($c, $q->body)));
        $r->post('/duty/change-site', $auth(fn(Ctx $c, Request $q) => Duty::changeSite($c, $q->body)));
        $r->post('/duty/stop', $auth(fn(Ctx $c) => Duty::stop($c)));
        $r->post('/duty/locations', $auth(fn(Ctx $c, Request $q) => Duty::ingest($c, $q->body)));
        $r->get('/duty/map', $auth(fn(Ctx $c) => Duty::map($c)));
        $r->post('/duty/{id}/end', $auth(fn(Ctx $c, Request $q, array $p) => Duty::adminEnd($c, $p['id'], $q->body)));
        // attendance
        $r->post('/attendance/assisted', $auth(fn(Ctx $c, Request $q) => Attendance::assisted($c, $q->body)));
        $r->get('/attendance/pending', $auth(fn(Ctx $c) => Attendance::pending($c)));
        $r->post('/attendance/{id}/decide', $auth(fn(Ctx $c, Request $q, array $p) => Attendance::decide($c, $p['id'], $q->body)));
        // voice + approvals
        $r->post('/voice/reports', $auth(fn(Ctx $c, Request $q) => VoiceService::submit($c, $q->body)));
        $r->post('/voice/confirm', $auth(fn(Ctx $c, Request $q) => VoiceService::confirm($c, $q->body)));
        $r->post('/voice/audio', $auth(function (Ctx $c, Request $q) {
            $f = $q->files['audio'] ?? null;
            if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > 4 * 1024 * 1024) throw HttpError::bad('audio_upload', 'आवाज़ अपलोड नहीं हुई।', 'Audio upload failed (max 4 MB)');
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            if (!str_starts_with((string)$mime, 'audio/') && $mime !== 'video/mp4' && $mime !== 'application/ogg') throw HttpError::bad('audio_type', 'यह आवाज़ फ़ाइल नहीं है।', 'Not audio');
            $text = AiGateway::transcribe($c->tid(), $f['tmp_name'], (string)$mime);
            @unlink($f['tmp_name']); // raw audio is not retained by default
            if ($text === null) return ['transcribed' => false, 'speak_hi' => 'आवाज़ समझ नहीं आई। फिर से बोलें या बटन दबाएँ।', 'fallback' => 'DEVICE_ASR_OR_TAP'];
            return ['transcribed' => true] + VoiceService::submit($c, ['transcript' => $text, 'asr_provider' => AiGateway::status(new Ctx($c->tenant, ['role' => 'ADMIN'] + $c->user, [], $c->sessionId, null, $c->ip))['provider']] + $q->body);
        }));
        $r->get('/approvals', $auth(fn(Ctx $c, Request $q) => Suggestions::inbox($c, $q->query)));
        $r->get('/approvals/{id}', $auth(function (Ctx $c, Request $q, array $p) { Perm::requireStaff($c); $g = \Lighthouse\Core\Repo::must('suggestion_groups', $c->tid(), $p['id']); Perm::requireSite($c, $g['event_site_id']); return Suggestions::summary($g['id'], true); }));
        $r->post('/approvals/{id}/decide', $idem('approval', fn(Ctx $c, Request $q, array $p, string $k) => Suggestions::decide($c, $p['id'], $q->body, $k)));
        // masters + scheduling
        $r->post('/venues', $auth(fn(Ctx $c, Request $q) => Masters::createVenue($c, $q->body)));
        $r->post('/parties', $auth(fn(Ctx $c, Request $q) => Masters::createParty($c, $q->body)));
        $r->post('/items', $auth(fn(Ctx $c, Request $q) => Masters::createItem($c, $q->body)));
        $r->post('/vehicles', $auth(fn(Ctx $c, Request $q) => Masters::createVehicle($c, $q->body)));
        $r->post('/events', $auth(fn(Ctx $c, Request $q) => Masters::createEvent($c, $q->body)));
        $r->post('/sites', $auth(fn(Ctx $c, Request $q) => Masters::createSite($c, $q->body)));
        $r->post('/sites/{id}/status', $auth(fn(Ctx $c, Request $q, array $p) => Masters::setSiteStatus($c, $p['id'], $q->body)));
        $r->get('/sites/{id}/close-check', $auth(function (Ctx $c, Request $q, array $p) { Perm::requireStaff($c); Perm::requireSite($c, $p['id']); return Masters::closeChecklist($c, $p['id']); }));
        $r->post('/tasks', $auth(fn(Ctx $c, Request $q) => Masters::createTask($c, $q->body)));
        $r->post('/assignments', $auth(fn(Ctx $c, Request $q) => Masters::assign($c, $q->body)));
        $r->post('/manager-sites', $auth(fn(Ctx $c, Request $q) => Masters::grantManagerSite($c, $q->body)));
        $r->get('/calendar', $auth(fn(Ctx $c, Request $q) => Masters::calendar($c, $q->query)));
        $r->get('/lookups', $auth(function (Ctx $c) { Perm::requireStaff($c); $d = Db::get(); return ['venues' => $d->all('SELECT id, name_hi, name_en, lat, lng, radius_m FROM venues WHERE tenant_id = ?', [$c->tid()]), 'items' => $d->all('SELECT id, sku, name_hi, name_en, category, unit FROM items WHERE tenant_id = ?', [$c->tid()]), 'vehicles' => $d->all('SELECT id, reg_no, label FROM vehicles WHERE tenant_id = ?', [$c->tid()]), 'parties' => $d->all('SELECT id, kind, name FROM parties WHERE tenant_id = ?', [$c->tid()]), 'events' => $d->all('SELECT id, code, title, start_date, end_date FROM events WHERE tenant_id = ? ORDER BY start_date DESC LIMIT 200', [$c->tid()])]; }));
        // workers, staff, permissions, devices
        $r->get('/workers', $auth(fn(Ctx $c, Request $q) => Workers::list($c, $q->query)));
        $r->get('/workers/matches', $auth(fn(Ctx $c, Request $q) => Workers::matches($c, $q->query)));
        $r->post('/workers', $auth(fn(Ctx $c, Request $q) => Workers::create($c, $q->body)));
        $r->post('/workers/quick-one-day', $auth(fn(Ctx $c, Request $q) => Workers::quickOneDay($c, $q->body)));
        $r->post('/workers/{id}/rate', $auth(function (Ctx $c, Request $q, array $p) { Perm::requireAdmin($c); return Payroll::setRate($c, $p['id'], V::int($q->body, 'rate_paise', 100, 10_000_000), V::date($q->body, 'effective_from'), V::enum($q->body, 'shift_kind', ['DAY', 'NIGHT'], false), V::str($q->body, 'note', 255, false)); }));
        $r->get('/workers/{id}/rates', $auth(fn(Ctx $c, Request $q, array $p) => Payroll::rates($c, $p['id'], V::date($q->query, 'date', false)))); // authorize before validating input
        $r->post('/workers/{id}/category', $auth(fn(Ctx $c, Request $q, array $p) => Workers::setCategory($c, $p['id'], $q->body)));
        $r->post('/workers/{id}/link-login', $auth(fn(Ctx $c, Request $q, array $p) => Workers::linkLogin($c, $p['id'], $q->body)));
        $r->get('/workers/{id}/ledger', $auth(function (Ctx $c, Request $q, array $p) { if (!$c->isAdmin() && !Perm::has($c, 'payroll.view')) throw HttpError::forbidden('payroll_view'); \Lighthouse\Core\Repo::must('workers', $c->tid(), $p['id']); return ['balance' => Payroll::balance($c->tid(), $p['id']), 'days' => Payroll::earningStatuses($c->tid(), $p['id'])]; }));
        $r->post('/staff', $auth(fn(Ctx $c, Request $q) => Workers::createStaff($c, $q->body)));
        // Staff & Labour management (Admin; managers may list names only)
        $r->get('/staff', $auth(fn(Ctx $c, Request $q) => Staff::list($c, $q->query)));
        $r->post('/staff/onboard', function (Request $q) {
            $c = AuthService::guard($q);
            \Lighthouse\Auth\Perm::requireAdmin($c); // authorize before validating input
            $payload = $q->body; if (isset($payload['login']['secret'])) $payload['login']['secret'] = '***'; // never hash a PIN/password into the idempotency log
            return Idempotency::run($c->tid(), 'staff_onboard', $q->idempotencyKey(), $payload, fn() => Staff::onboard($c, $q->body));
        });
        $r->post('/staff/import/preview', $auth(fn(Ctx $c, Request $q) => Staff::importPreview($c, $q->body)));
        $r->post('/staff/import/commit', function (Request $q) {
            $c = AuthService::guard($q);
            \Lighthouse\Auth\Perm::requireAdmin($c);
            return Idempotency::run($c->tid(), 'staff_import', $q->idempotencyKey(), $q->body, fn() => Staff::importCommit($c, $q->body));
        });
        $r->get('/staff/workers/{id}', $auth(fn(Ctx $c, Request $q, array $p) => Staff::profile($c, $p['id'])));
        $r->post('/staff/workers/{id}/update', $auth(fn(Ctx $c, Request $q, array $p) => Staff::update($c, $p['id'], $q->body)));
        $r->post('/staff/workers/{id}/status', $auth(fn(Ctx $c, Request $q, array $p) => Staff::setWorkerStatus($c, $p['id'], $q->body)));
        $r->post('/users/{id}/status', $auth(fn(Ctx $c, Request $q, array $p) => Staff::setUserStatus($c, $p['id'], $q->body)));
        $r->post('/users/{id}/device/revoke', $auth(fn(Ctx $c, Request $q, array $p) => Staff::revokeDevice($c, $p['id'], $q->body)));
        // v0.7.4: "log out everywhere" — Admin for a user of this firm; anyone for their own other sessions
        $r->post('/users/{id}/sessions/revoke', $auth(fn(Ctx $c, Request $q, array $p) => AuthService::revokeUserSessions($c, $p['id'])));
        $r->post('/auth/logout-all', $auth(fn(Ctx $c) => AuthService::logoutOtherSessions($c)));
        $r->post('/users/{id}/capabilities', $auth(fn(Ctx $c, Request $q, array $p) => Workers::setCapabilities($c, $p['id'], $q->body)));
        $r->get('/admin/devices', $auth(fn(Ctx $c) => AuthService::pendingDevices($c)));
        $r->post('/admin/devices/{id}/decide', $auth(function (Ctx $c, Request $q, array $p) { Perm::requireAdmin($c); return AuthService::decideDevice($c, $p['id'], V::enum($q->body, 'decision', ['approve', 'reject']), V::str($q->body, 'reason', 255, false)); }));
        // payroll + advances
        $r->get('/advances', $auth(function (Ctx $c, Request $q) { Perm::requireAdmin($c); return ['advance_requests' => array_map([Payroll::class, 'publicAdvance'], Db::get()->all('SELECT * FROM advance_requests WHERE tenant_id = ? AND status = ? ORDER BY created_at', [$c->tid(), $q->query['status'] ?? 'REQUESTED']))]; }));
        $r->post('/advances/{id}/decide', $auth(fn(Ctx $c, Request $q, array $p) => Payroll::decideAdvance($c, $p['id'], $q->body)));
        $r->post('/advances/pay', $idem('advance_pay', fn(Ctx $c, Request $q, array $p, string $k) => Payroll::payAdvance($c, $q->body, $k)));
        $r->get('/payroll/preview', $auth(fn(Ctx $c, Request $q) => (!$c->isAdmin() && !Perm::has($c, 'payroll.view') ? throw HttpError::forbidden('payroll_view') : null) ?? Payroll::preview($c, V::uuid($q->query, 'worker_id'), V::int($q->query, 'apply_advance_paise', 0, null, false) ?? 0, V::int($q->query, 'pay_paise', 0, null, false) ?? 0)));
        $r->post('/payroll/settle', $idem('settle', fn(Ctx $c, Request $q, array $p, string $k) => Payroll::settle($c, $q->body, $k)));
        // finance
        $r->post('/finance/entries/{id}/reverse', $idem('reverse', fn(Ctx $c, Request $q, array $p) => Finance::reverse($c, $p['id'], $q->body)));
        $r->get('/finance/cashbook', $auth(fn(Ctx $c, Request $q) => Finance::cashbook($c, $q->query)));
        $r->get('/finance/trial-balance', $auth(fn(Ctx $c) => Finance::trialBalance($c)));
        $r->get('/finance/pnl', $auth(fn(Ctx $c, Request $q) => Finance::monthPnl($c, $q->query)));
        $r->get('/finance/sites/{id}/pnl', $auth(fn(Ctx $c, Request $q, array $p) => Finance::siteProfit($c, $p['id'])));
        $r->get('/finance/party/{type}/{id}', $auth(fn(Ctx $c, Request $q, array $p) => Finance::partyLedger($c, strtoupper($p['type']), $p['id'])));
        $r->post('/finance/{type}', $idem('finance', fn(Ctx $c, Request $q, array $p, string $k) => Finance::post($c, $p['type'], $q->body, $k)));
        // stock
        $r->get('/stock/balances', $auth(fn(Ctx $c) => Stock::balances($c)));
        $r->post('/stock/movements', $idem('stock_move', fn(Ctx $c, Request $q, array $p, string $k) => Stock::move($c, $q->body, $k)));
        $r->post('/stock/receive', $idem('stock_receive', fn(Ctx $c, Request $q, array $p, string $k) => Stock::receive($c, $q->body, $k)));
        $r->get('/stock/sites/{id}/reconcile', $auth(fn(Ctx $c, Request $q, array $p) => Stock::reconcile($c, $p['id'])));
        // food
        $r->post('/food/entries', $idem('food', fn(Ctx $c, Request $q, array $p, string $k) => Food::record($c, $q->body, $k)));
        $r->get('/food/sites/{id}/summary', $auth(function (Ctx $c, Request $q, array $p) { Perm::requireStaff($c); Perm::requireSite($c, $p['id']); return Food::summary($c, $p['id'], V::date($q->query, 'date')); }));
        // transport
        $r->post('/trips', $auth(fn(Ctx $c, Request $q) => Transport::startTrip($c, $q->body)));
        $r->post('/trips/{id}/end', $auth(fn(Ctx $c, Request $q, array $p) => Transport::endTrip($c, $p['id'], $q->body)));
        $r->get('/trips/{id}/manifest', $auth(fn(Ctx $c, Request $q, array $p) => Transport::manifest($c, $p['id'])));
        $r->post('/trips/{id}/pickup', $auth(fn(Ctx $c, Request $q, array $p) => Transport::pickup($c, $p['id'], $q->body)));
        $r->post('/trips/{id}/drop', $auth(fn(Ctx $c, Request $q, array $p) => Transport::drop($c, $p['id'], $q->body)));
        // expenses
        $r->get('/expenses', $auth(fn(Ctx $c, Request $q) => Expenses::listFor($c, $q->query)));
        $r->post('/expenses', $auth(fn(Ctx $c, Request $q) => Expenses::createDraft($c, $q->body)));
        $r->post('/expenses/{id}/decide', $idem('expense_decide', fn(Ctx $c, Request $q, array $p, string $k) => Expenses::decide($c, $p['id'], $q->body, $k)));
        // media
        $r->post('/media/photos', $auth(fn(Ctx $c, Request $q) => Media::uploadPhoto($c, $q->body, $q->files)));
        $r->post('/media/videos/init', $auth(fn(Ctx $c, Request $q) => Media::videoInit($c, $q->body)));
        $r->post('/media/videos/{uid}/chunks/{index}', $auth(fn(Ctx $c, Request $q, array $p) => Media::videoChunk($c, $p['uid'], V::int($p, 'index', 0, 1000000), base64_decode((string)($q->body['data_b64'] ?? ''), true) ?: '')));
        $r->post('/media/videos/{uid}/complete', $auth(fn(Ctx $c, Request $q, array $p) => Media::videoComplete($c, $p['uid'], $q->body)));
        $r->get('/media/{id}/url', $auth(fn(Ctx $c, Request $q, array $p) => Media::signedUrl($c, $p['id'])));
        $r->get('/media/{id}/file', fn(Request $q, array $p) => ['__file' => Media::serve($p['id'], $q->query)]);
        // admin
        $r->get('/admin/security-check', $auth(function (Ctx $c) {
            Perm::requireAdmin($c);
            $res = \Lighthouse\Core\Protection::check(Config::require('APP_URL'));
            \Lighthouse\Modules\Cron::recordProtection($res);
            return $res;
        }));
        $r->get('/admin/overview', $auth(fn(Ctx $c) => AdminOverview::today($c)));
        $r->get('/admin/audit', $auth(fn(Ctx $c, Request $q) => AdminOverview::audit($c, $q->query)));
        $r->get('/admin/settings', $auth(fn(Ctx $c) => AdminOverview::settingsCurrent($c)));
        $r->post('/admin/settings', $auth(fn(Ctx $c, Request $q) => AdminOverview::settings($c, $q->body)));
        $r->get('/admin/ai', $auth(fn(Ctx $c) => AiGateway::status($c)));
        $r->get('/admin/system', $auth(fn(Ctx $c) => AdminOverview::system($c)));
        // Per-tenant Android version policy. Admin can edit only the current firm.
        $r->get('/admin/mobile-updates', $auth(fn(Ctx $c) => MobileUpdates::admin($c)));
        $r->post('/admin/mobile-updates', $auth(fn(Ctx $c, Request $q) => MobileUpdates::save($c, $q->body)));
        $r->get('/mobile/update-policy', $auth(function (Ctx $c, Request $q) {
            $build = null;
            if (isset($q->query['build'])) {
                $raw = (string)$q->query['build'];
                if (!preg_match('/^[0-9]{1,10}$/D', $raw) || (int)$raw < 1 || (int)$raw > 2147483647) {
                    throw HttpError::bad('invalid_build', 'ऐप का बिल्ड नंबर सही नहीं है।', 'Invalid app build number');
                }
                $build = (int)$raw;
            }
            return MobileUpdates::check($c, $build);
        }));
        $r->post('/admin/ai', $auth(fn(Ctx $c, Request $q) => AiGateway::configure($c, $q->body)));
        // platform control plane
        $r->post('/platform/login', fn(Request $q) => Platform::login($q));
        $r->post('/platform/logout', fn(Request $q) => Platform::logout($q));
        $r->get('/platform/tenants', $plat(fn() => Platform::listTenants()));
        $r->post('/platform/tenants', $plat(fn(string $pa, Request $q) => Platform::createTenant($pa, $q->body)));
        $r->post('/platform/tenants/{id}/status', $plat(fn(string $pa, Request $q, array $p) => Platform::setStatus($pa, $p['id'], $q->body)));
        $r->post('/platform/plans', $plat(fn(string $pa, Request $q) => Platform::upsertPlan($pa, $q->body)));
        return self::$router = $r;
    }

    /** Oldest database schema this code can run on. New code is never active on an older schema (see ReleaseRunner). */
    public const SCHEMA_REQUIRED = '006_labour_360';

    /**
     * v0.7.5 (OPS-001): routes that keep working while the database waits for the protected upgrade, so an Admin can log in
     * and SEE what is pending (they only touch tables that exist since 001–005; no schema change ever happens in a request).
     */
    public const DURING_UPGRADE = ['GET /health', 'POST /auth/login', 'GET /me', 'POST /auth/logout', 'GET /admin/system'];

    /** Public routes (no session). Everything else is guarded — enforced by RouteAuditTest. */
    public const PUBLIC_ROUTES = ['GET /health', 'POST /auth/login', 'GET /media/{id}/file', 'POST /platform/login'];

    public static function handle(Request $req): Response
    {
        try {
            if (!Config::isInstalled()) throw new HttpError(503, 'not_installed', 'ऐप अभी इंस्टॉल नहीं हुआ है। /install/ खोलें।', 'Not installed yet. Open /install/');
            $m = self::router()->match($req) ?? throw new HttpError(404, 'no_route', 'यह पता मौजूद नहीं है।', 'Route not found');
            [$h, $params] = $m;
            // Incompatible code must not become active: if the database is older than this release needs, refuse
            // (health stays up so the deploy tool and the runner can see it). The release runner fixes it.
            if (!in_array($req->method . ' ' . $req->path, self::DURING_UPGRADE, true) && !\Lighthouse\Core\SchemaState::satisfies(self::SCHEMA_REQUIRED)) {
                throw new HttpError(503, 'upgrade_pending', 'सिस्टम अपडेट हो रहा है। कुछ मिनट बाद फिर करें।', 'System upgrade in progress. Try again in a few minutes.');
            }
            $req->params = $params;
            $data = $h($req, $params);
            if (isset($data['__file'])) return new Response(200, [], ['Content-Type' => $data['__file']['mime'], 'Cache-Control' => 'private, max-age=300'], $data['__file']['path']);
            return Response::ok($data);
        } catch (HttpError $e) {
            return Response::error($e);
        } catch (\Throwable $e) {
            error_log('[lighthouse] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $body = new HttpError(500, 'server_error', 'सर्वर में दिक्कत है। थोड़ी देर बाद फिर करें।', 'Internal error');
            $resp = Response::error($body);
            if (Config::showDebug()) $resp->body['error']['debug'] = get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
            return $resp;
        }
    }
}

