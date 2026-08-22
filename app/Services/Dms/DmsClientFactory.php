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
        // Providers that publish a JSON API are read with the HTTP client
        // regardless of what the environment default is.
        if ($config !== null && $config->provider() === DmsProviders::PACKRS_TMS) {
            return $this->container->make(HttpDmsClient::class);
        }

        return $this->container->make(DmsClient::class);
    }
}
