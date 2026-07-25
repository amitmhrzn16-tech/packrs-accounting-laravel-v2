<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The attachments library collapses identical files (same content_hash) into a
 * single entry that lists every linked record and sums their amounts.
 */
class AttachmentLibraryTest extends TestCase
{
    use RefreshDatabase;

    public function test_identical_image_across_entries_is_one_entry_with_summed_amount(): void
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $user = User::create([
            'name' => 'Admin', 'email' => 'lib@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'Lib Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);

        $t1 = Transaction::create(['company_id' => $company->id, 'type' => 'expense', 'amount' => 500, 'date' => '2026-07-10', 'status' => 'approved', 'payment_method' => 'cash', 'particulars' => 'fuel', 'created_by_id' => $user->id]);
        $t2 = Transaction::create(['company_id' => $company->id, 'type' => 'expense', 'amount' => 300, 'date' => '2026-07-11', 'status' => 'approved', 'payment_method' => 'cash', 'particulars' => 'fuel', 'created_by_id' => $user->id]);

        // Same receipt image (same hash) attached to both transactions.
        $sharedHash = str_repeat('a', 64);
        foreach ([$t1, $t2] as $t) {
            Attachment::create([
                'entity_type' => 'transactions', 'entity_id' => $t->id, 'company_id' => $company->id,
                'disk' => 'local', 'path' => 'attachments/shared.jpg',
                'file_name' => 'receipt.jpg', 'file_type' => 'image/jpeg', 'file_size' => 10,
                'content_hash' => $sharedHash, 'created_by_id' => $user->id,
            ]);
        }
        // A different file on t1 only.
        Attachment::create([
            'entity_type' => 'transactions', 'entity_id' => $t1->id, 'company_id' => $company->id,
            'disk' => 'local', 'path' => 'attachments/other.pdf',
            'file_name' => 'other.pdf', 'file_type' => 'application/pdf', 'file_size' => 5,
            'content_hash' => str_repeat('b', 64), 'created_by_id' => $user->id,
        ]);

        Sanctum::actingAs($user);
        $res = $this->getJson("/api/companies/{$company->id}/attachments/library");
        $res->assertOk();

        // Two unique files (the shared image + the pdf), three linked entries total.
        $res->assertJsonPath('totals.unique_files', 2);
        $res->assertJsonPath('totals.linked_entries', 3);

        $shared = collect($res->json('data'))->firstWhere('file_name', 'receipt.jpg');
        $this->assertNotNull($shared);
        $this->assertSame(2, $shared['link_count']);
        $this->assertEqualsWithDelta(800, $shared['total_amount'], 0.01); // 500 + 300
        $this->assertTrue($shared['is_image']);
        $this->assertSame('Transaction', $shared['links'][0]['module']);
    }
}
