<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\NcmOrder;
use App\Models\ParcelTrackingLink;
use App\Models\TrackedParcel;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** One real parcel inside the game: who may see it, and how little is said. Every parcel here is made up. */
class GameParcelTest extends TestCase
{
    use RefreshDatabase;

    private const GAME = 'https://play.example.test';

    private Company $company;

    private ParcelTrackingLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
        $this->travelTo(Carbon::parse('2027-01-02 11:00:00', 'UTC'));
        $this->company = $this->company('Packrs Courier');
        $this->link = new ParcelTrackingLink(['company_id' => $this->company->id]);
        $this->link->issue();
        $this->link->forceFill(['read_at' => now()->subMinutes(20)])->save();
        config(['game.parcel_company' => $this->company->id, 'game.parcel_origin' => self::GAME]);
    }

    private function company(string $name): Company
    {
        $owner = User::create(['name' => 'Owner', 'email' => md5($name).'@example.test', 'password_hash' => Hash::make('StrongPass!234'), 'role' => 'super_admin', 'password_changed_at' => now()]);

        return Company::create(['name' => $name, 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $owner->id]);
    }

    private function parcel(array $over = []): TrackedParcel
    {
        return TrackedParcel::create($over + [
            'company_id' => $this->company->id, 'package_number' => 'TEST-1001', 'phone' => '9812345678',
            'shop' => 'Secret Shop', 'status' => 'Ready to Deliver', 'since' => '2027-01-02', 'booked_on' => '2026-12-31', 'changed_on' => '2027-01-02',
            'journey' => [
                ['step' => 'picked_up', 'status' => 'Pick Up', 'at' => '2026-12-31 15:20', 'why' => null, 'until' => null],
                ['step' => 'with_rider', 'status' => 'Ready to Deliver', 'at' => '2027-01-02 09:10', 'why' => 'Secret reason', 'until' => null],
            ],
        ]);
    }

    private function ask(mixed $parcel, mixed $phone, ?string $origin = self::GAME)
    {
        return $this->post('/api/game/parcel', ['parcel' => $parcel, 'phone' => $phone], array_filter(['Origin' => $origin, 'Accept' => 'application/json']));
    }

    public function test_the_customer_sees_the_step_and_the_dates_and_nothing_else(): void
    {
        $this->parcel();
        $answer = $this->ask(' #TEST-1001 ', '+977 981-2345678')->assertOk()->assertHeader('Access-Control-Allow-Origin', self::GAME);
        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));
        $answer->assertExactJson([
            'found' => true, 'step' => 'with_rider', 'status' => 'Ready to Deliver', 'since' => '2027-01-02', 'booked_on' => '2026-12-31',
            'journey' => [['step' => 'picked_up', 'on' => '2026-12-31'], ['step' => 'with_rider', 'on' => '2027-01-02']],
            'read_at' => '2027-01-02T10:40:00Z', 'again' => 45,
        ]);
        foreach (['Secret', '9812345678', 'TEST-1001', $this->company->id] as $private) {
            $this->assertStringNotContainsString($private, $answer->getContent());
        }
    }

    public function test_one_half_of_the_proof_is_never_enough_and_every_no_reads_the_same(): void
    {
        $this->parcel();
        $no = [];
        foreach ([['TEST-1001', '9800000000'], ['TEST-9999', '9812345678'], ['', '9812345678'], ['TEST-1001', ''], ['TEST-1001', '5678'], [['x'], ['y']], ["TEST-1001' OR 1=1", '9812345678']] as [$n, $p]) {
            $no[] = $this->ask($n, $p)->assertNotFound()->getContent();
        }
        $this->assertSame(['{"found":false}'], array_values(array_unique($no)));
    }

    public function test_guessing_stops_after_a_few_wrong_answers_and_opens_again_in_an_hour(): void
    {
        $this->parcel();
        for ($i = 0; $i < 8; $i++) {
            $this->ask('TEST-1001', '980000000'.$i)->assertNotFound();
        }
        $this->ask('TEST-1001', '9812345678')->assertTooManyRequests();
        $this->travel(61)->minutes();
        $this->ask('TEST-1001', '9812345678')->assertOk();
    }

    public function test_right_answers_are_never_counted_as_guesses(): void
    {
        $this->parcel();
        for ($i = 0; $i < 18; $i++) {
            $this->ask('TEST-1001', '9812345678')->assertOk();
        }
    }

    public function test_it_is_off_until_a_company_and_the_games_address_are_set(): void
    {
        $this->parcel();
        config(['game.parcel_company' => null]);
        $this->ask('TEST-1001', '9812345678')->assertNotFound();
        config(['game.parcel_company' => $this->company->id, 'game.parcel_origin' => null]);
        $this->ask('TEST-1001', '9812345678')->assertNotFound();
        config(['game.parcel_origin' => self::GAME]);
        $this->link->update(['enabled' => false]);
        $this->ask('TEST-1001', '9812345678')->assertNotFound();
    }

    public function test_only_the_games_own_address_gets_an_answer(): void
    {
        $this->parcel();
        $this->ask('TEST-1001', '9812345678', 'https://other.example.test')->assertNotFound();
        $this->ask('TEST-1001', '9812345678', null)->assertNotFound();
        $this->get('/api/game/parcel?parcel=TEST-1001&phone=9812345678')->assertMethodNotAllowed();
    }

    public function test_another_companys_parcel_is_never_found(): void
    {
        $other = $this->company('Somebody Else');
        $this->parcel(['company_id' => $other->id]);
        $this->ask('TEST-1001', '9812345678')->assertNotFound();
    }

    public function test_a_delivery_is_news_for_two_weeks(): void
    {
        $this->parcel(['status' => 'Delivered', 'since' => '2027-01-01', 'journey' => [['step' => 'delivered', 'status' => 'Delivered', 'at' => '2027-01-01 12:00', 'why' => null, 'until' => null]]]);
        $this->ask('TEST-1001', '9812345678')->assertOk()->assertJsonPath('step', 'delivered');
        $this->travel(15)->days();
        $this->ask('TEST-1001', '9812345678')->assertNotFound();
    }

    public function test_what_the_partner_knows_counts_when_the_dms_has_stopped_at_in_transit(): void
    {
        $this->parcel(['status' => 'In Transit', 'journey' => []]);
        NcmOrder::create(['company_id' => $this->company->id, 'ncm_order_id' => '555001', 'vendor_order_ref' => 'TEST-1001', 'ncm_status' => 'Sent for Delivery']);
        $this->ask('TEST-1001', '9812345678')->assertOk()->assertJsonPath('step', 'out');
    }

    public function test_asking_changes_nothing_in_the_books(): void
    {
        $this->parcel();
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete)/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $this->ask('TEST-1001', '9812345678')->assertOk();
        $this->ask('TEST-1001', '9800000000')->assertNotFound();
        $this->assertSame([], $writes);
    }
}
