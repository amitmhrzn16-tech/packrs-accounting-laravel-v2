<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\GroupProblem;
use App\Models\LabelClient;
use App\Models\McpConnection;
use App\Models\User;
use App\Models\VendorFigures;
use App\Services\Accounting\CompanyProvisioningService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Problems from the WhatsApp groups, from the reader on the Mac to the marketing site. Every shop is made up. */
class GroupProblemsTest extends TestCase
{
    use RefreshDatabase;

    private const GROUP = '120363000000000001@g.us';

    private Company $company;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->travelTo(CarbonImmutable::parse('2026-12-24 09:30', 'Asia/Kathmandu')->utc());
        $admin = User::create(['name' => 'Admin', 'email' => 'groups@example.test', 'password_hash' => Hash::make('StrongPass!234'), 'role' => 'super_admin', 'password_changed_at' => now()]);
        $this->company = Company::create(['name' => 'Packrs Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $admin->id]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['staff'], $admin);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $admin->id, 'role' => 'company_admin']);
        config(['app.marketing_api_token' => 'sample-key', 'app.marketing_api_default_company_id' => $this->company->id]);
        ['connection' => $reader, 'token' => $this->token] = McpConnection::issue($this->company->id, $admin->id, 'Reader', $admin->id, McpConnection::LABEL_READER);
        $reader->update(['can_write' => true]);
    }

    private function ask(bool $problems = true): array
    {
        return $this->withToken('sample-key')->getJson('/api/marketing/vendor-figures'.($problems ? '?problems=1' : ''))->assertOk()->json();
    }

    private function reader(string $tool, array $arguments = []): array
    {
        $this->travel(1)->seconds();
        $r = $this->withToken($this->token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]])->assertOk()->json('result');

        return ['error' => $r['isError'] ?? false, 'text' => $r['content'][0]['text']] + (json_decode($r['content'][0]['text'], true) ?: []);
    }

    private function handIn(array $lines, ?int $readTo = null): array
    {
        return $this->reader('add_group_problems', ['lines' => $lines, 'check' => crc32(implode("\n", $lines)), 'read_to' => $readTo ?? now()->getTimestamp()]);
    }

    public function test_the_groups_are_read_only_while_marketing_asks_and_a_few_times_a_day(): void
    {
        $this->assertNull($this->reader('labels_to_read')['read_problems']);
        $this->assertArrayNotHasKey('groups', $this->ask(false));
        $this->assertNull($this->reader('labels_to_read')['read_problems']);

        $this->ask();
        $next = $this->reader('labels_to_read');
        $this->assertFalse($next['on']);
        $this->assertEqualsWithDelta(now()->subDays(3)->getTimestamp(), $next['read_problems']['from'], 5);

        $to = now()->subMinutes(10)->getTimestamp();
        $this->assertSame(0, ($r = $this->handIn([], $to))['kept'] ?? $r['text']);
        $this->assertNull($this->reader('labels_to_read')['read_problems']);
        $this->travel(5)->hours();
        $this->assertSame($to, $this->reader('labels_to_read')['read_problems']['from']);

        $this->travel(3)->days();
        $this->assertNull($this->reader('labels_to_read')['read_problems']);
    }

    public function test_a_problem_reaches_marketing_under_its_vendor_and_twice_handed_in_is_once(): void
    {
        $this->ask();
        VendorFigures::query()->update(['lines' => json_encode([['name' => 'Mint Leaf'], ['name' => 'Lotus Candle Co'], ['name' => 'Lotus Shawls']])]);
        LabelClient::create(['company_id' => $this->company->id, 'chat_key' => self::GROUP, 'chat_name' => 'Our group', 'dms_vendor_id' => '7', 'dms_vendor_name' => 'Mint Leaf (Head Office)']);
        $at = now()->subHour()->getTimestamp();
        $lines = [
            self::GROUP."|Our group|cod|3|{$at}|OZLDI9MH PSGJV8SV",
            "120363000000000002@g.us|Mint leaf payment|cod|1|{$at}|",
            "120363000000000003@g.us|Lotus X packrs|where|1|{$at}|",
        ];
        $this->assertSame(3, $this->handIn($lines)['kept']);
        $this->handIn($lines);
        $this->assertSame(3, GroupProblem::count());

        $groups = $this->ask()['groups'];
        $this->assertNotNull($groups['read_at']);
        $this->assertSame(['Mint Leaf', 'Mint Leaf'], array_column($groups['list'], 'vendor'));
        $this->assertContains(['OZLDI9MH', 'PSGJV8SV'], array_column($groups['list'], 'parcels'));
        // Two vendors could be the Lotus group, so nobody is guessed.
        $this->assertSame(['Lotus X packrs'], $groups['groups_without_a_vendor']);
    }

    public function test_a_line_copied_wrong_or_made_up_is_refused_and_nothing_is_kept(): void
    {
        $this->ask();
        $at = now()->getTimestamp();
        $good = self::GROUP."|Shop|cod|1|{$at}|";
        $wrong = $this->reader('add_group_problems', ['lines' => [str_replace('0001@', '0011@', $good)], 'check' => crc32($good), 'read_to' => $at]);
        $this->assertTrue($wrong['error']);
        $this->assertTrue($this->handIn([$good, self::GROUP."|Shop|please pay|1|{$at}|"])['error']);
        $this->assertSame(0, GroupProblem::count());
        $this->assertNotNull($this->reader('labels_to_read')['read_problems']);
    }
}
