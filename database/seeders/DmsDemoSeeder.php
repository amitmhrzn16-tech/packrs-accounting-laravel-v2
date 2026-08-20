<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DailyCollection;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\Staff;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Local demo scaffolding for the DMS vendor/package sync.
 *
 * Creates the company, riders, DMS config and vendor accounts that
 * {@see \App\Services\Dms\FakeDmsClient} generates packages against, so
 * `php artisan dms:sync` has something real to write into. It seeds only the
 * inputs — packages, ledgers and postings all come out of the normal sync,
 * which is the point: the demo exercises the real pipeline.
 *
 * Idempotent, so re-running it is safe.
 *
 *   DMS_CLIENT=fake php artisan db:seed --class=DmsDemoSeeder
 *   DMS_CLIENT=fake php artisan dms:sync --days=7 --force
 */
class DmsDemoSeeder extends Seeder
{
    /** Must match FakeDmsClient::RIDERS for the reconciliation to line up. */
    private const RIDERS = ['Ram Bahadur', 'Sita Gurung', 'Bikash Tamang'];

    /** Must match FakeDmsClient::VENDORS. Rate is our commission on their COD. */
    private const VENDORS = [
        ['ref' => 'V-1001', 'name' => 'Girliyapa Clothing', 'rate' => 0.05],
        ['ref' => 'V-1002', 'name' => 'Amit Store', 'rate' => 0.03],
        ['ref' => 'V-1003', 'name' => 'Himalayan Organics', 'rate' => 0.025],
        // Deliberately no rate: shows a vendor whose full COD stays payable.
        ['ref' => 'V-1004', 'name' => 'Kathmandu Kicks', 'rate' => null],
    ];

    public function run(): void
    {
        $user = User::firstWhere('email', 'dms-demo@packrs.test') ?? User::create([
            'name' => 'DMS Demo Owner',
            'email' => 'dms-demo@packrs.test',
            'password_hash' => Hash::make('DemoPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $company = Company::firstWhere('name', 'Packrs DMS Demo') ?? Company::create([
            'name' => 'Packrs DMS Demo',
            'legal_name' => 'Packrs Courier Pvt Ltd',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $user->id,
        ]);

        CompanyUser::firstOrCreate(
            ['company_id' => $company->id, 'user_id' => $user->id],
            ['role' => 'company_admin'],
        );

        // The API routes are gated on the module being switched on for the
        // company, so without these rows every endpoint answers 404.
        foreach (['dms_sync', 'cod_cashout', 'vendors', 'daily_cash', 'transactions'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $company->id, 'module_key' => $module],
                ['enabled' => true, 'enabled_at' => now(), 'enabled_by' => $user->id],
            );
        }

        $category = Category::firstOrCreate([
            'company_id' => $company->id,
            'name' => 'DMS delivery commission',
            'type' => 'income',
        ]);

        $config = DmsSyncConfig::updateOrCreate(
            ['company_id' => $company->id],
            [
                'dms_base_url' => 'https://dms.demo.invalid',
                'dms_username' => 'demo',
                'dms_password' => 'demo-secret',
                'auth_mode' => DmsSyncConfig::AUTH_MASTER,
                'branch_id' => '1',
                'branch_name' => 'Head Office',
                'sync_enabled' => true,
                // On, so the demo shows commission reaching the books.
                'post_transactions' => true,
                'cod_category_id' => $category->id,
            ],
        );

        foreach (self::VENDORS as $v) {
            // An in-app vendor to map onto, so the mapping column isn't empty.
            $vendor = Vendor::firstOrCreate(
                ['company_id' => $company->id, 'name' => $v['name']],
                ['is_active' => true, 'created_by' => $user->id],
            );

            DmsVendorAccount::updateOrCreate(
                ['config_id' => $config->id, 'dms_vendor_ref' => $v['ref']],
                [
                    'company_id' => $company->id,
                    'vendor_name' => $v['name'],
                    'vendor_id' => $vendor->id,
                    'cashout_vendor_name' => $v['name'],
                    'commission_rate' => $v['rate'],
                    'is_active' => true,
                ],
            );
        }

        // Riders, and what each submitted yesterday. The amounts are
        // intentionally not derived from the fake packages — the point of the
        // reconciliation is to show matched / short / over side by side.
        $yesterday = now()->subDay()->toDateString();
        foreach (self::RIDERS as $i => $name) {
            $staff = Staff::firstOrCreate(
                ['company_id' => $company->id, 'name' => $name],
                ['position' => 'rider', 'is_active' => true, 'created_by' => $user->id],
            );

            DailyCollection::updateOrCreate(
                ['company_id' => $company->id, 'staff_id' => $staff->id, 'date' => $yesterday],
                [
                    'cash_in' => [12000, 8000, 15000][$i],
                    'fonepay_in' => [3000, 1500, 0][$i],
                    'status' => 'pending',
                ],
            );
        }

        // A settled cashout, so a vendor statement shows the balance coming
        // back down rather than only ever growing.
        CodCashout::firstOrCreate(
            [
                'company_id' => $company->id,
                'vendor_name' => 'Girliyapa Clothing',
                'reference_no' => 'DEMO-CASHOUT-001',
            ],
            [
                'date' => now()->subDays(2)->toDateString(),
                'total_cod_payment' => 15000,
                'payment_method' => 'bank',
                'status' => 'completed',
                'description' => 'Demo settlement',
                'created_by' => $user->id,
            ],
        );

        $this->command?->info("DMS demo company: {$company->name} ({$company->id})");
        $this->command?->info('Login: dms-demo@packrs.test / DemoPass!234');
        $this->command?->info('Now run: DMS_CLIENT=fake php artisan dms:sync --days=7 --force');
    }
}
