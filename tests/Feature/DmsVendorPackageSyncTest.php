<?php

namespace Tests\Feature;

use App\Models\CashoutInvoiceSetting;
use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncedTransaction;
use App\Models\DmsSyncLog;
use App\Models\DmsVendorAccount;
use App\Models\DmsVendorLedgerEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Dms\DmsClient;
use App\Services\Dms\DmsPackageRecord;
use App\Services\Dms\DmsPackageSyncService;
use App\Services\Dms\DmsSyncService;
use App\Services\Dms\DmsVendorClient;
use App\Services\Dms\DmsVendorRecord;
use App\Services\Dms\VendorName;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The vendor/package half of the sync: packages land as rows, delivered COD
 * becomes a vendor payable, commission is the only thing that reaches the
 * books, and re-running a date doesn't double anything.
 */
class DmsVendorPackageSyncTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private DmsSyncConfig $config;

    private string $date = '2026-08-14';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'vendor-sync@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs DMS Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master',
            'dms_password' => 'secret',
            'branch_id' => '1',
            'branch_name' => 'Head Office',
            'sync_enabled' => true,
        ]);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @param DmsPackageRecord[] $packages */
    private function fakeVendorDms(array $packages, array $vendors = []): void
    {
        $this->app->instance(DmsClient::class, new class($packages, $vendors) implements DmsVendorClient
        {
            public function __construct(private array $packages, private array $vendors) {}

            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return [];
            }

            public function fetchPackages(DmsSyncConfig $config, string $from, string $to, ?DmsVendorAccount $vendor = null): array
            {
                if (! $vendor) {
                    return $this->packages;
                }

                // The panel filters by its own vendor id, not by the name — a
                // double that matched names exactly would be stricter than the
                // thing it stands in for, and would pass where the real one
                // fails and fail where it passes.
                return array_values(array_filter(
                    $this->packages,
                    fn (DmsPackageRecord $p) => filled($vendor->dms_vendor_ref)
                        ? $p->vendorRef === $vendor->dms_vendor_ref
                        : VendorName::same($p->vendorName, $vendor->vendor_name),
                ));
            }

            public function fetchVendors(DmsSyncConfig $config): array
            {
                return $this->vendors;
            }
        });
    }

    private function package(array $overrides = []): DmsPackageRecord
    {
        return new DmsPackageRecord(
            packageNumber: $overrides['packageNumber'] ?? 'PKG-1',
            vendorName: $overrides['vendorName'] ?? 'Girliyapa',
            vendorRef: $overrides['vendorRef'] ?? 'V-1',
            customerName: $overrides['customerName'] ?? 'Sita Rai',
            customerPhone: $overrides['customerPhone'] ?? '9800000000',
            customerAddress: $overrides['customerAddress'] ?? 'Baneshwor, Kathmandu',
            branch: 'Head Office',
            packageType: 'COD',
            status: $overrides['status'] ?? 'Delivered',
            codAmount: $overrides['codAmount'] ?? 1000.0,
            deliveryCharge: $overrides['deliveryCharge'] ?? 100.0,
            riderName: $overrides['riderName'] ?? 'Ram Bahadur',
            createdDate: '2026-08-13',
            deliveryDate: array_key_exists('deliveryDate', $overrides) ? $overrides['deliveryDate'] : $this->date,
            raw: ['source' => 'test'],
        );
    }

    private function sync(): void
    {
        app(DmsSyncService::class)->sync($this->config->fresh(), $this->date, 'manual');
    }

    // ── Tests ───────────────────────────────────────────────────────────────

    public function test_packages_are_stored_with_their_full_detail(): void
    {
        $this->fakeVendorDms([$this->package()]);

        $this->sync();

        $package = DmsPackage::where('company_id', $this->company->id)->sole();

        $this->assertSame('PKG-1', $package->package_number);
        $this->assertSame('Girliyapa', $package->vendor_name);
        $this->assertSame('Sita Rai', $package->customer_name);
        $this->assertSame('9800000000', $package->customer_phone);
        $this->assertSame('Baneshwor, Kathmandu', $package->customer_address);
        $this->assertSame('Ram Bahadur', $package->rider_name);
        $this->assertSame('1000.00', $package->cod_amount);
        $this->assertSame($this->date, $package->delivery_date->toDateString());
        $this->assertSame(['source' => 'test'], $package->raw);
    }

    public function test_undelivered_packages_are_stored_but_excluded_from_cod(): void
    {
        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'codAmount' => 1000.0]),
            $this->package([
                'packageNumber' => 'PKG-2',
                'codAmount' => 4000.0,
                'deliveryDate' => null,
                'status' => 'Ready to Dispatch',
            ]),
        ]);

        $this->sync();

        // Both packages are on record...
        $this->assertSame(2, DmsPackage::where('company_id', $this->company->id)->count());

        // ...but only the delivered one's COD is owed to the vendor. Counting
        // the undelivered 4000 would invent a payable that doesn't exist.
        $ledger = DmsVendorLedgerEntry::where('company_id', $this->company->id)
            ->where('entry_type', DmsVendorLedgerEntry::TYPE_COD_COLLECTED)
            ->sole();

        $this->assertSame('1000.00', $ledger->amount);
        $this->assertSame(1, $ledger->package_count);

        // And the aggregate reconciliation row follows the same rule.
        $this->assertSame(1, DmsSyncedTransaction::where('company_id', $this->company->id)->count());
    }

    public function test_cod_is_rolled_up_per_vendor(): void
    {
        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'vendorName' => 'Girliyapa', 'codAmount' => 1000.0]),
            $this->package(['packageNumber' => 'PKG-2', 'vendorName' => 'Girliyapa', 'codAmount' => 1500.0]),
            $this->package(['packageNumber' => 'PKG-3', 'vendorName' => 'Amit Store', 'codAmount' => 700.0]),
        ]);

        $this->sync();

        $this->assertSame(2500.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));
        $this->assertSame(700.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Amit Store'));
    }

    public function test_commission_reduces_the_payable_and_posts_as_income(): void
    {
        $category = Category::create([
            'company_id' => $this->company->id,
            'name' => 'Delivery commission',
            'type' => 'income',
            'created_by_id' => $this->admin->id,
        ]);

        $this->config->update([
            'post_transactions' => true,
            'cod_category_id' => $category->id,
        ]);

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'commission_rate' => 0.05,
        ]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);

        $this->sync();

        // 2000 collected, 100 commission — we owe the vendor 1900.
        $this->assertSame(1900.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));

        $transaction = Transaction::where('company_id', $this->company->id)->sole();
        $this->assertSame('income', $transaction->type);
        // Only the commission is revenue. The 2000 of COD principal is cash
        // held for the vendor and must never reach the books as income.
        $this->assertSame('100.00', $transaction->amount);
        $this->assertSame('pending', $transaction->status);
        $this->assertSame('dms_sync', $transaction->source);
        $this->assertSame($category->id, $transaction->category_id);
    }

    public function test_nothing_is_posted_unless_the_company_opted_in(): void
    {
        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'commission_rate' => 0.05,
        ]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);

        $this->sync();

        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
        // The ledger still records the commission — only the posting is gated.
        $this->assertSame(1900.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));
    }

    public function test_rerunning_a_date_does_not_double_count(): void
    {
        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'codAmount' => 1000.0]),
            $this->package(['packageNumber' => 'PKG-2', 'codAmount' => 1500.0]),
        ]);

        $this->sync();
        $this->sync();
        $this->sync();

        $this->assertSame(2, DmsPackage::where('company_id', $this->company->id)->count());
        $this->assertSame(2500.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));
        $this->assertSame(1, DmsVendorLedgerEntry::where('company_id', $this->company->id)->count());
    }

    public function test_a_package_that_becomes_delivered_updates_in_place(): void
    {
        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'deliveryDate' => null, 'status' => 'In Transit']),
        ]);
        $this->sync();

        $this->assertSame(0.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));

        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'status' => 'Delivered', 'codAmount' => 1000.0]),
        ]);
        $this->sync();

        $package = DmsPackage::where('company_id', $this->company->id)->sole();
        $this->assertSame('Delivered', $package->status);
        $this->assertSame(1000.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));
    }

    public function test_packages_are_linked_to_their_vendor_account(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
        ]);

        $this->fakeVendorDms([$this->package()]);

        $this->sync();

        $this->assertSame(
            $account->id,
            DmsPackage::where('company_id', $this->company->id)->value('dms_vendor_account_id'),
        );
    }

    public function test_per_vendor_auth_fetches_each_vendor_separately(): void
    {
        $this->config->update(['auth_mode' => DmsSyncConfig::AUTH_MASTER_PER_VENDOR]);

        foreach (['Girliyapa' => 'V-1', 'Amit Store' => 'V-2'] as $name => $ref) {
            DmsVendorAccount::create([
                'company_id' => $this->company->id,
                'config_id' => $this->config->id,
                'dms_vendor_ref' => $ref,
                'vendor_name' => $name,
            ]);
        }

        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'vendorName' => 'Girliyapa', 'codAmount' => 1000.0]),
            $this->package(['packageNumber' => 'PKG-2', 'vendorName' => 'Amit Store', 'codAmount' => 700.0]),
        ]);

        $this->sync();

        // The fake scopes each call to the named vendor, so both arriving means
        // the loop ran once per account rather than a single unscoped fetch.
        $this->assertSame(2, DmsPackage::where('company_id', $this->company->id)->count());
        $this->assertSame(1000.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));
        $this->assertSame(700.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Amit Store'));
    }

    public function test_per_vendor_auth_without_accounts_fails_the_sync(): void
    {
        $this->config->update(['auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY]);
        $this->fakeVendorDms([$this->package()]);

        $this->sync();

        $log = DmsSyncLog::where('config_id', $this->config->id)->sole();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('no vendor accounts', $log->error_message);
    }

    /**
     * A vendor shop connected to the same DMS sees the same figures, but the
     * commission is a cost to it rather than revenue.
     */
    public function test_vendor_side_posts_commission_as_an_expense(): void
    {
        $category = Category::create([
            'company_id' => $this->company->id,
            'name' => 'Courier charges',
            'type' => 'expense',
            'created_by_id' => $this->admin->id,
        ]);

        $this->config->update([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'post_transactions' => true,
            'cod_category_id' => $category->id,
        ]);

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'commission_rate' => 0.05,
        ]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);

        $this->sync();

        // Scoped to the commission posting: a vendor-side sync also posts the
        // COD as sales and the delivery charge as its own expense.
        $transaction = Transaction::where('company_id', $this->company->id)
            ->where('reference_no', 'like', '%:commission')
            ->sole();
        $this->assertSame('expense', $transaction->type);
        $this->assertSame('100.00', $transaction->amount);

        // The outstanding figure is identical — only its meaning changes. It is
        // a receivable from the courier here, not a payable to the vendor.
        $this->assertSame(1900.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));
        $this->assertSame('receivable', $this->config->fresh()->balanceLabel());
    }

    public function test_courier_side_is_unchanged_and_is_the_default(): void
    {
        // No perspective set: an existing config must behave exactly as before.
        $this->assertSame('courier', $this->config->side());
        $this->assertTrue($this->config->reconcilesRiders());
        $this->assertSame('income', $this->config->commissionTransactionType());
        $this->assertSame('payable', $this->config->balanceLabel());
    }

    public function test_vendor_side_does_not_reconcile_riders(): void
    {
        $this->config->update(['perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR]);

        $this->fakeVendorDms([$this->package(['codAmount' => 1000.0])]);
        $this->sync();

        // The rider belongs to the courier, so there is nothing here to check
        // against — and saying so beats reporting a false discrepancy.
        $this->assertSame(
            'not_applicable',
            DmsSyncedTransaction::where('company_id', $this->company->id)->value('match_status'),
        );
    }

    public function test_the_log_counts_distinct_vendors_not_ledger_rows(): void
    {
        // Girliyapa has a commission rate, so it produces two ledger rows; the
        // log must still report one vendor, not two.
        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'commission_rate' => 0.05,
        ]);

        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'vendorName' => 'Girliyapa', 'codAmount' => 2000.0]),
            $this->package(['packageNumber' => 'PKG-2', 'vendorName' => 'Amit Store', 'codAmount' => 700.0]),
        ]);

        $this->sync();

        $log = DmsSyncLog::where('config_id', $this->config->id)->sole();

        $this->assertSame(3, DmsVendorLedgerEntry::where('company_id', $this->company->id)->count());
        $this->assertSame(2, $log->vendor_count);
        $this->assertSame(2, $log->package_count);
    }

    public function test_a_completed_cashout_settles_the_vendor_balance(): void
    {
        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
        ]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);
        $this->sync();

        $this->assertSame(2000.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));

        $cashout = CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => 'Girliyapa',
            'date' => $this->date,
            'total_cod_payment' => 1500,
            'status' => 'pending',
            'created_by' => $this->admin->id,
        ]);

        // Pending moves no money, so it must not touch the balance.
        $this->assertSame(2000.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));

        $cashout->update(['status' => 'completed']);
        $this->assertSame(500.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));

        // Cancelling it puts the payable back rather than leaving it settled.
        $cashout->update(['status' => 'cancelled']);
        $this->assertSame(2000.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));
    }

    public function test_resyncing_does_not_wipe_a_cashout_entry(): void
    {
        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);
        $this->sync();

        CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => 'Girliyapa',
            'date' => $this->date,
            'total_cod_payment' => 1500,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $this->sync();

        // The sync rewrites its own entries for the date; a cashout on the same
        // date is not its to remove.
        $this->assertSame(500.0, DmsVendorLedgerEntry::balanceFor($this->company->id, 'Girliyapa'));
    }

    /**
     * A vendor shop's books: the COD is its sales, the courier's charge is its
     * cost. Both are the shop's own money, unlike on the courier side.
     */
    public function test_vendor_side_posts_cod_as_income_and_delivery_charges_as_expense(): void
    {
        $sales = Category::create([
            'company_id' => $this->company->id, 'name' => 'COD sales', 'type' => 'income',
        ]);
        $charges = Category::create([
            'company_id' => $this->company->id, 'name' => 'Courier charges', 'type' => 'expense',
        ]);

        $this->config->update([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'post_transactions' => true,
            'cod_category_id' => $sales->id,
            'charge_category_id' => $charges->id,
        ]);

        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'codAmount' => 2000.0, 'deliveryCharge' => 100.0]),
            $this->package(['packageNumber' => 'PKG-2', 'codAmount' => 1500.0, 'deliveryCharge' => 150.0]),
            // Undelivered: not a sale, and nothing was carried to a doorstep.
            $this->package([
                'packageNumber' => 'PKG-3', 'codAmount' => 9000.0, 'deliveryCharge' => 500.0,
                'deliveryDate' => null, 'status' => 'In Transit',
            ]),
        ]);

        $this->sync();

        $income = Transaction::where('company_id', $this->company->id)->where('type', 'income')->sole();
        $this->assertSame('3500.00', $income->amount);
        $this->assertSame($sales->id, $income->category_id);
        $this->assertSame('pending', $income->status);

        $expense = Transaction::where('company_id', $this->company->id)->where('type', 'expense')->sole();
        $this->assertSame('250.00', $expense->amount);
        $this->assertSame($charges->id, $expense->category_id);
    }

    public function test_cod_income_posts_into_the_chosen_payment_method(): void
    {
        $sales = Category::create([
            'company_id' => $this->company->id, 'name' => 'COD sales', 'type' => 'income',
        ]);

        $this->config->update([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'post_transactions' => true,
            'cod_category_id' => $sales->id,
            // The courier settles by transfer, so the money lands in the bank,
            // not the shop's till.
            'cod_payment_method' => 'bank',
        ]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0, 'deliveryCharge' => 100.0])]);
        $this->sync();

        foreach (Transaction::where('company_id', $this->company->id)->get() as $t) {
            $this->assertSame('bank', $t->payment_method, "{$t->particulars} posted to the wrong bucket");
        }
    }

    public function test_the_payment_method_defaults_to_cash(): void
    {
        $sales = Category::create([
            'company_id' => $this->company->id, 'name' => 'COD sales', 'type' => 'income',
        ]);
        $this->config->update([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'post_transactions' => true,
            'cod_category_id' => $sales->id,
        ]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);
        $this->sync();

        // Unset means unchanged behaviour for anything configured before this
        // setting existed.
        $this->assertSame(
            'cash',
            Transaction::where('company_id', $this->company->id)->where('type', 'income')->value('payment_method'),
        );
    }

    public function test_the_courier_side_posts_no_cod_sales(): void
    {
        $category = Category::create([
            'company_id' => $this->company->id, 'name' => 'Commission', 'type' => 'income',
        ]);
        $this->config->update(['post_transactions' => true, 'cod_category_id' => $category->id]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0, 'deliveryCharge' => 100.0])]);
        $this->sync();

        // The courier holds that 2,000 for the vendor; it is not its revenue.
        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
    }

    public function test_vendor_trade_postings_are_idempotent(): void
    {
        $sales = Category::create([
            'company_id' => $this->company->id, 'name' => 'COD sales', 'type' => 'income',
        ]);
        $this->config->update([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'post_transactions' => true,
            'cod_category_id' => $sales->id,
        ]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0, 'deliveryCharge' => 100.0])]);

        $this->sync();
        $this->sync();
        $this->sync();

        $this->assertSame(1, Transaction::where('company_id', $this->company->id)->where('type', 'income')->count());
        $this->assertSame(1, Transaction::where('company_id', $this->company->id)->where('type', 'expense')->count());
        $this->assertSame(
            2000.0,
            (float) Transaction::where('company_id', $this->company->id)->where('type', 'income')->value('amount'),
        );
    }

    public function test_clearing_a_commission_rate_removes_its_stale_posting(): void
    {
        $category = Category::create([
            'company_id' => $this->company->id, 'name' => 'Commission', 'type' => 'income',
        ]);
        $this->config->update(['post_transactions' => true, 'cod_category_id' => $category->id]);

        $account = DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'commission_rate' => 0.05,
        ]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);
        $this->sync();

        $this->assertSame(1, Transaction::where('company_id', $this->company->id)->count());

        // Rate cleared: the ledger entry goes, and its posting must go with it.
        $account->update(['commission_rate' => null]);
        $this->sync();

        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
    }

    public function test_an_approved_posting_is_never_pruned(): void
    {
        $category = Category::create([
            'company_id' => $this->company->id, 'name' => 'Commission', 'type' => 'income',
        ]);
        $this->config->update(['post_transactions' => true, 'cod_category_id' => $category->id]);

        $account = DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'commission_rate' => 0.05,
        ]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);
        $this->sync();

        Transaction::where('company_id', $this->company->id)->update(['status' => 'approved']);

        $account->update(['commission_rate' => null]);
        $this->sync();

        // Somebody signed off on this figure; the sync doesn't get to undo it.
        $this->assertSame(1, Transaction::where('company_id', $this->company->id)->count());
    }

    public function test_the_sync_drafts_a_pending_cashout_per_vendor(): void
    {
        $this->config->update(['sync_cod_cashouts' => true]);

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'commission_rate' => 0.05,
        ]);

        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'vendorName' => 'Girliyapa', 'codAmount' => 2000.0]),
            $this->package(['packageNumber' => 'PKG-2', 'vendorName' => 'Amit Store', 'codAmount' => 700.0]),
        ]);

        $this->sync();

        $cashouts = CodCashout::where('company_id', $this->company->id)->get()->keyBy('vendor_name');
        $this->assertCount(2, $cashouts);

        $g = $cashouts['Girliyapa'];
        $this->assertSame('2000.00', $g->collection_amount);
        $this->assertSame('100.00', $g->commission);
        // What was actually paid is a human decision, so the sync leaves it be.
        $this->assertSame('0.00', $g->cashout_amount);
        $this->assertSame('pending', $g->status);
    }

    public function test_no_draft_is_made_while_cashouts_come_from_the_invoices(): void
    {
        $this->config->update(['sync_cod_cashouts' => true]);
        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);
        $this->sync();
        $draft = CodCashout::where('company_id', $this->company->id)->sole();

        $setting = CashoutInvoiceSetting::for($this->company->id);
        $setting->fill(['enabled' => true, 'start_from' => '2026-08-01'])->save();
        $this->fakeVendorDms([
            $this->package(['codAmount' => 2500.0]),
            $this->package(['packageNumber' => 'PKG-9', 'vendorName' => 'Another Shop', 'codAmount' => 700.0]),
        ]);
        $this->sync();

        // The one already there is a person's to settle or reject, and is left as it was.
        $this->assertSame([$draft->id], CodCashout::where('company_id', $this->company->id)->pluck('id')->all());
        $this->assertSame('2000.00', $draft->fresh()->collection_amount);
        $this->assertSame('pending', $draft->fresh()->status);

        $setting->update(['enabled' => false]);
        $this->sync();
        $this->assertSame(2, CodCashout::where('company_id', $this->company->id)->count());
    }

    public function test_redrafting_updates_rather_than_duplicates(): void
    {
        $this->config->update(['sync_cod_cashouts' => true]);
        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);

        $this->sync();
        $this->sync();

        $this->assertSame(1, CodCashout::where('company_id', $this->company->id)->count());
    }

    public function test_a_settled_cashout_is_never_rewritten_by_a_later_sync(): void
    {
        $this->config->update(['sync_cod_cashouts' => true]);
        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);
        $this->sync();

        $cashout = CodCashout::where('company_id', $this->company->id)->sole();
        $cashout->update([
            'cashout_amount' => 1800,
            'total_cod_payment' => 1800,
            'status' => 'completed',
        ]);

        // A later sync of the same date must not reopen or overwrite it.
        $this->fakeVendorDms([$this->package(['codAmount' => 9999.0])]);
        $this->sync();

        $cashout->refresh();
        $this->assertSame('completed', $cashout->status);
        $this->assertSame('2000.00', $cashout->collection_amount);
        $this->assertSame('1800.00', $cashout->total_cod_payment);
    }

    public function test_a_vendor_side_company_drafts_no_cashouts(): void
    {
        $this->config->update([
            'sync_cod_cashouts' => true,
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
        ]);

        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);
        $this->sync();

        // A vendor shop doesn't cash out to itself; the courier pays it.
        $this->assertSame(0, CodCashout::where('company_id', $this->company->id)->count());
    }

    public function test_drafting_is_off_unless_switched_on(): void
    {
        $this->fakeVendorDms([$this->package(['codAmount' => 2000.0])]);
        $this->sync();

        $this->assertSame(0, CodCashout::where('company_id', $this->company->id)->count());
    }

    public function test_vendor_discovery_creates_accounts_and_keeps_mappings(): void
    {
        $existing = DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'commission_rate' => 0.05,
        ]);

        $this->fakeVendorDms([], [
            new DmsVendorRecord(ref: 'V-1', name: 'Girliyapa Clothing'),
            new DmsVendorRecord(ref: 'V-2', name: 'Amit Store'),
        ]);

        $result = (new DmsPackageSyncService(app(DmsVendorClient::class)))
            ->discoverVendors($this->config);

        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['updated']);

        // The DMS owns the name, so it refreshes; the commission rate is ours
        // and must survive discovery.
        $existing->refresh();
        $this->assertSame('Girliyapa Clothing', $existing->vendor_name);
        $this->assertSame('0.0500', $existing->commission_rate);

        $this->assertSame(2, DmsVendorAccount::where('company_id', $this->company->id)->count());
    }

    /**
     * A parcel still in transit gets its status refreshed across dates.
     *
     * `sync()` works one date at a time, which is right for the day's ledger.
     * But a parcel booked on Sunday and still moving on Wednesday belongs to no
     * date being synced, so on the hourly run its status froze where it was —
     * and "ongoing" and "not settled yet" are precisely the parcels that live
     * across dates. `refreshOpen` fetches a window and stores what comes back.
     */
    public function test_refresh_open_updates_a_parcel_that_has_moved(): void
    {
        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-9', 'status' => 'In Transit', 'deliveryDate' => null]),
        ]);

        app(DmsPackageSyncService::class)->refreshOpen($this->config, '2026-08-01', '2026-08-14');

        $row = DmsPackage::withoutGlobalScopes()->where('package_number', 'PKG-9')->sole();
        $this->assertSame('In Transit', $row->status);
        $this->assertNull($row->delivery_date);

        // The courier delivers it two days later; the window picks it up.
        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-9', 'status' => 'Delivered', 'deliveryDate' => '2026-08-14']),
        ]);

        app(DmsPackageSyncService::class)->refreshOpen($this->config, '2026-08-01', '2026-08-14');

        $row = DmsPackage::withoutGlobalScopes()->where('package_number', 'PKG-9')->sole();
        $this->assertSame('Delivered', $row->status, 'The same parcel, not a second one.');
        $this->assertSame('2026-08-14', $row->delivery_date?->toDateString());
    }

    /**
     * The refresh must not post anything.
     *
     * The ledger and the commission posting are per-date and describe settled
     * money. Re-deriving them from a rolling window every hour would post the
     * same COD again and again.
     */
    public function test_refresh_open_writes_no_ledger_and_posts_nothing(): void
    {
        $this->config->update(['post_transactions' => true]);
        $this->fakeVendorDms([$this->package(['packageNumber' => 'PKG-10'])]);

        app(DmsPackageSyncService::class)->refreshOpen($this->config, '2026-08-01', '2026-08-14');

        $this->assertSame(1, DmsPackage::withoutGlobalScopes()->where('package_number', 'PKG-10')->count());
        $this->assertSame(0, DmsVendorLedgerEntry::withoutGlobalScopes()
            ->where('company_id', $this->company->id)->count());
        $this->assertSame(0, Transaction::withoutGlobalScopes()
            ->where('company_id', $this->company->id)->count());
    }

    // ── Whose rows are these ────────────────────────────────────────────────

    /**
     * `master` says one credential covers the response. It does not say every
     * row in that response belongs to us.
     *
     * The panel puts no vendor filter on the Deliveries report, so a shop's own
     * login opens the whole thing — and the only scoping either client applies
     * is the `if ($vendor)` filter that `master` never reaches. A vendor-side
     * company on one credential was booking every other vendor's parcels as its
     * own COD receivable.
     */
    public function test_a_vendor_side_company_books_only_its_own_packages(): void
    {
        $this->config->forceFill([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'auth_mode' => DmsSyncConfig::AUTH_MASTER,
        ])->save();

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'is_active' => true,
        ]);

        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-MINE', 'vendorName' => 'Girliyapa']),
            $this->package(['packageNumber' => 'PKG-THEIRS', 'vendorName' => 'Sushelle Fashion']),
            $this->package(['packageNumber' => 'PKG-ALSO-THEIRS', 'vendorName' => 'AMORELLE']),
        ]);

        $this->sync();

        $stored = DmsPackage::where('company_id', $this->company->id)->pluck('package_number');

        $this->assertSame(['PKG-MINE'], $stored->all());

        // And the money follows: another shop's COD must not become this
        // shop's receivable. Three delivered parcels at 1000 each were on the
        // report; exactly one of them is ours.
        $ledger = DmsVendorLedgerEntry::where('company_id', $this->company->id)
            ->where('entry_type', DmsVendorLedgerEntry::TYPE_COD_COLLECTED)
            ->sole();

        $this->assertSame('1000.00', $ledger->amount);
        $this->assertSame(1, $ledger->package_count);
    }

    /** The courier owns every row on that report, and must keep them all. */
    public function test_a_courier_still_takes_every_vendors_packages(): void
    {
        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'is_active' => true,
        ]);

        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'vendorName' => 'Girliyapa']),
            $this->package(['packageNumber' => 'PKG-2', 'vendorName' => 'Sushelle Fashion']),
        ]);

        $this->sync();

        $this->assertSame(2, DmsPackage::where('company_id', $this->company->id)->count());
    }

    /**
     * `master` means one credential, not one vendor. A shop signing in with the
     * courier's shared login sees every vendor's parcels — so its own identity
     * must reach the fetch, or the panel is asked for six thousand rows and all
     * but forty are thrown away here.
     */
    public function test_a_vendor_side_company_scopes_the_fetch_at_the_source(): void
    {
        $this->config->forceFill([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'auth_mode' => DmsSyncConfig::AUTH_MASTER,
        ])->save();

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'is_active' => true,
        ]);

        $this->assertNotNull($this->config->fresh()->scopingVendor());

        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-MINE', 'vendorRef' => 'V-1']),
            $this->package(['packageNumber' => 'PKG-THEIRS', 'vendorRef' => 'V-9', 'vendorName' => 'Sushelle']),
        ]);

        $this->sync();

        $this->assertSame(
            ['PKG-MINE'],
            DmsPackage::where('company_id', $this->company->id)->pluck('package_number')->all(),
        );
    }

    // ── Discovery on a shop's connection ────────────────────────────────────

    /**
     * A shop is one vendor — itself. The list it reads is the courier's, and
     * every other name on it is a competitor's.
     *
     * Importing all of them broke scoping (43 accounts is no single identity,
     * so the fetch asked for every vendor's parcels) and would have broken the
     * books (`ownVendorNames()` reads those rows, so the shop would book 43
     * vendors' COD as its own receivable).
     */
    public function test_a_shop_discovers_only_itself(): void
    {
        $this->config->forceFill(['perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR])->save();

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'AMORELLE',   // the old name-as-reference
            'vendor_name' => 'AMORELLE',
            'is_active' => true,
        ]);

        $this->fakeVendorDms([], [
            new DmsVendorRecord(ref: '490', name: 'AMORELLE'),
            new DmsVendorRecord(ref: '808', name: 'beads and bloom'),
            new DmsVendorRecord(ref: '1247', name: 'Aeligance'),
        ]);

        app(DmsPackageSyncService::class)->discoverVendors($this->config);

        $accounts = DmsVendorAccount::where('config_id', $this->config->id)->get();

        $this->assertCount(1, $accounts);
        $this->assertSame('AMORELLE', $accounts[0]->vendor_name);
        // Matched on the name, so the row it already had is the row updated —
        // and it now carries the id the panel's filter wants.
        $this->assertSame('490', $accounts[0]->dms_vendor_ref);

        // And with one identity again, the fetch can be scoped at the source.
        $this->assertNotNull($this->config->fresh()->scopingVendor());
    }

    /** A shop the courier does not list under any name we know is left alone. */
    public function test_a_shop_that_is_not_in_the_list_imports_nothing(): void
    {
        $this->config->forceFill(['perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR])->save();

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Some Shop',
            'is_active' => true,
        ]);

        $this->fakeVendorDms([], [
            new DmsVendorRecord(ref: '808', name: 'beads and bloom'),
            new DmsVendorRecord(ref: '1247', name: 'Aeligance'),
        ]);

        app(DmsPackageSyncService::class)->discoverVendors($this->config);

        $accounts = DmsVendorAccount::where('config_id', $this->config->id)->get();

        // Untouched: attaching a competitor's parcels to these books because
        // the shop could not be found would be worse than importing nothing.
        $this->assertCount(1, $accounts);
        $this->assertSame('V-1', $accounts[0]->dms_vendor_ref);
    }

    /** The courier keeps every vendor, because every one of them is its business. */
    public function test_a_courier_discovers_all_of_them(): void
    {
        $this->fakeVendorDms([], [
            new DmsVendorRecord(ref: '490', name: 'AMORELLE'),
            new DmsVendorRecord(ref: '808', name: 'beads and bloom'),
        ]);

        app(DmsPackageSyncService::class)->discoverVendors($this->config);

        $this->assertSame(2, DmsVendorAccount::where('config_id', $this->config->id)->count());
    }

    /**
     * The reference changed under us: discovery used to store the name, and
     * stores the panel's id now. Keyed on the reference alone, every vendor
     * already known would be created a second time.
     */
    public function test_a_vendor_already_known_by_name_is_updated_not_duplicated(): void
    {
        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'AMORELLE',
            'vendor_name' => 'AMORELLE',
            'commission_rate' => 0.12,
            'is_active' => true,
        ]);

        $this->fakeVendorDms([], [new DmsVendorRecord(ref: '490', name: 'AMORELLE')]);

        app(DmsPackageSyncService::class)->discoverVendors($this->config);

        $accounts = DmsVendorAccount::where('config_id', $this->config->id)->get();

        $this->assertCount(1, $accounts);
        $this->assertSame('490', $accounts[0]->dms_vendor_ref);
        // The mapping it already carried is the operator's, not the DMS's.
        $this->assertSame('0.1200', $accounts[0]->commission_rate);
    }

    /**
     * The 43 accounts already sitting on a shop's connection in production.
     * Switched off, not deleted — they may carry a mapping somebody set by
     * hand, and both scopingVendor() and ownVendorNames() read only the active.
     */
    public function test_a_shop_already_holding_every_vendor_is_repaired(): void
    {
        $this->config->forceFill(['perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR])->save();

        foreach (['Packrs DMS Co', 'beads and bloom', 'Aeligance'] as $i => $name) {
            DmsVendorAccount::create([
                'company_id' => $this->company->id,
                'config_id' => $this->config->id,
                'dms_vendor_ref' => (string) (100 + $i),
                'vendor_name' => $name,
                'is_active' => true,
            ]);
        }

        (require base_path(
            'database/migrations/2026_09_05_000001_a_shop_holds_one_vendor_account_its_own.php'
        ))->up();

        $active = DmsVendorAccount::where('config_id', $this->config->id)
            ->where('is_active', true)->get();

        $this->assertCount(1, $active);
        $this->assertSame('Packrs DMS Co', $active[0]->vendor_name);
        // Nothing lost: the others are still there, switched off.
        $this->assertSame(3, DmsVendorAccount::where('config_id', $this->config->id)->count());
        // And the connection has one identity again.
        $this->assertNotNull($this->config->fresh()->scopingVendor());
    }

    /** A courier keeps all of its vendors active — they are all its business. */
    public function test_the_repair_leaves_a_courier_alone(): void
    {
        foreach (['AMORELLE', 'beads and bloom'] as $i => $name) {
            DmsVendorAccount::create([
                'company_id' => $this->company->id,
                'config_id' => $this->config->id,
                'dms_vendor_ref' => (string) (200 + $i),
                'vendor_name' => $name,
                'is_active' => true,
            ]);
        }

        (require base_path(
            'database/migrations/2026_09_05_000001_a_shop_holds_one_vendor_account_its_own.php'
        ))->up();

        $this->assertSame(2, DmsVendorAccount::where('config_id', $this->config->id)
            ->where('is_active', true)->count());
    }

    /** A courier has many vendors and no single identity to scope by. */
    public function test_a_courier_scopes_nothing_at_the_source(): void
    {
        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'is_active' => true,
        ]);

        $this->assertNull($this->config->fresh()->scopingVendor());
    }

    /**
     * The branch the courier writes into the name is not part of the name.
     * Matching literally is how a shop's own 62 packages came back as nobody's.
     */
    public function test_the_couriers_branch_suffix_does_not_hide_our_own_rows(): void
    {
        $this->config->forceFill([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'auth_mode' => DmsSyncConfig::AUTH_MASTER,
        ])->save();

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'AMORELLE',
            'is_active' => true,
        ]);

        $this->fakeVendorDms([
            $this->package(['packageNumber' => 'PKG-1', 'vendorName' => 'AMORELLE (Head Office)']),
        ]);

        $this->sync();

        $this->assertSame(1, DmsPackage::where('company_id', $this->company->id)->count());
    }

    /** The courier's name for a shop wins when it differs from ours. */
    public function test_the_cashout_name_is_accepted_as_this_companys_own(): void
    {
        $this->config->forceFill([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'auth_mode' => DmsSyncConfig::AUTH_MASTER,
        ])->save();

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa Enterprises Private Limited',
            // What the courier calls them, which is the field for exactly this.
            'cashout_vendor_name' => 'Girliyapa',
            'is_active' => true,
        ]);

        $this->fakeVendorDms([$this->package(['vendorName' => 'girliyapa'])]);

        $this->sync();

        $this->assertSame(1, DmsPackage::where('company_id', $this->company->id)->count());
    }

    /**
     * Rows arrived and none of them are ours. Booking none of them silently
     * and booking all of them silently are both wrong; say so instead.
     */
    public function test_packages_that_are_all_somebody_elses_are_reported_not_swallowed(): void
    {
        $this->config->forceFill([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'auth_mode' => DmsSyncConfig::AUTH_MASTER,
        ])->save();

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'is_active' => true,
        ]);

        $this->fakeVendorDms([$this->package(['vendorName' => 'Sushelle Fashion'])]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('none of them are this company');

        app(DmsPackageSyncService::class)->sync($this->config, $this->date, $this->date);
    }

    /** A quiet day is a quiet day, not a misconfiguration. */
    public function test_no_packages_at_all_is_not_an_error(): void
    {
        $this->config->forceFill([
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'auth_mode' => DmsSyncConfig::AUTH_MASTER,
        ])->save();

        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'is_active' => true,
        ]);

        $this->fakeVendorDms([]);

        $this->sync();

        $this->assertSame(0, DmsPackage::where('company_id', $this->company->id)->count());
    }

    /**
     * The DMS is read with no transaction open.
     *
     * Reading takes minutes, and MySQL closes a connection that says nothing
     * for that long. Outside a transaction Laravel reconnects; inside one it
     * cannot, and the hourly runs failed with "MySQL server has gone away".
     */
    public function test_the_dms_is_read_before_any_transaction_opens(): void
    {
        $client = new class($this->package()) implements DmsVendorClient
        {
            public ?int $levelWhileReading = null;

            public function __construct(private DmsPackageRecord $package) {}

            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return [];
            }

            public function fetchPackages(DmsSyncConfig $config, string $from, string $to, ?DmsVendorAccount $vendor = null): array
            {
                $this->levelWhileReading = DB::transactionLevel();

                return [$this->package];
            }

            public function fetchVendors(DmsSyncConfig $config): array
            {
                return [];
            }
        };
        $this->app->instance(DmsClient::class, $client);

        // RefreshDatabase holds a transaction of its own around each test.
        $outside = DB::transactionLevel();

        $this->sync();

        $this->assertSame($outside, $client->levelWhileReading);
        $this->assertSame('completed', DmsSyncLog::firstOrFail()->status);
        $this->assertSame(1, DmsPackage::where('company_id', $this->company->id)->count());
    }

    /** The writes are still all or nothing: a failure halfway keeps none of them. */
    public function test_a_failure_while_writing_keeps_none_of_the_packages(): void
    {
        $this->fakeVendorDms([$this->package()]);

        DmsVendorLedgerEntry::creating(function () {
            throw new \RuntimeException('ledger write failed');
        });

        $this->sync();

        $log = DmsSyncLog::firstOrFail();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('ledger write failed', (string) $log->error_message);
        $this->assertSame(0, DmsPackage::where('company_id', $this->company->id)->count());
    }
}
