<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The strict app CSP breaks the browser's built-in PDF/image viewer, so raw
 * attachment downloads must not carry it — while other API responses keep it.
 */
class AttachmentCspTest extends TestCase
{
    use RefreshDatabase;

    public function test_download_drops_csp_but_other_api_keeps_it_in_production(): void
    {
        Storage::fake('local');
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $user = User::create([
            'name' => 'A', 'email' => 'csp@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'CSP Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);

        $att = Attachment::create([
            'entity_type' => 'cod_cashouts', 'entity_id' => 'x', 'company_id' => $company->id,
            'disk' => 'local', 'path' => 'attachments/x.pdf',
            'file_name' => 'x.pdf', 'file_type' => 'application/pdf', 'file_size' => 3,
            'created_by_id' => $user->id,
        ]);
        Storage::disk('local')->put('attachments/x.pdf', 'PDF');

        // Only the header logic is production-gated; flip env now that the DB
        // (which would prompt for confirmation in production) is set up.
        $this->app['env'] = 'production';

        // The signed file download must have NO CSP (so the viewer can render).
        $download = $this->get($att->resolveDownloadUrl());
        $download->assertOk();
        $this->assertNull($download->headers->get('Content-Security-Policy'));

        // A regular (200) API response still carries the CSP.
        Sanctum::actingAs($user);
        $api = $this->getJson('/api/auth/me');
        $api->assertOk();
        $this->assertNotNull($api->headers->get('Content-Security-Policy'));
    }
}
