<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankMatch;
use App\Models\BankTransaction;
use App\Services\Banking\BankMatchService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Suggested matches for a bank statement, and a person's answer to them. */
class BankMatchController extends Controller
{
    /** Half a year at a time: enough for any statement, and still quick. */
    private const LONGEST = 186;

    public function __construct(private readonly BankMatchService $matches) {}

    /** What each line of an account's statement looks to be for, over some days. */
    public function review(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $asked = $request->validate([
            'bank_account_id' => 'nullable|string',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            // Counts what is certain without listing it. A month of it is a
            // thousand lines, and nobody asks a connector to read those out.
            'exceptions_only' => 'nullable|boolean',
        ]);

        $account = $this->account($companyId, $asked['bank_account_id'] ?? null);
        if (! $account) {
            return response()->json(['message' => 'No bank account has a statement yet.', 'groups' => [], 'unmatched' => [], 'cashouts_without_payment' => []]);
        }

        $lines = BankTransaction::where('company_id', $companyId)->where('bank_account_id', $account->id);
        $to = CarbonImmutable::parse($asked['end_date'] ?? (clone $lines)->max('date') ?? now())->startOfDay();
        $from = isset($asked['start_date'])
            ? CarbonImmutable::parse($asked['start_date'])
            : $to->subDays(30);
        if ($from->diffInDays($to) > self::LONGEST) {
            return response()->json(['message' => 'Choose at most six months at a time.'], 422);
        }

        $review = $this->matches->review($account, $from, $to,
            namePay: $request->user()->hasFeatureAccess($companyId, 'salary', 'view'));
        if ($request->boolean('exceptions_only')) {
            $review['groups'] = array_values(array_filter($review['groups'], fn (array $g) => ! in_array($g['state'], ['certain', 'returned'], true)));
        }

        return response()->json($review);
    }

    public function confirm(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $asked = $request->validate([
            'bank_account_id' => 'required|string',
            'matches' => 'required|array|min:1|max:500',
            'matches.*.lines' => 'required|array|min:1|max:50',
            'matches.*.lines.*' => 'required|string',
            'matches.*.entries' => 'present|array|max:50',
            'matches.*.entries.*.type' => ['required', Rule::in(array_keys(BankMatchService::KINDS))],
            'matches.*.entries.*.id' => 'required|string',
            'matches.*.note' => 'nullable|string|max:500',
        ]);
        $account = BankAccount::where('company_id', $companyId)->findOrFail($asked['bank_account_id']);

        $result = $this->matches->confirm($account, $asked['matches'], $request->user());

        // One match on its own, refused, is an error to show. In a batch the
        // rest went through and the refusals come back beside them.
        return response()->json($result + ['message' => $result['refused'][0]['message'] ?? null],
            $result['confirmed'] === 0 ? 422 : 200);
    }

    public function undo(Request $request, string $companyId, string $matchId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $this->matches->undo(BankMatch::where('company_id', $companyId)->findOrFail($matchId));

        return response()->json(['message' => 'The match was taken back. No entry was changed.']);
    }

    /** The account asked for, or the one whose statement was uploaded last. */
    private function account(string $companyId, ?string $id): ?BankAccount
    {
        if ($id) {
            return BankAccount::where('company_id', $companyId)->findOrFail($id);
        }
        $latest = BankTransaction::where('company_id', $companyId)->whereNotNull('bank_account_id')->latest('date')->value('bank_account_id');

        return $latest ? BankAccount::where('company_id', $companyId)->find($latest) : null;
    }
}
