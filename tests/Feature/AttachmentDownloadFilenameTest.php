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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Attachment downloads must not 500 on awkward stored filenames. A "/" in the
 * name made Symfony's Content-Disposition builder throw; downloads now
 * sanitise the name with basename().
 */
class AttachmentDownloadFilenameTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('filenames')]
    public function test_download_serves_file_regardless_of_stored_name(string $fileName): void
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Storage::fake('local');

        $user = User::create([
            'name' => 'A', 'email' => uniqid('a').'@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'C', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);

        $att = Attachment::create([
            'entity_type' => 'x', 'entity_id' => '1', 'company_id' => $company->id,
            'disk' => 'local', 'path' => 'attachments/f.pdf',
            'file_name' => $fileName, 'file_type' => 'application/pdf', 'file_size' => 3,
            'created_by_id' => $user->id,
        ]);
        Storage::disk('local')->put('attachments/f.pdf', 'PDF');

        $this->get($att->resolveDownloadUrl())->assertOk();
    }

    public function test_missing_file_is_404_not_500(): void
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Storage::fake('local');

        $user = User::create([
            'name' => 'A', 'email' => 'miss@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'C', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);

        // Row points at a file that isn't on disk.
        $att = Attachment::create([
            'entity_type' => 'x', 'entity_id' => '1', 'company_id' => $company->id,
            'disk' => 'local', 'path' => 'attachments/gone.pdf',
            'file_name' => 'gone.pdf', 'file_type' => 'application/pdf', 'file_size' => 3,
            'created_by_id' => $user->id,
        ]);

        $this->get($att->resolveDownloadUrl())->assertNotFound();
    }

    public static function filenames(): array
    {
        return [
            'plain' => ['bill.pdf'],
            'with slash' => ['invoices/2026-07.pdf'],
            'with backslash' => ['folder\\doc.pdf'],
            'unicode' => ['बिल.pdf'],
        ];
    }
}
