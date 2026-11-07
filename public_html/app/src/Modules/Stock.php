<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/**
 * Inventory chain of custody. Every movement is (from -> to, qty) with an idempotency key; balances are updated
 * in the same transaction with row locks and can never go negative. Voice reports never move stock.
 * Kinds and authority:
 *   STOCK_IN (Admin)            external -> WAREHOUSE
 *   DISPATCH (stock.handoff)    WAREHOUSE -> VEHICLE  (tagged with event_site)
 *   RECEIVE  (stock.handoff)    VEHICLE -> SITE       (received qty; shortfall stays on vehicle as a discrepancy)
 *   TRANSFER (stock.handoff)    SITE -> SITE | SITE -> VEHICLE
 *   RETURN   (stock.handoff)    SITE|VEHICLE -> WAREHOUSE (good) / DAMAGED (condition report)
 *   REPAIR_OUT / REPAIR_IN / WRITE_OFF_LOST (Admin)
 */
final class Stock
{
    public static function location(string $tenantId, string $kind, string $refId, string $name): string
    {
        $db = Db::get();
        $id = $db->val('SELECT id FROM stock_locations WHERE tenant_id = ? AND kind = ? AND ref_id = ?', [$tenantId, $kind, $refId]);
        if ($id) return $id;
        $id = Util::uuid();
        if (!$db->insertOrSkip('stock_locations', ['id' => $id, 'tenant_id' => $tenantId, 'kind' => $kind, 'ref_id' => $refId, 'name' => $name, 'created_at' => Clock::nowSql()])) {
            $id = $db->val('SELECT id FROM stock_locations WHERE tenant_id = ? AND kind = ? AND ref_id = ?', [$tenantId, $kind, $refId]);
        }
        return $id;
    }
    public static function warehouse(string $tenantId): string { return self::location($tenantId, 'WAREHOUSE', $tenantId, 'मुख्य गोदाम'); }

    private static function resolveLoc(Ctx $c, array $spec): string
    {
        $kind = $spec['kind'] ?? null;
        return match ($kind) {
            'WAREHOUSE' => self::warehouse($c->tid()),
            'DAMAGED', 'REPAIR', 'LOST' => self::location($c->tid(), $kind, $c->tid(), $kind),
            'VEHICLE' => self::location($c->tid(), 'VEHICLE', Repo::must('vehicles', $c->tid(), $spec['id'] ?? null)['id'], 'Vehicle'),
            'SITE' => self::location($c->tid(), 'SITE', Repo::must('event_sites', $c->tid(), $spec['id'] ?? null)['id'], 'Site'),
            default => throw HttpError::bad('bad_location', 'जगह गलत है।', 'Invalid stock location'),
        };
    }

    private const RULES = [
        'STOCK_IN' => [null, ['WAREHOUSE'], 'admin'],
        'DISPATCH' => [['WAREHOUSE'], ['VEHICLE'], 'stock.handoff'],
        'RECEIVE' => [['VEHICLE'], ['SITE'], 'stock.handoff'],
        'TRANSFER' => [['SITE', 'VEHICLE'], ['SITE', 'VEHICLE'], 'stock.handoff'],
        'RETURN' => [['SITE', 'VEHICLE'], ['WAREHOUSE', 'DAMAGED'], 'stock.handoff'],
        'REPAIR_OUT' => [['DAMAGED'], ['REPAIR'], 'admin'],
        'REPAIR_IN' => [['REPAIR'], ['WAREHOUSE'], 'admin'],
        'WRITE_OFF_LOST' => [['SITE', 'VEHICLE', 'DAMAGED', 'WAREHOUSE'], ['LOST'], 'admin'],
    ];

    /** Post one movement. Called inside Idempotency::run (transaction). */
    public static function move(Ctx $c, array $b, string $idemKey): array
    {
        Perm::requireStaff($c); // labour never moves stock (reports are suggestions); authorize before validating input
        $kind = V::enum($b, 'kind', array_keys(self::RULES));
        [$fromKinds, $toKinds, $auth] = self::RULES[$kind];
        if ($auth === 'admin') Perm::requireAdmin($c); else if (!$c->isAdmin()) Perm::require($c, $auth);
        $item = Repo::must('items', $c->tid(), V::uuid($b, 'item_id'));
        $qty = V::int($b, 'qty', 1, 100000);
        $from = $fromKinds === null ? null : ($b['from'] ?? V::missing('from'));
        $to = $b['to'] ?? V::missing('to');
        if ($from !== null && !in_array($from['kind'] ?? null, $fromKinds, true)) V::invalid('from');
        if (!in_array($to['kind'] ?? null, $toKinds, true)) V::invalid('to');
        $siteId = V::uuid($b, 'event_site_id', false) ?? (($to['kind'] ?? '') === 'SITE' ? $to['id'] : (($from['kind'] ?? '') === 'SITE' ? $from['id'] : null));
        if ($siteId !== null) Repo::must('event_sites', $c->tid(), $siteId);
        $trip = Repo::ref('trips', $c->tid(), $b, 'trip_id');
        if ($trip && !$c->isAdmin() && $trip['driver_user_id'] !== $c->uid() && !($siteId && Perm::canSite($c, $siteId))) throw HttpError::forbidden('not_your_trip');
        $evidence = Repo::ref('media', $c->tid(), $b, 'evidence_media_id');
        if ($siteId) Perm::requireSiteOrOwnTrip($c, $siteId, $trip);
        $fromId = $from ? self::resolveLoc($c, $from) : null;
        $toId = self::resolveLoc($c, $to);
        if ($fromId === $toId) V::invalid('to');
        $db = Db::get();
        if ($db->val('SELECT 1 FROM stock_movements WHERE tenant_id = ? AND idempotency_key = ?', [$c->tid(), $idemKey])) {
            return ['replayed' => true];
        }
        if ($fromId) self::adjust($c->tid(), $fromId, $item['id'], -$qty);
        self::adjust($c->tid(), $toId, $item['id'], $qty);
        $id = Util::uuid();
        $db->insert('stock_movements', ['id' => $id, 'tenant_id' => $c->tid(), 'item_id' => $item['id'], 'from_location_id' => $fromId, 'to_location_id' => $toId, 'qty' => $qty, 'kind' => $kind,
            'event_site_id' => $siteId, 'trip_id' => $trip['id'] ?? null, 'note' => V::str($b, 'note', 255, false), 'actor_user_id' => $c->uid(), 'evidence_media_id' => $evidence['id'] ?? null,
            'idempotency_key' => $idemKey, 'created_at' => Clock::nowSql()]);
        Audit::log($c->tid(), $c->uid(), 'stock.' . strtolower($kind), 'stock_movement', $id, ['item' => $item['sku'], 'qty' => $qty, 'site' => $siteId], $c->ip);
        return ['movement_id' => $id];
    }

    /** Site receipt with expected vs received. Shortfall stays on the vehicle and raises a discrepancy (never auto-lost). */
    public static function receive(Ctx $c, array $b, string $idemKey): array
    {
        if (!$c->isAdmin()) Perm::require($c, 'stock.handoff');
        $expected = V::int($b, 'expected_qty', 1, 100000);
        $received = V::int($b, 'received_qty', 0, 100000);
        if ($received > $expected) throw HttpError::bad('received_more', 'भेजे से ज़्यादा प्राप्त नहीं हो सकता। पहले dispatch जाँचें।', 'Received exceeds expected');
        $siteId = V::uuid($b, 'event_site_id');
        Repo::must('event_sites', $c->tid(), $siteId);
        $vehicleId = Repo::ref('vehicles', $c->tid(), $b, 'vehicle_id', true)['id'];
        Repo::ref('items', $c->tid(), $b, 'item_id', true);
        $trip = Repo::ref('trips', $c->tid(), $b, 'trip_id');
        Repo::ref('media', $c->tid(), $b, 'evidence_media_id');
        // v0.2.1: a manager may receive only at sites granted to them; a driver only for their own trip
        Perm::requireSiteOrOwnTrip($c, $siteId, $trip);
        $res = ['received' => $received, 'discrepancy' => $expected - $received];
        if ($received > 0) {
            $res += self::move($c, ['kind' => 'RECEIVE', 'item_id' => $b['item_id'] ?? null, 'qty' => $received, 'from' => ['kind' => 'VEHICLE', 'id' => $vehicleId], 'to' => ['kind' => 'SITE', 'id' => $siteId],
                'event_site_id' => $siteId, 'trip_id' => $b['trip_id'] ?? null, 'note' => $b['note'] ?? null, 'evidence_media_id' => $b['evidence_media_id'] ?? null], $idemKey);
        }
        if ($expected > $received) {
            Notify::admins($c->tid(), 'MATERIAL_DISCREPANCY', 'disc:' . $idemKey, ['site' => $siteId, 'missing' => $expected - $received]);
            Audit::log($c->tid(), $c->uid(), 'stock.discrepancy', 'event_site', $siteId, ['item_id' => $b['item_id'] ?? null, 'expected' => $expected, 'received' => $received, 'vehicle_id' => $vehicleId], $c->ip);
            $res['discrepancy_note_hi'] = sprintf('%d कम मिले। सामान गाड़ी के हिसाब में बाकी है, जाँच होने तक गुम नहीं माना जाएगा।', $expected - $received);
        }
        return $res;
    }

    private static function adjust(string $tenantId, string $locId, string $itemId, int $delta): void
    {
        $db = Db::get();
        $row = $db->one('SELECT qty FROM stock_balances WHERE location_id = ? AND item_id = ? FOR UPDATE', [$locId, $itemId]);
        $new = (int)($row['qty'] ?? 0) + $delta;
        if ($new < 0) throw HttpError::conflict('insufficient_stock', 'वहाँ इतना सामान दर्ज नहीं है।', 'Insufficient stock at source', ['available' => (int)($row['qty'] ?? 0)]);
        if ($row) $db->exec('UPDATE stock_balances SET qty = ? WHERE location_id = ? AND item_id = ?', [$new, $locId, $itemId]);
        elseif (!$db->insertOrSkip('stock_balances', ['tenant_id' => $tenantId, 'location_id' => $locId, 'item_id' => $itemId, 'qty' => $new])) {
            self::adjust($tenantId, $locId, $itemId, $delta); // concurrent first insert: retry as update under lock
        }
    }

    public static function balances(Ctx $c): array
    {
        Perm::requireStaff($c);
        $rows = Db::get()->all('SELECT l.kind, l.ref_id, l.name AS location_name, i.id AS item_id, i.sku, i.name_hi, b.qty, es.code AS site_code, vh.reg_no
            FROM stock_balances b JOIN stock_locations l ON l.id = b.location_id JOIN items i ON i.id = b.item_id
            LEFT JOIN event_sites es ON l.kind = \'SITE\' AND es.id = l.ref_id LEFT JOIN vehicles vh ON l.kind = \'VEHICLE\' AND vh.id = l.ref_id
            WHERE b.tenant_id = ? AND b.qty <> 0 ORDER BY i.sku, l.kind', [$c->tid()]);
        return ['balances' => $rows];
    }

    /** Event-site reconciliation: what went in, what came out, what is still out, installed (verified) vs present. */
    public static function reconcile(Ctx $c, string $siteId): array
    {
        Perm::requireStaff($c);
        Repo::must('event_sites', $c->tid(), $siteId);
        Perm::requireSite($c, $siteId);
        $db = Db::get();
        $siteLoc = self::location($c->tid(), 'SITE', $siteId, 'Site');
        $items = [];
        foreach ($db->all('SELECT m.item_id, i.sku, i.name_hi, m.kind, m.from_location_id, m.to_location_id, m.qty, fl.kind AS from_kind, tl.kind AS to_kind
            FROM stock_movements m JOIN items i ON i.id = m.item_id LEFT JOIN stock_locations fl ON fl.id = m.from_location_id JOIN stock_locations tl ON tl.id = m.to_location_id
            WHERE m.tenant_id = ? AND m.event_site_id = ?', [$c->tid(), $siteId]) as $m) {
            $r = &$items[$m['item_id']];
            $r ??= ['item_id' => $m['item_id'], 'sku' => $m['sku'], 'name_hi' => $m['name_hi'], 'dispatched' => 0, 'received' => 0, 'transferred_out' => 0, 'transferred_in' => 0, 'returned_good' => 0, 'returned_damaged' => 0, 'returned_from_vehicle' => 0, 'lost_written_off' => 0];
            $q = (int)$m['qty'];
            match (true) {
                $m['kind'] === 'DISPATCH' => $r['dispatched'] += $q,
                $m['kind'] === 'RECEIVE' => $r['received'] += $q,
                $m['kind'] === 'TRANSFER' && $m['from_location_id'] === $siteLoc => $r['transferred_out'] += $q,
                $m['kind'] === 'TRANSFER' && $m['to_location_id'] === $siteLoc => $r['transferred_in'] += $q,
                $m['kind'] === 'RETURN' && $m['from_kind'] === 'VEHICLE' => $r['returned_from_vehicle'] += $q, // undelivered load came back
                $m['kind'] === 'RETURN' && $m['to_kind'] === 'DAMAGED' => $r['returned_damaged'] += $q,
                $m['kind'] === 'RETURN' => $r['returned_good'] += $q,
                $m['kind'] === 'WRITE_OFF_LOST' => $r['lost_written_off'] += $q,
                default => null,
            };
            unset($r);
        }
        $exceptions = [];
        foreach ($items as $id => &$r) {
            $r['at_site_now'] = (int)($db->val('SELECT qty FROM stock_balances WHERE location_id = ? AND item_id = ?', [$siteLoc, $id]) ?? 0);
            $r['not_confirmed_received'] = max(0, $r['dispatched'] - $r['received'] - $r['returned_from_vehicle']);
            $r['installed_verified'] = (int)($db->val("SELECT COALESCE(MAX(verified_qty),0) FROM work_tasks WHERE tenant_id = ? AND event_site_id = ? AND item_id = ?", [$c->tid(), $siteId, $id]) ?? 0);
            $r['balanced'] = $r['at_site_now'] === 0 && $r['not_confirmed_received'] === 0;
            if ($r['not_confirmed_received'] > 0) $exceptions[] = ['type' => 'NOT_RECEIVED', 'sku' => $r['sku'], 'qty' => $r['not_confirmed_received']];
            if ($r['at_site_now'] > 0) $exceptions[] = ['type' => 'STILL_AT_SITE', 'sku' => $r['sku'], 'qty' => $r['at_site_now']];
            if ($r['returned_damaged'] > 0) $exceptions[] = ['type' => 'DAMAGED', 'sku' => $r['sku'], 'qty' => $r['returned_damaged']];
        }
        unset($r);
        return ['event_site_id' => $siteId, 'items' => array_values($items), 'exceptions' => $exceptions, 'balanced' => !$exceptions || !array_filter($exceptions, fn($e) => $e['type'] !== 'DAMAGED')];
    }
}
