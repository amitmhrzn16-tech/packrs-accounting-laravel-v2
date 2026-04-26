<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * End-to-end smoke test for POST /companies/{id}/vendors/import.
 *
 * Regression target: phpoffice/phpspreadsheet was once present in
 * composer.lock but absent from vendor/, which made every upload return
 * "Class PhpOffice\PhpSpreadsheet\IOFactory not found" with no other
 * surface signal — the UI just showed "Import failed". Any test that
 * exercises SpreadsheetImporter::parse() end-to-end will fail loudly if
 * that package goes missing again, so this test is intentionally a
 * happy-path round-trip rather than a unit test of validation logic.
 */
class VendorImportSmokeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Importer',
            'email' => 'importer@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Vendor Import Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        // VendorController re-checks hasCompanyAccess() at the controller
        // layer, so the super_admin still needs an explicit company_users row.
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);
    }

    public function test_csv_import_round_trips_three_rows(): void
    {
        $this->actingAs($this->user);

        $csv = "name,vendor_type,phone,email\n"
            . "Smoke Vendor A,vendor,+977-1-1111111,a@example.test\n"
            . "Smoke Vendor B,vendor,+977-1-2222222,b@example.test\n"
            . "Smoke Client C,client,+977-1-3333333,c@example.test\n";

        $file = UploadedFile::fake()->createWithContent('vendors.csv', $csv);

        $resp = $this->post(
            "/api/companies/{$this->company->id}/vendors/import",
            ['file' => $file],
            ['Accept' => 'application/json'],
        );

        $resp->assertOk()
            ->assertJsonPath('created', 3)
            ->assertJsonPath('skipped', 0)
            ->assertJsonPath('errors', []);

        $this->assertSame(3, Vendor::where('company_id', $this->company->id)->count());

        $names = Vendor::where('company_id', $this->company->id)
            ->orderBy('name')
            ->pluck('name')
            ->all();
        $this->assertSame(
            ['Smoke Client C', 'Smoke Vendor A', 'Smoke Vendor B'],
            $names,
        );

        $client = Vendor::where('company_id', $this->company->id)
            ->where('name', 'Smoke Client C')
            ->first();
        $this->assertSame('client', $client->vendor_type);
        $this->assertSame('+977-1-3333333', $client->phone);
        $this->assertSame('c@example.test', $client->email);
        $this->assertTrue((bool) $client->is_active);
        $this->assertSame($this->user->id, $client->created_by);
    }

    public function test_reimporting_same_file_skips_duplicates(): void
    {
        $this->actingAs($this->user);

        $csv = "name,vendor_type,phone,email\n"
            . "Smoke Vendor A,vendor,+977-1-1111111,a@example.test\n"
            . "Smoke Vendor B,vendor,+977-1-2222222,b@example.test\n";

        $first = UploadedFile::fake()->createWithContent('vendors.csv', $csv);
        $this->post(
            "/api/companies/{$this->company->id}/vendors/import",
            ['file' => $first],
            ['Accept' => 'application/json'],
        )->assertOk()->assertJsonPath('created', 2);

        // Re-upload the exact same file plus one new row — only the new row
        // should land, the two existing rows must be reported as duplicates.
        $csv2 = $csv . "Smoke Vendor C,vendor,+977-1-3333333,c@example.test\n";
        $second = UploadedFile::fake()->createWithContent('vendors.csv', $csv2);

        $this->post(
            "/api/companies/{$this->company->id}/vendors/import",
            ['file' => $second],
            ['Accept' => 'application/json'],
        )->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('duplicates', 2);

        $this->assertSame(3, Vendor::where('company_id', $this->company->id)->count());
    }

    public function test_duplicate_rows_within_same_file_are_collapsed(): void
    {
        $this->actingAs($this->user);

        // Same name+phone repeated three times in one upload — should land once.
        $csv = "name,vendor_type,phone,email\n"
            . "Smoke Vendor A,vendor,+977-1-1111111,a@example.test\n"
            . "Smoke Vendor A,vendor,+977-1-1111111,a@example.test\n"
            . "Smoke Vendor A,vendor,+977-1-1111111,a@example.test\n";

        $file = UploadedFile::fake()->createWithContent('vendors.csv', $csv);

        $this->post(
            "/api/companies/{$this->company->id}/vendors/import",
            ['file' => $file],
            ['Accept' => 'application/json'],
        )->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('duplicates', 2);

        $this->assertSame(1, Vendor::where('company_id', $this->company->id)->count());
    }

    public function test_missing_name_column_is_rejected(): void
    {
        $this->actingAs($this->user);

        // Header row with no `name` column — should 422 with a clear message,
        // not crash the importer.
        $csv = "vendor_type,phone\n"
            . "vendor,+977-1-9999999\n";

        $file = UploadedFile::fake()->createWithContent('vendors.csv', $csv);

        $this->post(
            "/api/companies/{$this->company->id}/vendors/import",
            ['file' => $file],
            ['Accept' => 'application/json'],
        )->assertStatus(422)
          ->assertJsonFragment(['message' => 'Missing required "name" column. Headers found: vendor_type, phone']);

        $this->assertSame(0, Vendor::where('company_id', $this->company->id)->count());
    }
}
