<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;

/**
 * Which credential a DMS request signs with.
 *
 * Both clients need this answer and only one of them had it. The HTTP client
 * resolved the vendor's own credential under `vendor_key`; the scraper read
 * `dms_username` off the config and nothing else — so a connection whose login
 * lives on the vendor row posted two blanks at the panel, got the login form
 * back, and reported "login was rejected — check the username and password"
 * about a username it had never been given.
 *
 * One rule, in one place, so the two transports cannot disagree about whose
 * credential this is.
 */
final class DmsCredentials
{
    public function __construct(
        public readonly ?string $username,
        public readonly ?string $password,
        public readonly ?string $apiKey,
    ) {}

    /**
     * Under `vendor_key` the per-vendor row wins, but falls back to the config.
     *
     * That fallback is what lets a vendor shop's own portal work: it has exactly
     * one vendor — itself — so its operator expects to type their DMS user id
     * and password on the DMS Sync settings page, not to hunt for a vendor
     * account row and fill in credentials there.
     */
    public static function resolve(DmsSyncConfig $config, ?DmsVendorAccount $vendor): self
    {
        if ($config->authMode() === DmsSyncConfig::AUTH_VENDOR_KEY && $vendor) {
            // A key on the vendor row is the most specific thing there is.
            if (filled($vendor->api_key)) {
                return new self($vendor->username, $vendor->password, $vendor->api_key);
            }

            if (filled($vendor->username)) {
                return new self($vendor->username, $vendor->password, null);
            }
        }

        return new self($config->dms_username, $config->dms_password, $config->dms_api_key);
    }

    /**
     * The vendor row a connection borrows its login from, when it has none.
     *
     * Lived in ScrapingDmsClient, where only a sync could ask it. The DMS Sync
     * page needs the same answer to say whose sign-in it will use before
     * anything is sent — and a second copy would drift from this one the first
     * time the ordering changed, which is a screen confidently naming the
     * wrong account.
     *
     * Ordered by name so the answer is stable: whichever row is named here is
     * the row the sync will actually sign in with.
     */
    public static function fallbackVendor(DmsSyncConfig $config): ?DmsVendorAccount
    {
        if ($config->authMode() !== DmsSyncConfig::AUTH_VENDOR_KEY || filled($config->dms_username)) {
            return null;
        }

        return DmsVendorAccount::where('config_id', $config->id)
            ->where('is_active', true)
            ->whereNotNull('username')
            ->orderBy('vendor_name')
            ->first();
    }

    public function hasLogin(): bool
    {
        return filled($this->username);
    }

    public function hasApiKey(): bool
    {
        return filled($this->apiKey);
    }
}
