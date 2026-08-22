<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;

/**
 * The delivery systems this can be pointed at, and what each one expects.
 *
 * Configuring a DMS by hand means knowing four paths, an auth mode and which
 * credential the far end wants — none of which an accountant setting up a new
 * company has any way to know. A provider is that knowledge written down once.
 *
 * `custom` stays the escape hatch: an install pointed at something not listed
 * here fills the paths in itself, exactly as every install did before.
 */
final class DmsProviders
{
    public const CUSTOM = 'custom';

    /** Packrs' own Transport Management System. */
    public const PACKRS_TMS = 'packrs_tms';

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            self::PACKRS_TMS => [
                'key' => self::PACKRS_TMS,
                'label' => 'Packrs TMS',
                'description' => 'The courier system. Provides merchants, deliveries, parcels '
                    .'and the financial position in one feed.',
                // Its feed lives under the API version prefix; the operator
                // pastes the host and this completes it.
                'base_url_hint' => 'https://tms.example.com/api/v1',
                'auth_mode' => DmsSyncConfig::AUTH_MASTER,
                // A single token, issued on the TMS's Accounting screen. There
                // is no login round-trip, so no username or password.
                'credential' => 'api_key',
                'credential_hint' => 'The connection token from the TMS console, under Accounting → Connection.',
                'paths' => [
                    'dms_login_path' => null,
                    'dms_vendors_path' => '/accounting/feed/vendors',
                    'dms_fetch_path' => '/accounting/feed/deliveries',
                    'dms_packages_path' => '/accounting/feed/packages',
                ],
                /*
                 * Endpoints beyond the DMS contract that this provider also
                 * serves. The connection test probes them, because a link that
                 * lists vendors but cannot read the financial position is not
                 * a working link for an accounts department — it just fails
                 * later, at month end.
                 */
                'extra_checks' => [
                    '/accounting/feed/financials' => 'Financial position',
                    '/accounting/feed/merchant-balances' => 'Merchant balances',
                ],
            ],

            self::CUSTOM => [
                'key' => self::CUSTOM,
                'label' => 'Other / custom',
                'description' => 'Any other delivery system. Enter its paths and credentials by hand.',
                'base_url_hint' => 'https://dms.example.com',
                'auth_mode' => null,
                'credential' => 'either',
                'credential_hint' => 'Whatever that system issues — a login, or a static API key.',
                'paths' => [],
                'extra_checks' => [],
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function find(?string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    public static function isKnown(?string $key): bool
    {
        return $key !== null && isset(self::all()[$key]);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }
}
