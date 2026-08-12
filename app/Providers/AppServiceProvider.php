<?php

namespace App\Providers;

use App\Models\Vendor;
use App\Observers\VendorObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // DMS sync talks to the external DMS through this contract; tests bind a fake.
        //
        // The live DMS is a server-rendered CodeIgniter admin panel with no JSON
        // API, so the default driver logs in through the form and reads the
        // Deliveries table. HttpDmsClient stays available for a DMS that does
        // expose JSON — set DMS_CLIENT=http to use it.
        $this->app->bind(
            \App\Services\Dms\DmsClient::class,
            fn () => config('services.dms.client') === 'http'
                ? $this->app->make(\App\Services\Dms\HttpDmsClient::class)
                : $this->app->make(\App\Services\Dms\ScrapingDmsClient::class),
        );

        // Nepal Can Move. Same arrangement: one contract, a fake bound in tests.
        //
        // The portal client is the default because NCM's API has no bulk
        // order-list endpoint — only the vendor portal lists orders, so it is
        // the only thing that can answer "what happened last month". It
        // delegates per-id reads and the connection test to the API client.
        // NCM_CLIENT=http uses the API alone: per-id reads, no history.
        $this->app->bind(
            \App\Services\Ncm\NcmClient::class,
            fn () => config('services.ncm.client') === 'http'
                ? $this->app->make(\App\Services\Ncm\HttpNcmClient::class)
                : $this->app->make(\App\Services\Ncm\PortalNcmClient::class),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vendor::observe(VendorObserver::class);

        // Every model a connection can carry gets the same observer. Driven off
        // IntegrationModules so adding a module doesn't mean remembering to
        // come back here and wire it up.
        foreach (\App\Support\IntegrationModules::all() as $definition) {
            $definition['model']::observe(\App\Observers\IntegrationObserver::class);
        }
    }
}
