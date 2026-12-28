<?php

namespace App\Providers;

use App\Models\CodCashout;
use App\Models\DailyCollection;
use App\Models\DmsPackage;
use App\Models\ExchangeOrder;
use App\Models\Pickup;
use App\Models\Vendor;
use App\Observers\CodCashoutLedgerObserver;
use App\Observers\DmsPackageWebhookObserver;
use App\Observers\ExchangeOrderPortalObserver;
use App\Observers\IntegrationObserver;
use App\Observers\RiderAlertObserver;
use App\Observers\VendorObserver;
use App\Services\Dms\DmsClient;
use App\Services\Dms\DmsVendorClient;
use App\Services\Dms\FakeDmsClient;
use App\Services\Dms\HttpDmsClient;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Ncm\HttpNcmClient;
use App\Services\Ncm\NcmClient;
use App\Services\Ncm\PortalNcmClient;
use App\Support\IntegrationModules;
use App\Support\SargableDateFilters;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Date filters a date index can serve, in register() rather than boot()
        // so they exist before any provider can build a query — they need
        // nothing from the container, and a macro missing at the one call site
        // that runs first would be a hard error at a random moment. See the
        // class for why the rewrite is equivalent to the whereDate() it
        // replaces, for DATE and DATETIME columns alike.
        SargableDateFilters::register();

        // DMS sync talks to the external DMS through this contract; tests bind a fake.
        //
        // Both drivers now answer at vendor and package granularity
        // (DmsVendorClient), so which one is bound only changes how the data is
        // obtained, not what the sync can do with it.
        //
        // Scraping is the default because the live DMS is a server-rendered
        // CodeIgniter admin panel with no JSON API: defaulting to `http` would
        // make a fresh install fail against endpoints that don't exist, and
        // the fix would be an env var nobody knew to set. DMS_CLIENT=http opts
        // into the JSON client for a DMS that does expose one.
        $this->app->bind(
            DmsClient::class,
            fn () => match (config('services.dms.client')) {
                'http' => $this->app->make(HttpDmsClient::class),
                // Local demos and manual QA. Generates packages instead of
                // calling a DMS, and refuses to construct in production.
                'fake' => $this->app->make(FakeDmsClient::class),
                default => $this->app->make(ScrapingDmsClient::class),
            },
        );

        // Resolving the richer contract directly yields the same instance, so a
        // caller that needs package-level access doesn't have to type-check.
        $this->app->bind(
            DmsVendorClient::class,
            fn () => $this->app->make(DmsClient::class),
        );

        // Nepal Can Move. Same arrangement: one contract, a fake bound in tests.
        //
        // The portal client is the default because NCM's API has no bulk
        // order-list endpoint — only the vendor portal lists orders, so it is
        // the only thing that can answer "what happened last month". It
        // delegates per-id reads and the connection test to the API client.
        // NCM_CLIENT=http uses the API alone: per-id reads, no history.
        $this->app->bind(
            NcmClient::class,
            fn () => config('services.ncm.client') === 'http'
                ? $this->app->make(HttpNcmClient::class)
                : $this->app->make(PortalNcmClient::class),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vendor::observe(VendorObserver::class);

        // A completed COD cashout settles part of what the DMS sync says we owe
        // that vendor, so it has to land on the same ledger the statement is
        // built from — otherwise the balance only ever grows.
        CodCashout::observe(CodCashoutLedgerObserver::class);

        // A verified exchange is the vendor's goods coming back, so their own
        // portal should show it alongside the courier's record.
        ExchangeOrder::observe(ExchangeOrderPortalObserver::class);

        // A parcel moving is news the vendor's shop cannot get any other way —
        // its own ledger is stale from handover until it next polls us.
        DmsPackage::observe(DmsPackageWebhookObserver::class);

        // A rider hears about a new pickup or a rejected submission without
        // opening the page it is on.
        Pickup::observe(RiderAlertObserver::class);
        DailyCollection::observe(RiderAlertObserver::class);

        // Every model a connection can carry gets the same observer. Driven off
        // IntegrationModules so adding a module doesn't mean remembering to
        // come back here and wire it up.
        foreach (IntegrationModules::all() as $definition) {
            $definition['model']::observe(IntegrationObserver::class);
        }
    }
}
