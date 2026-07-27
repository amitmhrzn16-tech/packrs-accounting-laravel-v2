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
        $this->app->bind(
            \App\Services\Dms\DmsClient::class,
            \App\Services\Dms\HttpDmsClient::class,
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
