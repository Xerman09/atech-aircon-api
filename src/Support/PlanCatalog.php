<?php
declare(strict_types=1);

namespace App\Support;

use App\Http\HttpException;

/** Canonical catalog of client tenant modules and SaaS plan entitlement helpers. */
final class PlanCatalog
{
    public const PLAN_KEYS = ['free', 'starter', 'pro', 'enterprise'];

    /** @return list<array<string, string>> */
    public static function moduleDefinitions(): array
    {
        return [
            [
                'key' => 'public_storefront',
                'label' => 'Public Storefront & Inquiry Booking',
                'category' => 'Storefront & Leads',
                'phase' => 'Phase 7–8',
                'description' => 'Public provider directory listing, shop booking page, and RA 10173 consent inquiry form.',
            ],
            [
                'key' => 'inquiry_queue',
                'label' => 'Inquiry Queue & 1-Click Lead Conversion',
                'category' => 'Storefront & Leads',
                'phase' => 'Phase 9',
                'description' => 'Web inquiry inbox with instant conversion into customer profiles.',
            ],
            [
                'key' => 'customer_crm',
                'label' => 'Customer Records & Map Locations',
                'category' => 'CRM & Field Ops',
                'phase' => 'Phase 9',
                'description' => 'Add customers, pin their home on a map, and give technicians directions.',
            ],
            [
                'key' => 'ac_registry',
                'label' => 'AC Unit Registry',
                'category' => 'CRM & Field Ops',
                'phase' => 'Phase 10',
                'description' => 'Track aircon brand, type, HP, inverter status, serial number, and room placement.',
            ],
            [
                'key' => 'service_history',
                'label' => 'Service History & Automated PMS Reminders',
                'category' => 'CRM & Field Ops',
                'phase' => 'Phase 11',
                'description' => 'Log technician visits, parts/freon used, and next preventive maintenance dates.',
            ],
            [
                'key' => 'invoicing',
                'label' => 'Sales & Invoicing',
                'category' => 'Billing & Finance',
                'phase' => 'Phase 12',
                'description' => 'Generate itemized job orders combining unit sales, servicing, and parts.',
            ],
            [
                'key' => 'ar_payments',
                'label' => 'AR Payment Posting & Ledger',
                'category' => 'Billing & Finance',
                'phase' => 'Phase 13',
                'description' => 'Record full or partial Cash, GCash, and Bank Transfer payments, with protection against recording the same payment twice.',
            ],
            [
                'key' => 'brand_customizer',
                'label' => 'Storefront Brand Customizer',
                'category' => 'Storefront & Leads',
                'phase' => 'Phase 7',
                'description' => 'Upload logo, set primary/accent brand colors, and publish service rates and AC catalog.',
            ],
            [
                'key' => 'expense_tracker',
                'label' => 'Expense Tracker & Receipt Vault',
                'category' => 'Billing & Finance',
                'phase' => 'Phase 14',
                'description' => 'Log parts costs, fuel, and overhead, with private supplier receipt uploads.',
            ],
            [
                'key' => 'financial_reports',
                'label' => 'Dashboard, AR Aging & Net Income P&L',
                'category' => 'Reports',
                'phase' => 'Phase 15–17',
                'description' => 'Business summary dashboard, overdue balances by age, and profit and loss reports.',
            ],
            [
                'key' => 'subdomain_routing',
                'label' => 'Own Web Address & Bigger Teams',
                'category' => 'Platform',
                'phase' => 'Phase 5',
                'description' => 'Give the shop its own web address (yourshop.aircon.atech.com) and room for more team members.',
            ],
        ];
    }

    /** @return list<string> */
    public static function moduleKeys(): array
    {
        return array_map(static fn (array $m): string => $m['key'], self::moduleDefinitions());
    }

    /**
     * Module entitlements of a business, from its subscription plan's row in plan_definitions.
     * A business whose plan has no (active) definition gets every module, so a missing seed row never
     * locks a tenant out; a definition that switches a module off is always enforced.
     *
     * @return array<string, bool>
     */
    public static function modulesForBusiness(\PDO $pdo, int $businessId): array
    {
        $stmt = $pdo->prepare(
            'SELECT p.modules_json
             FROM businesses b
             LEFT JOIN plan_definitions p ON p.plan_key = b.subscription_plan AND p.is_deleted = 0 AND p.is_active = 1
             WHERE b.id = :id AND b.is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['id' => $businessId]);
        $json = $stmt->fetchColumn();
        if (!is_string($json) || $json === '') {
            return array_fill_keys(self::moduleKeys(), true);
        }
        $decoded = json_decode($json, true);
        return self::normalizeModules(is_array($decoded) ? $decoded : []);
    }

    /** @throws \InvalidArgumentException for an unknown module key (programming error in route wiring) */
    public static function assertKnownModule(string $module): void
    {
        if (!in_array($module, self::moduleKeys(), true)) {
            throw new \InvalidArgumentException("Unknown plan module: {$module}");
        }
    }

    /**
     * Normalize stored or incoming modules map against the canonical module catalog.
     *
     * @param array<string, mixed> $raw
     * @return array<string, bool>
     */
    public static function normalizeModules(array $raw): array
    {
        $out = [];
        foreach (self::moduleKeys() as $key) {
            $out[$key] = (bool) ($raw[$key] ?? false);
        }
        return $out;
    }

    /**
     * Validate PATCH /v1/super-admin/plans/{plan} payload strictly.
     *
     * @param array<string, mixed> $body
     * @param array<string, bool> $existingModules
     * @return array<string, mixed>
     */
    public static function validateUpdate(array $body, array $existingModules): array
    {
        $errors = [];
        $update = [];
        $allowedKeys = self::moduleKeys();

        if (array_key_exists('name', $body)) {
            $name = is_string($body['name']) ? trim($body['name']) : '';
            if ($name === '' || mb_strlen($name) > 80) {
                $errors['name'] = 'Plan name must be between 1 and 80 characters.';
            } else {
                $update['name'] = $name;
            }
        }

        if (array_key_exists('tagline', $body)) {
            $tagline = is_string($body['tagline']) ? trim($body['tagline']) : '';
            if (mb_strlen($tagline) > 200) {
                $errors['tagline'] = 'Tagline must be at most 200 characters.';
            } else {
                $update['tagline'] = $tagline;
            }
        }

        if (array_key_exists('monthly_price_php', $body)) {
            $rawPrice = $body['monthly_price_php'];
            if ($rawPrice === null || $rawPrice === '') {
                $update['monthly_price_php'] = null;
            } elseif (!is_numeric($rawPrice) || (float) $rawPrice < 0 || (float) $rawPrice > 999999.99) {
                $errors['monthly_price_php'] = 'Monthly price must be blank or between 0 and 999,999.99 PHP.';
            } else {
                $update['monthly_price_php'] = number_format((float) $rawPrice, 2, '.', '');
            }
        }

        if (array_key_exists('max_users', $body)) {
            $rawMax = $body['max_users'];
            if ($rawMax === null || $rawMax === '') {
                $update['max_users'] = null;
            } elseif (!is_int($rawMax) && !(is_string($rawMax) && preg_match('/^[1-9]\d{0,5}$/', $rawMax) === 1)) {
                $errors['max_users'] = 'Max users must be blank (unlimited) or a whole number of at least 1.';
            } else {
                $intVal = (int) $rawMax;
                if ($intVal < 1 || $intVal > 100000) {
                    $errors['max_users'] = 'Max users must be between 1 and 100,000.';
                } else {
                    $update['max_users'] = $intVal;
                }
            }
        }

        foreach (['allow_custom_branding', 'allow_subdomain'] as $flag) {
            if (array_key_exists($flag, $body)) {
                $val = $body[$flag];
                if (!is_bool($val) && $val !== 0 && $val !== 1 && $val !== '0' && $val !== '1') {
                    $errors[$flag] = "{$flag} must be true or false.";
                } else {
                    $update[$flag] = (bool) $val ? 1 : 0;
                }
            }
        }

        if (array_key_exists('modules', $body)) {
            if (!is_array($body['modules'])) {
                $errors['modules'] = 'Modules must be an object mapping module keys to true or false.';
            } else {
                $nextModules = $existingModules;
                foreach ($body['modules'] as $k => $v) {
                    if (!in_array((string) $k, $allowedKeys, true)) {
                        $errors['modules'] = "Unknown module key: {$k}.";
                        break;
                    }
                    if (!is_bool($v) && $v !== 0 && $v !== 1) {
                        $errors['modules'] = "Module '{$k}' must be a boolean.";
                        break;
                    }
                    $nextModules[(string) $k] = (bool) $v;
                }
                if (!isset($errors['modules'])) {
                    $update['modules'] = self::normalizeModules($nextModules);
                }
            }
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        return $update;
    }

    /**
     * Format a plan row for API JSON output.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatRow(array $row, int $businessCount = 0): array
    {
        $decoded = json_decode((string) ($row['modules_json'] ?? '{}'), true);
        $modules = self::normalizeModules(is_array($decoded) ? $decoded : []);
        $enabledModules = array_values(array_keys(array_filter($modules)));

        return [
            'plan_key' => (string) $row['plan_key'],
            'name' => (string) $row['name'],
            'tagline' => (string) ($row['tagline'] ?? ''),
            'monthly_price_php' => $row['monthly_price_php'] !== null ? (float) $row['monthly_price_php'] : null,
            'max_users' => $row['max_users'] !== null ? (int) $row['max_users'] : null,
            'allow_custom_branding' => (bool) $row['allow_custom_branding'],
            'allow_subdomain' => (bool) $row['allow_subdomain'],
            'modules' => $modules,
            'enabled_modules' => $enabledModules,
            'business_count' => $businessCount,
            'sort_order' => (int) ($row['sort_order'] ?? 0),
            'updated_at' => Time::iso($row['updated_at'] ?? null),
        ];
    }
}
