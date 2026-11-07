<?php
declare(strict_types=1);
namespace Lighthouse\Auth;

use Lighthouse\Core\Ctx;
use Lighthouse\Core\Db;
use Lighthouse\Core\HttpError;

/**
 * Permission model: exactly three firm roles (ADMIN, MANAGER, LABOUR) + capability flags on MANAGER.
 * "Driver" is NOT a role: it is the MANAGER capability template below.
 * Admin-only actions are never grantable to managers unless listed in DELEGABLE.
 */
final class Perm
{
    public const CAPS = [
        'sites.all',            // see all firm sites (otherwise only manager_sites)
        'events.manage',        // create/edit events, sites, assignments within scope
        'work.verify',          // verify routine work progress / photo milestones
        'attendance.assist',    // record assisted attendance for no-phone/forgot-phone labour
        'attendance.approve',   // approve attendance in scope
        'driver', 'transport', 'pickup',
        'stock.handoff',        // confirm dispatch / receipt / return handoffs
        'expense.submit',
        'food.confirm',
        'workers.propose',
        'map.view',             // view live on-duty map in scope
        'finance.post',         // DELEGATED: post payments/expenses (explicit Admin grant only)
        'payroll.view',         // DELEGATED: see other workers' pay
    ];
    public const TEMPLATES = [
        'site_manager' => ['events.manage', 'work.verify', 'attendance.assist', 'attendance.approve', 'stock.handoff', 'expense.submit', 'food.confirm', 'workers.propose', 'map.view'],
        'driver' => ['driver', 'transport', 'pickup', 'attendance.assist', 'stock.handoff', 'expense.submit'],
    ];
    /** Things only ADMIN can ever do. */
    public const ADMIN_ONLY = ['settings.edit', 'rates.edit', 'permissions.edit', 'devices.decide', 'stock.adjust', 'payroll.post', 'finance.reverse', 'event.close', 'ai.configure', 'workers.manage', 'attendance.correct'];

    public static function has(Ctx $c, string $cap): bool
    {
        if ($c->isAdmin()) return true;
        if ($c->isManager()) return in_array($cap, $c->caps, true);
        return false;
    }
    public static function require(Ctx $c, string $cap): void
    {
        if (!self::has($c, $cap)) throw HttpError::forbidden('missing_capability:' . $cap);
    }
    public static function requireAdmin(Ctx $c): void
    {
        if (!$c->isAdmin()) throw HttpError::forbidden('admin_only');
    }
    public static function requireStaff(Ctx $c): void
    {
        if ($c->isLabour()) throw HttpError::forbidden('staff_only');
    }
    public static function normalizeCaps(array $caps): array
    {
        $out = [];
        foreach ($caps as $cap) {
            if (!is_string($cap) || !in_array($cap, self::CAPS, true)) throw HttpError::bad('bad_capability', 'अमान्य अनुमति।', "Unknown capability $cap");
            $out[$cap] = true;
        }
        return array_keys($out);
    }

    /** Manager scope: can this user act on this event_site? Admin: always (within tenant). */
    public static function canSite(Ctx $c, string $eventSiteId): bool
    {
        // v0.2.1: even Admin / sites.all only ever covers sites of the caller's OWN firm (a foreign site id is never "in scope")
        if ($c->isAdmin() || self::has($c, 'sites.all')) return (bool)Db::get()->val('SELECT 1 FROM event_sites WHERE id = ? AND tenant_id = ?', [$eventSiteId, $c->tid()]);
        if (!$c->isManager()) return false;
        return (bool)Db::get()->val('SELECT 1 FROM manager_sites WHERE tenant_id = ? AND user_id = ? AND event_site_id = ?', [$c->tid(), $c->uid(), $eventSiteId]);
    }
    public static function requireSite(Ctx $c, string $eventSiteId): void
    {
        if (!self::canSite($c, $eventSiteId)) throw HttpError::forbidden('site_out_of_scope');
    }

    /**
     * Site scope for actions a driver may also perform (stock handoff, trip expenses).
     * Admin / sites.all / granted manager site: allowed. Otherwise only a manager with the `driver` capability, and only
     * when the action is tied to a trip that this driver is driving ($trip must already be tenant-resolved).
     */
    public static function requireSiteOrOwnTrip(Ctx $c, string $eventSiteId, ?array $trip): void
    {
        if (self::canSite($c, $eventSiteId)) return;
        if (self::has($c, 'driver') && $trip !== null && $trip['driver_user_id'] === $c->uid()) return;
        throw HttpError::forbidden('site_out_of_scope');
    }
}
