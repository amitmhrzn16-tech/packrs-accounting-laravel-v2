<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use App\Models\Vendor;
use App\Services\MarketingCodSync;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Locks in the outbound COD-cashout push to the marketing site
 * (MarketingCodSync, driven by the marketing:sync-cod-cashouts cron).
 *
 * Contract: no-op until MARKETING_SYNC_URL is set; once set, POST new/changed
 * rows enriched with the vendor's phone, and mark them synced WITHOUT bumping
 * updated_at (so they don't re-send forever).
 */
class MarketingCodSyncTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class]);

        $this->user = User::create([
            'name' => 'Sync Tester',
            'email' => 'sync-tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Sync Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);
    }

    private function makeCashout(string $vendorName, string $reference): CodCashout
    {
        return CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => $vendorName,
            'date' => '2026-05-01',
            'collection_amount' => 10_000,
            'cashout_amount' => 9_300,
            'commission' => 500,
            'inside_valley_charges' => 100,
            'reference_no' => $reference,
            'payment_method' => 'bank',
            'status' => 'completed',
            'created_by' => $this->user->id,
        ]);
    }

    public function test_no_op_and_leaves_rows_unmarked_when_url_unset(): void
    {
        config(['app.marketing_sync_url' => '']);
        Http::fake();
        $this->makeCashout('Acme Vendor', 'COD-A');

        $result = app(MarketingCodSync::class)->run();

        Http::assertNothingSent();
        $this->assertFalse($result['configured']);
        $this->assertSame(1, $result['found']);
        $this->assertSame(0, $result['sent']);
        $this->assertNull(CodCashout::first()->marketing_synced_at, 'Row must stay queued until a URL exists.');
    }

    public function test_pushes_pending_rows_with_vendor_phone_and_marks_synced(): void
    {
        config([
            'app.marketing_sync_url' => 'https://marketing.test/webhook',
            'app.marketing_sync_secret' => 'shh',
        ]);
        Http::fake(['marketing.test/*' => Http::response(['ok' => true], 200)]);

        Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Acme Vendor',
            'phone' => '9800000000',
            'created_by' => $this->user->id,
        ]);
        $this->makeCashout('Acme Vendor', 'COD-A');

        $result = app(MarketingCodSync::class)->run();

        $this->assertSame(1, $result['sent']);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://marketing.test/webhook'
                && $request->hasHeader('Authorization', 'Bearer shh')
                && $request['cod_cashouts'][0]['vendor_name'] === 'Acme Vendor'
                && $request['cod_cashouts'][0]['vendor_phone'] === '9800000000'
                && $request['cod_cashouts'][0]['reference_no'] === 'COD-A'
                && (float) $request['cod_cashouts'][0]['total_charges'] === 600.0; // 500 + 100
        });
        $this->assertNotNull(CodCashout::first()->marketing_synced_at);
    }

    public function test_synced_row_is_not_resent_until_changed(): void
    {
        config(['app.marketing_sync_url' => 'https://marketing.test/webhook']);
        Http::fake(['marketing.test/*' => Http::response(['ok' => true], 200)]);
        $cashout = $this->makeCashout('Acme Vendor', 'COD-A');

        app(MarketingCodSync::class)->run();
        $this->assertSame(0, app(MarketingCodSync::class)->run()['found'], 'Already-synced row must not re-queue.');

        // A real edit bumps updated_at past marketing_synced_at → re-syncs.
        sleep(1);
        $cashout->update(['cashout_amount' => 9_000]);
        $this->assertSame(1, app(MarketingCodSync::class)->run()['sent']);
    }

    public function test_failed_response_does_not_mark_synced(): void
    {
        config(['app.marketing_sync_url' => 'https://marketing.test/webhook']);
        Http::fake(['marketing.test/*' => Http::response('boom', 500)]);
        $this->makeCashout('Acme Vendor', 'COD-A');

        $result = app(MarketingCodSync::class)->run();

        $this->assertSame(0, $result['sent']);
        $this->assertNull(CodCashout::first()->marketing_synced_at, 'A failed push must leave the row queued for retry.');
    }
}
