<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The citizenship number and permanent address on a staff record.
 *
 * Added because the employment agreement needs them and nothing else in the app
 * did: it prints the citizenship number twice — in the parties clause and again
 * above the employee's signature — and distinguishes a current address from a
 * permanent one. Without them the document builder left both blank and whoever
 * drew up a contract looked the number up on paper each time.
 *
 * `address` keeps its meaning as the current one, which is what it has always
 * held and what the agreement's "Current Address" is filled from.
 */
class StaffIdentityFieldsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'staff-identity@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'staff', 'payroll'], $this->admin,
        );
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'staff'],
            ['enabled' => true],
        );
    }

    public function test_both_fields_are_saved_on_create(): void
    {
        $id = $this->actingAs($this->admin)
            ->postJson("{$this->base}/staff", [
                'name' => 'Aashra Dangol',
                'position' => 'Accountant',
                'citizenship_no' => '27-01-77-00986',
                'address' => 'Handigaun, Kathmandu',
                'permanent_address' => 'Naxal, Kathmandu',
            ])
            ->assertCreated()
            ->json('id');

        $staff = Staff::findOrFail($id);
        $this->assertSame('27-01-77-00986', $staff->citizenship_no);
        $this->assertSame('Handigaun, Kathmandu', $staff->address);
        $this->assertSame('Naxal, Kathmandu', $staff->permanent_address);
    }

    public function test_both_fields_can_be_edited(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Aashra Dangol',
            'position' => 'Accountant',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)
            ->putJson("{$this->base}/staff/{$staff->id}", [
                'citizenship_no' => '23017700171',
                'permanent_address' => 'Rasuwa',
            ])
            ->assertOk();

        $staff->refresh();
        $this->assertSame('23017700171', $staff->citizenship_no);
        $this->assertSame('Rasuwa', $staff->permanent_address);
    }

    /** Neither is required: most of the payroll predates them. */
    public function test_neither_field_is_required(): void
    {
        $this->actingAs($this->admin)
            ->postJson("{$this->base}/staff", ['name' => 'Someone', 'position' => 'Delivery Rider'])
            ->assertCreated();
    }

    /** They are returned when a record is read back. */
    public function test_they_come_back_on_the_record(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Aashra Dangol',
            'position' => 'Accountant',
            'citizenship_no' => '27-01-77-00986',
            'permanent_address' => 'Naxal, Kathmandu',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $row = $this->actingAs($this->admin)
            ->getJson("{$this->base}/staff")
            ->assertOk()
            ->json('data.0');

        $this->assertSame('27-01-77-00986', $row['citizenship_no']);
        $this->assertSame('Naxal, Kathmandu', $row['permanent_address']);
    }

    /** The import template carries them, so a bulk load can bring them in. */
    public function test_the_import_template_includes_them(): void
    {
        $csv = $this->actingAs($this->admin)
            ->get("{$this->base}/staff/import/template")
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('citizenship_no', $csv);
        $this->assertStringContainsString('permanent_address', $csv);
    }
}
