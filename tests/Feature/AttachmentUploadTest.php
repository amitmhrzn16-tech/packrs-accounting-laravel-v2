<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * HTTP coverage for the attachment upload endpoint. Regression guard for the
 * private-disk migration: attachments are stored on the private `local` disk
 * with a null `url` (a signed URL is minted on read), so the `url` column
 * must be nullable — otherwise every upload 500s on a NOT NULL violation.
 */
class AttachmentUploadTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdminWithCompany(): array
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $user = User::create([
            'name' => 'Admin',
            'email' => 'up-admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'Upload Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $user->id,
        ]);

        CompanyUser::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'role' => 'company_admin',
        ]);

        return [$user, $company];
    }

    public function test_admin_can_upload_and_derive_company_from_cod_cashout(): void
    {
        [$user, $company] = $this->makeAdminWithCompany();

        $cashout = CodCashout::create([
            'company_id' => $company->id,
            'vendor_name' => 'Vendor',
            'date' => '2026-07-05',
            'collection_amount' => 100,
            'total_cod_payment' => 100,
            'cashout_amount' => 100,
            'payment_method' => 'cash',
            'reference_no' => 'R1',
            'status' => 'pending',
            'created_by' => $user->id,
        ]);

        Sanctum::actingAs($user);

        $res = $this->postJson('/api/upload', [
            'file' => UploadedFile::fake()->create('slip.pdf', 40, 'application/pdf'),
            'entity_type' => 'cod_cashouts',
            'entity_id' => $cashout->id,
        ]);

        $res->assertStatus(201);
        $res->assertJsonPath('attachment.entity_type', 'cod_cashouts');

        $attachment = Attachment::firstOrFail();
        $this->assertSame('local', $attachment->disk);
        $this->assertNull($attachment->url);
        // Company is derived from the attached entity for tenant scoping.
        $this->assertSame($company->id, $attachment->company_id);

        // The signed URL must actually SERVE the file (not fall through to the
        // SPA). Points at /api/files/... so the /{any} catch-all can't swallow
        // it the way it swallowed /storage/{path}.
        $url = $attachment->resolveDownloadUrl();
        $this->assertStringContainsString('/api/files/', $url);
        $this->assertStringContainsString('signature=', $url);

        $download = $this->get($url);
        $download->assertOk();
        $this->assertSame('application/pdf', $download->headers->get('content-type'));

        // Tampered/unsigned requests are rejected.
        $this->get('/api/files/' . $attachment->id)->assertStatus(403);
    }

    public function test_uploader_can_list_then_delete_their_attachment(): void
    {
        [$user, $company] = $this->makeAdminWithCompany();
        Sanctum::actingAs($user);

        $this->postJson('/api/upload', [
            'file' => UploadedFile::fake()->image('photo.jpg'),
            'entity_type' => 'daily_cash',
            'entity_id' => 'x-123',
        ])->assertStatus(201);

        $list = $this->getJson('/api/attachments?entity_type=daily_cash&entity_id=x-123');
        $list->assertOk();
        $id = $list->json('data.0.id');
        $this->assertNotNull($id);

        $this->deleteJson("/api/attachments/{$id}")->assertOk();
        $this->assertDatabaseCount('attachments', 0);
    }
}
