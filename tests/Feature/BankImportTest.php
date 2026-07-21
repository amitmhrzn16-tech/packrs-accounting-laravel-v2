<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * End-to-end coverage for POST /companies/{id}/bank-reconciliation/import.
 *
 * Regression targets:
 *   1. Excel branch was a no-op stub — every xlsx upload silently imported
 *      0 rows.
 *   2. `bank_account_id` was validated but never persisted, so the per-
 *      account filter on the reconciliation tab returned nothing.
 *   3. Header row was assumed to be row 1 — bank statements with title /
 *      account-info rows above the table dropped to 0 imports.
 *   4. Password-protected OOXML files (Nepali banks ship these by default)
 *      passed validation but PhpSpreadsheet silently couldn't read them.
 */
class BankImportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;
    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Importer',
            'email' => 'bank-importer@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Bank Import',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        app(CompanyProvisioningService::class)->provision(
            $this->company,
            'logistics',
            ['banking'],
            $this->user,
        );
        $this->user->assignRole('Owner');

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        $this->bank = BankAccount::create([
            'company_id' => $this->company->id,
            'account_name' => 'Main Checking',
            'account_number' => '1234567890',
            'bank_name' => 'NIC Asia Bank',
            'account_type' => 'checking',
            'opening_balance' => '0',
        ]);
    }

    public function test_csv_round_trips_three_rows_with_bank_account_linkage(): void
    {
        $this->actingAs($this->user);

        $csv = "date,description,debit,credit,balance\n"
            . "2026-06-01,Opening Deposit,0,1000,1000\n"
            . "2026-06-02,ATM Withdrawal,200,0,800\n"
            . "2026-06-03,Salary,0,5000,5800\n";

        $resp = $this->post(
            "/api/companies/{$this->company->id}/bank-reconciliation/import",
            [
                'file' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
                'bank_account_id' => $this->bank->id,
            ],
            ['Accept' => 'application/json'],
        );

        $resp->assertStatus(201)
            ->assertJsonPath('transaction_count', 3)
            ->assertJsonPath('errors', []);

        $txns = BankTransaction::where('company_id', $this->company->id)
            ->orderBy('date')
            ->get();
        $this->assertCount(3, $txns);
        // bank_account_id linkage — the entire point of PR #63.
        $this->assertSame($this->bank->id, (string) $txns[0]->bank_account_id);
        $this->assertSame('2026-06-01', $txns[0]->date->toDateString());
        $this->assertEquals(1000, (float) $txns[0]->credit);
        $this->assertEquals(200, (float) $txns[1]->debit);
    }

    public function test_header_row_autodetect_skips_bank_title_block(): void
    {
        $this->actingAs($this->user);

        // Mimic a real bank export: 4 metadata rows before the header.
        // Laxmi Sunrise format observed in prod is ~18 rows of header
        // junk; see test_header_row_autodetect_handles_18_row_preamble.
        $csv = "NIC ASIA BANK,,,,\n"
            . "Account: 1234567890,,,,\n"
            . "Period: 2026-06-01 to 2026-06-30,,,,\n"
            . ",,,,\n"
            . "Date,Narration,Withdrawal,Deposit,Balance\n"
            . "2026-06-01,Opening,0,1000,1000\n"
            . "2026-06-02,POS Spend,250,0,750\n";

        $resp = $this->post(
            "/api/companies/{$this->company->id}/bank-reconciliation/import",
            [
                'file' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
                'bank_account_id' => $this->bank->id,
            ],
            ['Accept' => 'application/json'],
        );

        $resp->assertStatus(201)
            ->assertJsonPath('transaction_count', 2)
            // Header was on the 5th row (1-based).
            ->assertJsonPath('header_row', 5);

        $txns = BankTransaction::where('company_id', $this->company->id)
            ->orderBy('date')
            ->get();
        // Synonym mapping: Withdrawal→debit, Deposit→credit, Narration→description.
        $this->assertEquals(0, (float) $txns[0]->debit);
        $this->assertEquals(1000, (float) $txns[0]->credit);
        $this->assertSame('Opening', $txns[0]->description);
        $this->assertEquals(250, (float) $txns[1]->debit);
    }

    public function test_header_row_autodetect_handles_18_row_preamble(): void
    {
        // Regression: Laxmi Sunrise xlsx exports prefix the table with
        // ~18 rows of branding + account metadata + a blank
        // "Account Activity" separator before the column header. The
        // 15-row autodetect window missed it; widening to 50 fixes it.
        $this->actingAs($this->user);

        $preamble = '';
        for ($i = 0; $i < 17; $i++) {
            $preamble .= "Laxmi Sunrise Bank Account Statement row $i,,,,,\n";
        }
        $csv = $preamble
            . "Date,Value Date,Description,Debit Amount,Credit Amount,Balance\n"
            . "2026-06-01,2026-06-01,FPQR-1,0,4230.00,144674.59\n"
            . "2026-06-02,2026-06-02,FPQR-2,0,3780.00,148454.59\n";

        $resp = $this->post(
            "/api/companies/{$this->company->id}/bank-reconciliation/import",
            [
                'file' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
                'bank_account_id' => $this->bank->id,
            ],
            ['Accept' => 'application/json'],
        );

        $resp->assertStatus(201)
            ->assertJsonPath('transaction_count', 2)
            ->assertJsonPath('header_row', 18); // 1-based

        $txns = BankTransaction::where('company_id', $this->company->id)
            ->orderBy('date')
            ->get();
        $this->assertEqualsWithDelta(4230, (float) $txns[0]->credit, 0.01);
        $this->assertEqualsWithDelta(144674.59, (float) $txns[0]->balance, 0.01);
    }

    public function test_xlsx_round_trip_handles_excel_serial_dates(): void
    {
        $this->actingAs($this->user);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            ['Date', 'Description', 'Debit', 'Credit', 'Balance'],
            // 45809 == 2025-06-01 in Excel serial. Stored as numeric.
            [45809, 'Opening', 0, 1000, 1000],
            [45810, 'ATM', 200, 0, 800],
        ], null, 'A1');

        $tmp = tempnam(sys_get_temp_dir(), 'bank') . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tmp);
        $bytes = file_get_contents($tmp);
        unlink($tmp);

        $resp = $this->post(
            "/api/companies/{$this->company->id}/bank-reconciliation/import",
            [
                'file' => UploadedFile::fake()->createWithContent('statement.xlsx', $bytes),
                'bank_account_id' => $this->bank->id,
            ],
            ['Accept' => 'application/json'],
        );

        $resp->assertStatus(201)->assertJsonPath('transaction_count', 2);

        $txns = BankTransaction::where('company_id', $this->company->id)
            ->orderBy('date')
            ->get();
        $this->assertSame('2025-06-01', $txns[0]->date->toDateString());
        $this->assertEquals(1000, (float) $txns[0]->credit);
    }

    public function test_rows_with_unparseable_dates_are_reported_not_silently_dropped(): void
    {
        $this->actingAs($this->user);

        $csv = "date,description,debit,credit,balance\n"
            . "2026-06-01,Good,0,1000,1000\n"
            . "not-a-date,Bad,100,0,900\n"
            . "2026-06-03,Also Good,50,0,850\n";

        $resp = $this->post(
            "/api/companies/{$this->company->id}/bank-reconciliation/import",
            [
                'file' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
                'bank_account_id' => $this->bank->id,
            ],
            ['Accept' => 'application/json'],
        );

        $resp->assertStatus(201)
            ->assertJsonPath('transaction_count', 2)
            ->assertJsonStructure(['errors' => [['row', 'reason']]]);

        $body = $resp->json();
        $this->assertCount(1, $body['errors']);
        $this->assertSame(3, $body['errors'][0]['row']); // human-readable 1-based row
        $this->assertStringContainsString('date', strtolower($body['errors'][0]['reason']));
    }

    public function test_file_without_recognizable_headers_returns_clear_422(): void
    {
        $this->actingAs($this->user);

        $csv = "foo,bar,baz\n1,2,3\n4,5,6\n";

        $resp = $this->post(
            "/api/companies/{$this->company->id}/bank-reconciliation/import",
            [
                'file' => UploadedFile::fake()->createWithContent('garbage.csv', $csv),
                'bank_account_id' => $this->bank->id,
            ],
            ['Accept' => 'application/json'],
        );

        $resp->assertStatus(422)
            ->assertJsonPath('error_code', 'NO_HEADER_DETECTED');

        $this->assertSame(
            0,
            BankTransaction::where('company_id', $this->company->id)->count()
        );
    }

    public function test_password_protected_ooxml_is_rejected_with_clear_error(): void
    {
        $this->actingAs($this->user);

        // Hand-craft the OLE2 magic + the UTF-16LE "EncryptedPackage" stream
        // name marker that real password-protected xlsx files carry. We
        // can't generate a fully valid encrypted xlsx from PhpSpreadsheet,
        // but the sniffer only inspects the magic + marker.
        $payload = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"
            . str_repeat("\x00", 256)
            . mb_convert_encoding('EncryptedPackage', 'UTF-16LE', 'UTF-8')
            . str_repeat("\x00", 1024);

        $resp = $this->post(
            "/api/companies/{$this->company->id}/bank-reconciliation/import",
            [
                'file' => UploadedFile::fake()->createWithContent('encrypted.xlsx', $payload),
                'bank_account_id' => $this->bank->id,
            ],
            ['Accept' => 'application/json'],
        );

        $resp->assertStatus(422)
            ->assertJsonPath('error_code', 'ENCRYPTED_FILE');

        $this->assertSame(
            0,
            BankTransaction::where('company_id', $this->company->id)->count()
        );
    }
}
