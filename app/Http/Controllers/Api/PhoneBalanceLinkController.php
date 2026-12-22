<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\ContraEntry;
use App\Models\PaymentMethod;
use App\Models\PhoneBalanceLink;
use App\Models\User;
use App\Services\PaymentBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A super admin's account balances on their phone.
 *
 * `read` is the link itself and has no sign-in: the secret in the path proves
 * the caller, as with the NCM balance link. It answers for one company at a
 * time, and asks each time whether the owner may still see it. It changes
 * nothing but the time it was last read.
 */
class PhoneBalanceLinkController extends Controller
{
    private const TRANSFERS = 10;

    public function read(Request $request, PaymentBalanceService $balances, string $secret): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow'];

        $link = PhoneBalanceLink::bySecret($secret);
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

        // Named one by one: no account number, person or note can end up here.
        return response()->json([
            'at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'companies' => $companies->map(fn (Company $c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'company' => $company?->id,
            'accounts' => $company ? $this->accounts($company, $balances) : [],
            'transfers' => $company ? $this->transfers($company) : [],
        ], 200, $headers);
    }

    public function show(Request $request): JsonResponse
    {
        $link = $this->linkOf($request);

        return response()->json(['link' => $link->exists ? $this->present($link) : null]);
    }

    /** Make the link, or replace it. The only time the full link is returned. */
    public function issue(Request $request): JsonResponse
    {
        $link = $this->linkOf($request);
        $url = $link->issue();

        return response()->json(['link' => $this->present($link->fresh()), 'url' => $url]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate(['enabled' => 'required|boolean']);
        $link = $this->linkOf($request);
        abort_unless($link->exists, 404);
        $link->fill($validated)->save();

        return response()->json(['link' => $this->present($link->fresh())]);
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
