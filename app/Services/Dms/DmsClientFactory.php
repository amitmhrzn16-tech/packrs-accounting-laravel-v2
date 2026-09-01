<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;
use Illuminate\Contracts\Container\Container;

/**
 * Picks the right client for one company's configuration.
 *
 * The binding in AppServiceProvider is a single env var for the whole install,
 * which was fine while every company pointed at the same kind of DMS. It stops
 * being fine the moment one company scrapes a legacy portal and another talks
 * to a system with a real JSON API — one setting cannot be both, and whichever
 * it is, half the companies break.
 *
 * A provider knows which client it needs, so the choice belongs with the
 * company's config rather than in the environment. An unknown or custom
 * provider falls through to the env-bound default, so every existing install
 * keeps behaving exactly as it does now.
 */
final class DmsClientFactory
{
    public function __construct(private readonly Container $container) {}

    public function for(?DmsSyncConfig $config): DmsClient
    {
        /*
         * Where it points beats what it claims.
         *
         * The panel serves HTML login forms and HTML reports, so handing one to
         * the JSON client is not a preference that might work out — it is a
         * guaranteed failure, and a misleading one: the 404 names a path, so it
         * reads as a wrong path or a wrong base URL and people go and edit the
         * fields that were right. That is how a connection carrying `/dmsadmin`
         * paths ended up asking the panel for `/dmsadmin/vendor/lists`.
         *
         * So the panel only disqualifies the JSON client; it does not name a
         * replacement. Such a connection falls through to the bound default,
         * which is the scraper, and stays overridable in the container the way
         * every other connection is.
         *
         * The escape hatch is unchanged and obvious: a connection that wants
         * the JSON client points somewhere that is not the panel.
         */
        $panel = $config?->usesAdminPanel() ?? false;

        // What the connection says, next. The two transports have nothing in
        // common — one posts to an endpoint and reads JSON, the other fetches a
        // login form and parses tables — and a connection given API paths but
        // no recognised provider used to fall through to the scraper, which
        // asked `/api/login` for a login form and got a 404.
        if ($config?->driver === DmsSyncConfig::DRIVER_API && ! $panel) {
            return $this->container->make(HttpDmsClient::class);
        }

        if ($config?->driver === DmsSyncConfig::DRIVER_SCRAPE) {
            return $this->container->make(ScrapingDmsClient::class);
        }

        // Providers that publish a JSON API are read with the HTTP client
        // regardless of what the environment default is.
        if ($config !== null && ! $panel && $config->provider() === DmsProviders::PACKRS_TMS) {
            return $this->container->make(HttpDmsClient::class);
        }

        return $this->container->make(DmsClient::class);
    }
}
