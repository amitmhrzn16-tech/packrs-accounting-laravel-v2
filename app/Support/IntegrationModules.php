<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Vendor;

/**
 * What a connection is allowed to sync, and how each module maps to a record.
 *
 * Everything else in the integration reads this table, so adding a module is
 * one entry here rather than a new code path. Two rules decide what belongs:
 *
 * - It must have a natural key that both systems can agree on without sharing
 *   our primary keys. Our ids are UUIDs the partner never saw, so an inbound
 *   payload is matched on `match_on` instead.
 * - Inbound writes must be safe. Master data (who a supplier is) can be
 *   accepted from outside; postings cannot. Transactions are deliberately
 *   absent: letting an outside system write ledger rows over HTTP is a
 *   different feature with a different risk profile, and it should not arrive
 *   as a side effect of this one.
 */
class IntegrationModules
{
    /**
     * @return array<string, array{label: string, model: class-string, match_on: string, created_by_column?: string, fields: string[]}>
     */
    public static function all(): array
    {
        return [
            'vendors' => [
                'label' => 'Vendors / Suppliers',
                'model' => Vendor::class,
                // Normalised phone, same key the marketing sync dedupes on, so
                // the two integrations agree on what "the same supplier" means.
                'match_on' => 'phone_normalized',
                // vendors.created_by is NOT NULL and a token-authed sync has no
                // acting user, so an inbound create is attributed to the
                // company's owner — same choice MarketingVendorController makes.
                'created_by_column' => 'created_by',
                'fields' => [
                    'name', 'contact_person', 'phone', 'email', 'address',
                    'pan_vat', 'vendor_type', 'business_type', 'notes', 'is_active',
                ],
            ],
            'customers' => [
                'label' => 'Customers',
                'model' => Customer::class,
                'match_on' => 'code',
                'fields' => [
                    'code', 'name', 'pan', 'email', 'phone',
                    'billing_address', 'shipping_address', 'is_active', 'notes',
                ],
            ],
        ];
    }

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    public static function isSyncable(string $module): bool
    {
        return array_key_exists($module, self::all());
    }

    /** @return array{label: string, model: class-string, match_on: string, fields: string[]}|null */
    public static function definition(string $module): ?array
    {
        return self::all()[$module] ?? null;
    }

    /** The module key for a model instance, or null when it isn't syncable. */
    public static function forModel(object $model): ?string
    {
        foreach (self::all() as $key => $definition) {
            if ($model instanceof $definition['model']) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The outward-facing shape of a record: whitelisted fields only.
     *
     * A whitelist rather than toArray() minus a blocklist — vendors carry bank
     * details, citizenship numbers and Khalti handles, and a field added later
     * must not start leaving the building because nobody remembered to exclude
     * it.
     *
     * @return array<string, mixed>
     */
    public static function serialize(object $model, string $module): array
    {
        $definition = self::definition($module);
        if ($definition === null) {
            return [];
        }

        $payload = ['id' => $model->getKey()];
        foreach ($definition['fields'] as $field) {
            $payload[$field] = $model->{$field} ?? null;
        }

        return $payload;
    }
}
