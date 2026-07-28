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

        // Nepal Can Move vendor API. Same arrangement: one contract, a real
        // HTTP client here, a fake bound in tests.
        $this->app->bind(
            \App\Services\Ncm\NcmClient::class,
            \App\Services\Ncm\HttpNcmClient::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vendor::observe(VendorObserver::class);
    }
}
