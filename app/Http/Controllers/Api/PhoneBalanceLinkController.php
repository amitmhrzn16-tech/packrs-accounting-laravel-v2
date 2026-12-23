<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\ContraEntry;
use App\Models\PaymentMethod;
use App\Models\PhoneBalanceLink;
use App\Models\User;
use App\Models\UserPin;
use App\Services\PaymentBalanceService;
use App\Services\PhoneMoneyFigures;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * A super admin's account balances, and profit, expenses, waiting vouchers and
 * advances, on their phone.
 *
 * `read` and `money` are what the link opens and have no sign-in: the secret, which comes in a
 * header so that no log keeps it, proves the caller. They answer for one company at a
 * time, and ask each time whether the owner may still see it. They change
 * nothing but the time the link was last read.
 */
class PhoneBalanceLinkController extends Controller
{
    private const TRANSFERS = 10;

    public const HEADER = 'X-Phone-Link';

    public function read(Request $request, PaymentBalanceService $balances): JsonResponse
    {
        return $this->answer($request, fn (?string $company) => $this->example($company), fn (?Company $company) => [
            'accounts' => $company ? $this->accounts($company, $balances) : [],
            'transfers' => $company ? $this->transfers($company) : [],
        ]);
    }

    /** Profit this month, expenses, vouchers that wait, and advances still owed. */
    public function money(Request $request, PhoneMoneyFigures $figures): JsonResponse
    {
        return $this->answer(
            $request,
            fn (?string $company) => [...$this->exampleHead($company), ...$figures->example($company === 'two' ? 7.3 : 1)],
            // With no company there is nothing to show, and null says so.
            fn (?Company $company) => $company
                ? $figures->for($company)
                : ['profit' => null, 'expenses' => null, 'vouchers' => null, 'advances' => null],
        );
    }

    /**
     * What both addresses share: who asks, for which company, and the headers.
     *
     * @param  Closure(?string): array  $example
     * @param  Closure(?Company): array  $figures
     */
    private function answer(Request $request, Closure $example, Closure $figures): JsonResponse
    {
        // One address for everybody's link: no cache on the way may keep an answer.
        $headers = ['Cache-Control' => 'no-store, private', 'Vary' => self::HEADER, 'X-Robots-Tag' => 'noindex, nofollow'];

        $secret = $request->header(self::HEADER);
        if ($secret === null) {
            return response()->json($example($request->query('company')), 200, $headers);
        }

        $link = PhoneBalanceLink::bySecret((string) $secret);
        $owner = $link?->user;
        if (! $owner?->isSuperAdmin()) {
            // The same answer for a wrong, replaced or switched-off link, and
            // for one whose owner has left or is no longer a super admin.
            return response()->json(['message' => 'Not found.'], 404, $headers);
        }

        $companies = $this->companiesOf($owner);
        // An unknown company falls back to the first, so that a widget set to
        // one that was archived shows something it can be moved on from.
        $company = $companies->firstWhere('id', $request->query('company')) ?? $companies->first();

        $link->forceFill(['last_read_at' => now()])->saveQuietly();

        // Named one by one, here and in the figures: no account number or note
        // can end up here, and a person only by name, where `money` needs one.
        return response()->json([
            'at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'companies' => $companies->map(fn (Company $c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'company' => $company?->id,
            ...$figures($company),
        ], 200, $headers);
    }

    /**
     * Made-up figures for a caller with no link, so that the widget can be tried
     * before one is made. It reads nothing from the database.
     */
    private function example(?string $company): array
    {
        $size = ['one' => 1, 'two' => 7.3][$company] ?? 1;
        $on = fn (int $daysAgo) => now('Asia/Kathmandu')->subDays($daysAgo)->toDateString();
        $account = fn (string $name, float $balance, ?float $bank = null) => [
            'name' => $name, 'balance' => round($balance * $size, 2),
            'bank' => $bank === null ? null : round($bank * $size, 2), 'bankOn' => $bank === null ? null : $on(1),
        ];
        $transfer = fn (string $id, string $from, string $to, float $amount, int $daysAgo) => [
            'id' => $id, 'on' => $on($daysAgo), 'from' => $from, 'to' => $to, 'amount' => round($amount * $size, 2),
        ];

        return [
            ...$this->exampleHead($company),
            'accounts' => [
                $account('River Bank', 84250.5, 91030.75), $account('Savings', 60000), $account('Hill Bank', 18420, 18420),
                $account('Cash', 7350), $account('Phone wallet', 1280), $account('Card', -640),
            ],
            'transfers' => [
                $transfer('t1', 'River Bank', 'Cash', 15000, 1), $transfer('t2', 'River Bank', 'Phone wallet', 2000, 3),
                $transfer('t3', 'Hill Bank', 'Savings', 25000, 9),
            ],
        ];
    }

    private function exampleHead(?string $company): array
    {
        return [
            'at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'companies' => [['id' => 'one', 'name' => 'Example'], ['id' => 'two', 'name' => 'Example Traders Pvt. Ltd.']],
            'company' => $company === 'two' ? 'two' : 'one',
        ];
    }

    public function show(Request $request): JsonResponse
    {
        $link = $this->linkOf($request);

        return response()->json(['link' => $link->exists ? $this->present($link) : null]);
    }

    /**
     * Make the link, or replace it. The only time the full link is returned.
     *
     * The link shows its figures without the PIN, so the PIN is asked for here:
     * a session left open is not enough to make one.
     */
    public function issue(Request $request): JsonResponse
    {
        $link = $this->linkOf($request);
        $this->provePin($request);
        $url = $link->issue();

        return response()->json(['link' => $this->present($link->fresh()), 'url' => $url]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate(['enabled' => 'required|boolean']);
        $link = $this->linkOf($request);
        abort_unless($link->exists, 404);
        if ($validated['enabled'] && ! $link->enabled) {
            $this->provePin($request);
        }
        $link->fill($validated)->save();

        return response()->json(['link' => $this->present($link->fresh())]);
    }

    private function provePin(Request $request): void
    {
        $request->validate(['pin' => 'nullable|string|size:4']);
        $pin = UserPin::where('user_id', $request->user()->id)->where('is_set', true)->first();
        abort_unless($pin, 422, 'Set your PIN first, then make the link.');
        abort_unless(Hash::check((string) $request->input('pin'), $pin->pin_hash), 422, 'That PIN is not right.');
    }

    private function linkOf(Request $request): PhoneBalanceLink
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only a super admin can use this.');

        return PhoneBalanceLink::firstOrNew(['user_id' => $request->user()->id]);
    }

    /** The companies on their dashboard, their own finances first. */
    private function companiesOf(User $owner)
    {
        return $owner->companies()->get(['companies.id', 'companies.name', 'companies.profile', 'companies.is_archived'])
            ->reject(fn (Company $c) => $c->is_archived)
            ->sortBy(fn (Company $c) => [$c->profile === 'personal' ? 0 : 1, mb_strtolower($c->name)])
            ->values();
    }

    /** @return list<array{name: string, balance: float, bank: ?float, bankOn: ?string}> */
    private function accounts(Company $company, PaymentBalanceService $balances): array
    {
        return PaymentMethod::where('company_id', $company->id)->where('is_active', true)->get()
            ->map(function (PaymentMethod $m) use ($company, $balances) {
                $bank = $balances->bankSays($company->id, $m->bank_account_id);

                return [
                    'name' => $m->label,
                    'balance' => round((float) $balances->balanceFor($company->id, $m->key), 2),
                    'bank' => $bank['balance'] ?? null,
                    'bankOn' => $bank['date'] ?? null,
                ];
            })
            ->sort(fn (array $a, array $b) => [$b['balance'], $a['name']] <=> [$a['balance'], $b['name']])
            ->values()->all();
    }

    /** @return list<array{id: string, on: string, from: string, to: string, amount: float}> */
    private function transfers(Company $company): array
    {
        $names = PaymentMethod::where('company_id', $company->id)->pluck('label', 'key');
        $name = fn (?string $key) => $names[$key] ?? ucfirst(str_replace('_', ' ', (string) $key));

        return ContraEntry::where('company_id', $company->id)
            ->orderByDesc('date')->orderByDesc('created_at')->limit(self::TRANSFERS)->get()
            ->map(fn (ContraEntry $c) => [
                'id' => $c->id,
                'on' => $c->date->toDateString(),
                'from' => $name($c->from_method),
                'to' => $name($c->to_method),
                'amount' => (float) $c->amount,
            ])->all();
    }

    /** As the page sees it: never the link, which is not kept. */
    private function present(PhoneBalanceLink $link): array
    {
        return $link->only(['enabled', 'issued_at', 'last_read_at']);
    }
}
