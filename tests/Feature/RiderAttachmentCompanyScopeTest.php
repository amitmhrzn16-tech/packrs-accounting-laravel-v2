<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A rider's uploaded attachment must carry its company so admins can load it.
 * (Admins reach a staff-created attachment only via company_id — created_by_id
 * won't match.)
 */
class RiderAttachmentCompanyScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    private Staff $rider;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Attach Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);

        $this->rider = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Ravi Rider',
            'phone' => '9812345678',
            'position' => 'rider',
            'is_active' => true,
            'can_login' => true,
            'password' => 'RiderPass!234',
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_rider_can_upload_via_rider_route_and_admin_can_list_it(): void
    {
        $token = $this->rider->createToken('Packrs Mobile')->plainTextToken;

        // Rider uploads via the dedicated /rider/upload route (staff guard).
        // entity_id doesn't exist, exercising the staff-company fallback.
        $entityId = (string) Str::uuid();
        $upload = $this->withHeader('Authorization', "Bearer {$token}")
            ->post('/api/rider/upload', [
                'file' => UploadedFile::fake()->image('proof.jpg'),
                'entity_type' => 'daily_collections',
                'entity_id' => $entityId,
            ]);

        $upload->assertCreated();

        $attachment = Attachment::firstWhere('created_by_staff_id', $this->rider->id);
        $this->assertNotNull($attachment, 'Rider upload should succeed and create an attachment');
        $this->assertSame($this->company->id, $attachment->company_id);

        // Rider can list their own via the rider route.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/rider/attachments?entity_type=daily_collections&entity_id={$entityId}")
            ->assertOk();

        // Admin (a different actor, not the creator) can list it — proving the
        // company scope grants access. Use the admin's own bearer token to
        // override the rider token set earlier in this test.
        $adminToken = $this->admin->createToken('web')->plainTextToken;
        $list = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/attachments?entity_type=daily_collections&entity_id={$entityId}");
        $list->assertOk();
        $ids = collect($list->json('data'))->pluck('id')->all();
        $this->assertContains($attachment->id, $ids);
    }

    public function test_backfill_style_null_company_blocks_admin_before_fix(): void
    {
        // A legacy rider attachment saved with no company (pre-fix) is NOT
        // visible to the admin — this is the bug the fix + backfill address.
        $legacy = Attachment::create([
            'entity_type' => 'daily_collections',
            'entity_id' => (string) Str::uuid(),
            'company_id' => null,
            'disk' => 'local',
            'path' => 'attachments/legacy.jpg',
            'file_name' => 'legacy.jpg',
            'created_by_staff_id' => $this->rider->id,
        ]);

        $list = $this->actingAs($this->admin)
            ->getJson("/api/attachments?entity_type=daily_collections&entity_id={$legacy->entity_id}");
        $list->assertOk();
        $this->assertNotContains(
            $legacy->id,
            collect($list->json('data'))->pluck('id')->all(),
            'A null-company rider attachment should be hidden until backfilled',
        );
    }
}
