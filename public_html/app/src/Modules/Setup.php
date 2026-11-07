<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Core\{Clock, Db, Util};

/** Firm (tenant) bootstrap: defaults, chart of accounts, main warehouse. Idempotent per tenant. */
final class Setup
{
    public const DEFAULT_SETTINGS = [
        'day_shift_start' => '08:00', 'day_shift_end' => '20:00',
        'night_shift_start' => '20:00', 'night_shift_end' => '08:00',
        'gps_interval_moving_sec' => 30, 'gps_interval_still_sec' => 120, 'gps_interval_low_battery_sec' => 300,
        'gps_batch_max' => 20, 'gps_stale_after_sec' => 300, 'map_poll_sec' => 20,
        'gps_retention_days' => 30, 'geofence_default_m' => 150,
        'auto_off_grace_min' => 90, 'duty_reminder_before_end_min' => 15,
        'partial_shift_policy' => 'ADMIN_DECIDES',
        'suggestion_window_min' => 240,
        'advance_allocation' => 'OLDEST_FIRST',
        'food_wage_deduction' => false,
        'photo_max_px' => 1600, 'video_max_mb' => 50, 'video_max_sec' => 60,
    ];
    public const ACCOUNTS = [
        ['CASH', 'नकद', 'Cash', 'ASSET', 1], ['BANK', 'बैंक', 'Bank', 'ASSET', 1], ['UPI', 'यूपीआई', 'UPI', 'ASSET', 1], ['CARD', 'कार्ड', 'Card', 'ASSET', 1],
        ['WORKER_ADV', 'लेबर एडवांस', 'Labour advances', 'ASSET', 0],
        ['CLIENT_AR', 'ग्राहक से लेना', 'Client receivables', 'ASSET', 0],
        ['WAGES_PAYABLE', 'बाकी मजदूरी', 'Wages payable', 'LIABILITY', 0],
        ['VENDOR_AP', 'वेंडर को देना', 'Vendor payables', 'LIABILITY', 0],
        ['OWNER_EQUITY', 'मालिक पूंजी', 'Owner equity / opening', 'EQUITY', 0],
        ['REVENUE', 'काम की आय', 'Event revenue', 'INCOME', 0],
        ['WAGE_EXP', 'मजदूरी खर्च', 'Labour wages expense', 'EXPENSE', 0],
        ['FUEL_EXP', 'डीज़ल खर्च', 'Fuel expense', 'EXPENSE', 0],
        ['FOOD_EXP', 'खाना/टिफिन खर्च', 'Food expense', 'EXPENSE', 0],
        ['TRANSPORT_EXP', 'गाड़ी/ढुलाई खर्च', 'Transport & vehicle hire', 'EXPENSE', 0],
        ['RENTAL_EXP', 'किराये का सामान', 'Rented material', 'EXPENSE', 0],
        ['REPAIR_EXP', 'मरम्मत', 'Repairs', 'EXPENSE', 0],
        ['PURCHASE_EXP', 'खरीद', 'Purchases / consumables', 'EXPENSE', 0],
        ['MISC_EXP', 'अन्य खर्च', 'Miscellaneous', 'EXPENSE', 0],
    ];

    public static function createTenant(string $slug, string $nameHi, string $nameEn, ?string $planId = null, array $settings = []): string
    {
        $db = Db::get();
        return $db->tx(function (Db $db) use ($slug, $nameHi, $nameEn, $planId, $settings) {
            $id = Util::uuid();
            $db->insert('tenants', ['id' => $id, 'slug' => strtolower($slug), 'name_hi' => $nameHi, 'name_en' => $nameEn, 'branding_json' => Util::json(['primary' => '#0f967d']),
                'timezone' => 'Asia/Kolkata', 'status' => 'ACTIVE', 'plan_id' => $planId, 'trial_ends_at' => null, 'service_expires_at' => null,
                'settings_json' => Util::json($settings + self::DEFAULT_SETTINGS), 'created_at' => Clock::nowSql()]);
            foreach (self::ACCOUNTS as [$code, $hi, $en, $type, $money]) {
                $db->insert('accounts', ['id' => Util::uuid(), 'tenant_id' => $id, 'code' => $code, 'name_hi' => $hi, 'name_en' => $en, 'type' => $type, 'is_money' => $money, 'created_at' => Clock::nowSql()]);
            }
            foreach ([['WAREHOUSE', 'मुख्य गोदाम'], ['DAMAGED', 'खराब सामान'], ['REPAIR', 'मरम्मत में'], ['LOST', 'गुम (मंज़ूर)']] as [$kind, $name]) {
                $db->insert('stock_locations', ['id' => Util::uuid(), 'tenant_id' => $id, 'kind' => $kind, 'ref_id' => $id, 'name' => $name, 'created_at' => Clock::nowSql()]);
            }
            $db->insert('ai_settings', ['tenant_id' => $id, 'provider' => 'none', 'model' => null, 'api_key_ciphertext' => null, 'monthly_budget_paise' => null, 'updated_by' => null, 'updated_at' => Clock::nowSql()]);
            return $id;
        });
    }

    /** $secret: password (staff) / PIN (labour), validated + hashed. Null = no login until Admin sets one. */
    public static function addUser(string $tenantId, string $phone, string $name, string $role, array $caps = [], ?string $workerId = null, ?string $secret = null, bool $mustChange = false): string
    {
        if ($secret !== null) \Lighthouse\Auth\AuthService::validateSecret($role, $secret);
        if (Db::get()->val('SELECT 1 FROM users WHERE tenant_id = ? AND phone = ?', [$tenantId, $phone])) {
            throw new \Lighthouse\Core\HttpError(409, 'phone_in_use', 'इस मोबाइल नंबर का लॉगिन इस फर्म में पहले से है।', 'This mobile already has a login in this firm'); // was a raw unique-key error (500)
        }
        $id = Util::uuid();
        Db::get()->insert('users', ['id' => $id, 'tenant_id' => $tenantId, 'phone' => $phone, 'name' => $name, 'role' => $role, 'capabilities_json' => Util::json(array_values($caps)),
            'worker_id' => $workerId, 'lang' => 'hi', 'status' => 'ACTIVE', 'created_at' => Clock::nowSql(),
            'secret_hash' => $secret !== null ? \Lighthouse\Auth\AuthService::hashSecret($secret) : null, 'failed_logins' => 0, 'locked_until' => null,
            'must_change_secret' => $mustChange ? 1 : 0, 'secret_changed_at' => $secret !== null ? Clock::nowSql() : null]);
        return $id;
    }
}
