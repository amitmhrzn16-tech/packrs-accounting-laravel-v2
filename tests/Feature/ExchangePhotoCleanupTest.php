<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\EntryLog;
use App\Models\ExchangeOrder;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ExchangeOrders\ExchangePhotoCleanup;
use App\Services\Vendors\ExchangeOrderMirror;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Exchange order photos are deleted seven days after the entry. The entry
 * itself stays, and nothing is deleted by a count.
 */
class ExchangePhotoCleanupTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $courier;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Storage::fake('local');
        $this->travelTo('2026-12-22 12:00:00');

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'photos@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->courier = $this->company('Courier Co');
    }

    private function company(string $name): Company
    {
        $company = Company::create([
            'name' => $name, 'profile' => 'logistics',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        CompanyUser::firstOrCreate(
            ['company_id' => $company->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );

        return $company;
    }

    private function entry(string $status, string $madeAt, array $more = []): ExchangeOrder
    {
        $this->n++;
        $order = ExchangeOrder::create($more + [
            'company_id' => $this->courier->id, 'code' => 'EXO-TEST'.$this->n,
            'customer_name' => 'Sita Rai', 'customer_phone' => '9801111111',
            'customer_address' => 'Kathmandu', 'vendor_name' => 'ABC Company',
            'notes' => 'Wrong size', 'status' => $status,
            'verified_at' => $status === 'pending' ? null : $madeAt,
        ]);
        ExchangeOrder::withoutGlobalScopes()->toBase()->where('id', $order->id)
            ->update(['created_at' => $madeAt, 'updated_at' => $madeAt]);

        return $order->fresh();
    }

    private function photo(string $entityId, array $more = []): Attachment
    {
        $path = $more['path'] ?? 'attachments/'.uniqid('p').'.jpg';
        Storage::disk('local')->put($path, 'JPEG');

        return Attachment::create($more + [
            'entity_type' => 'exchange_orders', 'entity_id' => $entityId,
            'company_id' => $this->courier->id, 'disk' => 'local', 'path' => $path,
            'file_name' => 'item.jpg', 'file_size' => 1048576, 'file_type' => 'image/jpeg',
        ]);
    }

    public function test_a_count_reports_by_status_and_deletes_nothing(): void
    {
        $verified = $this->entry('verified', '2026-12-01 10:00:00');
        $files = [$this->photo($verified->id), $this->photo($verified->id)];
        $files[] = $this->photo($this->entry('pending', '2026-11-27 10:00:00')->id);
        $files[] = $this->photo($this->entry('rejected', '2026-12-10 10:00:00')->id);
        $this->photo($this->entry('verified', '2026-12-21 10:00:00')->id);
        $this->entry('verified', '2026-12-01 10:00:00'); // never had a photo

        $r = app(ExchangePhotoCleanup::class)->run(false);

        $this->assertSame(3, $r['entries']);
        $this->assertSame(4, $r['photos']);
        $this->assertSame(['entries' => 1, 'photos' => 2, 'bytes' => 2097152], $r['statuses']['verified']);
        $this->assertSame(1, $r['statuses']['pending']['photos']);
        $this->assertSame(1, $r['statuses']['rejected']['photos']);
        $this->assertSame(['2026-11-27', '2026-12-10'], [$r['oldest'], $r['newest']]);
        $this->assertSame([], $r['locked_folders']);

        // The command counts unless told otherwise.
        $this->assertSame(0, Artisan::call('exchange-orders:delete-old-photos'));
        $this->assertStringContainsString('nothing was deleted', Artisan::output());

        foreach ($files as $file) {
            Storage::disk('local')->assertExists($file->path);
        }
        $this->assertSame(5, Attachment::count());
        $this->assertSame(0, ExchangeOrder::whereNotNull('photos_deleted_at')->count());
    }

    /** Unverified entries included: the owner chose seven days for all of them. */
    public function test_photos_go_at_seven_days_whatever_the_status_and_the_entry_stays(): void
    {
        $old = [
            $this->entry('pending', '2026-12-15 11:59:00'),
            $this->entry('verified', '2026-12-01 10:00:00'),
            $this->entry('rejected', '2026-12-01 10:00:00'),
        ];
        $gone = array_map(fn ($o) => $this->photo($o->id), $old);
        $young = $this->entry('verified', '2026-12-15 12:01:00');
        $kept = $this->photo($young->id);
        $logs = EntryLog::count();

        $this->assertSame(0, Artisan::call('exchange-orders:delete-old-photos', ['--write' => true]));

        foreach ($gone as $file) {
            Storage::disk('local')->assertMissing($file->path);
            $this->assertNull(Attachment::find($file->id));
        }
        Storage::disk('local')->assertExists($kept->path);
        $this->assertNotNull(Attachment::find($kept->id));
        $this->assertNull($young->fresh()->photos_deleted_at);

        foreach ($old as $before) {
            $after = $before->fresh();
            $this->assertNotNull($after->photos_deleted_at);
            $same = ['code', 'customer_name', 'customer_phone', 'customer_address', 'vendor_name', 'notes', 'status'];
            $this->assertSame($before->only($same), $after->only($same));
            $this->assertEquals($before->updated_at, $after->updated_at, 'Nobody edited it.');
        }
        $this->assertSame($logs, EntryLog::count());

        // Nothing left to do the second time.
        $this->assertSame(0, app(ExchangePhotoCleanup::class)->run(true)['photos']);
    }

    /** Receipts and every other module's files are none of this command's business. */
    public function test_other_modules_files_are_left_alone(): void
    {
        $entry = $this->entry('verified', '2026-11-01 10:00:00');
        $receipt = $this->photo($entry->id, ['entity_type' => 'daily_cash', 'path' => 'attachments/receipt.jpg']);
        $shared = $this->photo($entry->id, ['path' => 'attachments/both.jpg']);
        $this->photo('some-voucher', ['entity_type' => 'transactions', 'path' => 'attachments/both.jpg']);
        $orphan = $this->photo('no-such-entry');

        $r = app(ExchangePhotoCleanup::class)->run(true);

        $this->assertSame([0, 1, 1], [$r['photos'], $r['kept_shared'], $r['no_entry']]);
        foreach ([$receipt, $shared, $orphan] as $file) {
            Storage::disk('local')->assertExists($file->path);
        }
        $this->assertSame(4, Attachment::count());
    }

    /**
     * The vendor's copy points at the courier's file, and is newer than the
     * entry it was copied from. It must not be left linking to nothing.
     */
    public function test_the_vendors_copy_loses_the_photo_with_the_entry(): void
    {
        $portal = $this->company('ABC Portal');
        Vendor::create([
            'company_id' => $this->courier->id, 'name' => 'ABC Company', 'is_active' => true,
            'created_by' => $this->admin->id,
        ])->forceFill(['portal_company_id' => $portal->id])->save();

        $entry = $this->entry('verified', '2026-12-01 10:00:00');
        $photo = $this->photo($entry->id);
        app(ExchangeOrderMirror::class)->reflect($entry);
        $copy = ExchangeOrder::where('company_id', $portal->id)->sole();
        $this->assertSame(2, Attachment::where('path', $photo->path)->count());

        $r = app(ExchangePhotoCleanup::class)->run(false);
        $this->assertSame([1, 1, 1], [$r['entries'], $r['photos'], $r['vendor_copies']], 'One file, counted once.');

        app(ExchangePhotoCleanup::class)->run(true);

        Storage::disk('local')->assertMissing($photo->path);
        $this->assertSame(0, Attachment::count());
        $this->assertNotNull($copy->fresh()->photos_deleted_at);

        // Verified only after its photo had gone: the shop is told so too.
        $late = $this->entry('pending', '2026-12-01 10:00:00');
        $this->photo($late->id);
        app(ExchangePhotoCleanup::class)->run(true);
        $late->fresh()->update(['status' => 'verified', 'verified_at' => now()]);
        $this->assertNotNull(
            ExchangeOrder::where('company_id', $portal->id)->where('code', $late->code)->sole()->photos_deleted_at,
        );
    }

    /** A file the server cannot delete keeps its row, so the next run retries. */
    public function test_a_failed_delete_keeps_the_link_and_says_so(): void
    {
        $entry = $this->entry('verified', '2026-12-01 10:00:00');
        $file = $this->photo($entry->id, ['disk' => 'a-disk-this-app-does-not-have']);

        $this->assertSame(1, Artisan::call('exchange-orders:delete-old-photos', ['--write' => true]));

        $this->assertNotNull(Attachment::find($file->id));
        $this->assertNull($entry->fresh()->photos_deleted_at);
    }

    /** A run cut short after the file went is finished by the next one. */
    public function test_a_row_whose_file_is_already_gone_is_tidied_up(): void
    {
        $entry = $this->entry('verified', '2026-12-01 10:00:00');
        $file = $this->photo($entry->id);
        Storage::disk('local')->delete($file->path);

        $r = app(ExchangePhotoCleanup::class)->run(true);

        $this->assertSame([1, 1, 0], [$r['photos'], $r['already_missing'], $r['failed']]);
        $this->assertNull(Attachment::find($file->id));
        $this->assertNotNull($entry->fresh()->photos_deleted_at);
    }

    public function test_the_list_says_the_photo_was_deleted_and_an_old_link_reads_as_words(): void
    {
        $file = $this->photo($this->entry('verified', '2026-12-01 10:00:00')->id);
        $link = $file->resolveDownloadUrl();
        $this->get($link)->assertOk();

        app(ExchangePhotoCleanup::class)->run(true);

        $this->get($link)->assertNotFound()->assertSee('This file has been deleted.');

        Sanctum::actingAs($this->admin);
        $row = $this->getJson("/api/companies/{$this->courier->id}/exchange-orders")->assertOk()->json('data.0');
        $this->assertSame([], $row['attachments']);
        $this->assertNotNull($row['photos_deleted_at']);
    }

    /** The schedule is what deletes, and the setting stops it. */
    public function test_the_daily_run_is_on_and_can_be_switched_off(): void
    {
        $this->assertTrue(config('services.exchange_photos.auto_delete'));

        $event = collect(app(Schedule::class)->events())
            ->sole(fn ($e) => str_contains((string) $e->command, 'exchange-orders:delete-old-photos')
                && str_contains((string) $e->command, '--write'));

        $this->assertStringContainsString('--write', $event->command);
        $this->assertSame('30 2 * * *', $event->expression);
        $this->assertTrue($event->filtersPass(app()));

        config(['services.exchange_photos.auto_delete' => false]);
        $this->assertFalse($event->filtersPass(app()));
    }

    /** The card an admin decides from. The scheduler counts; the page reads. */
    public function test_the_page_shows_the_kept_count_to_admins_only(): void
    {
        $other = $this->company('Other Co');
        $old = $this->entry('verified', '2026-12-01 10:00:00');
        $file = $this->photo($old->id);
        $this->photo($old->id);
        $this->photo($this->entry('pending', '2026-12-02 10:00:00')->id);
        $this->photo($this->entry('verified', '2026-12-02 10:00:00', ['company_id' => $other->id])->id);
        CompanyModule::updateOrCreate(
            ['company_id' => $this->courier->id, 'module_key' => 'exchange_orders'], ['enabled' => true],
        );
        $url = "/api/companies/{$this->courier->id}/exchange-orders/photo-count";

        Sanctum::actingAs($this->admin);
        $this->getJson($url)->assertOk()->assertJsonPath('counted_at', null)->assertJsonPath('photos', 0);

        // Asked for both ways at once, keeping a count still deletes nothing.
        $this->assertSame(0, Artisan::call('exchange-orders:delete-old-photos', ['--keep' => true, '--write' => true]));
        Storage::disk('local')->assertExists($file->path);
        $this->assertSame(4, Attachment::count());

        $this->getJson($url)->assertOk()
            ->assertJsonPath('auto_delete', true)
            ->assertJsonPath('photos', 3)
            ->assertJsonPath('bytes', 3145728)
            ->assertJsonPath('statuses.verified', ['entries' => 1, 'photos' => 2, 'bytes' => 2097152])
            ->assertJsonPath('statuses.pending.photos', 1)
            ->assertJsonPath('statuses.rejected.photos', 0)
            ->assertJsonPath('other_companies_photos', 1)
            ->assertJsonPath('can_delete', true);

        // This company's own admin is not told about the others, and somebody
        // who is no admin is told nothing.
        foreach (['company_admin' => 200, 'accountant' => 403] as $role => $status) {
            $user = User::create([
                'name' => $role, 'email' => "{$role}@example.test",
                'password_hash' => Hash::make('StrongPass!234'),
                'role' => $role, 'password_changed_at' => now(),
            ]);
            CompanyUser::create(['company_id' => $this->courier->id, 'user_id' => $user->id, 'role' => $role]);
            // Both may open the page, so the refusal is the count's own.
            CompanyUserModule::create([
                'company_id' => $this->courier->id, 'user_id' => $user->id,
                'module_key' => 'exchange_orders', 'action' => 'view',
            ]);
            Sanctum::actingAs($user);
            $res = $this->getJson($url)->assertStatus($status);
            if ($status === 200) {
                $this->assertNull($res->json('other_companies_photos'));
                $this->assertSame(3, $res->json('photos'));
            } else {
                $res->assertJsonPath('message', 'Only a company admin can see the photo count.');
            }
        }
    }

    public function test_counting_for_the_page_stops_once_deleting_is_on(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn ($e) => str_contains((string) $e->command, 'exchange-orders:delete-old-photos')
                && str_contains((string) $e->command, '--keep'));

        $this->assertStringNotContainsString('--write', $event->command);
        $this->assertFalse($event->filtersPass(app()), 'Deleting is on, so there is nothing to decide.');

        config(['services.exchange_photos.auto_delete' => false]);
        $this->assertTrue($event->filtersPass(app()));
    }
}
