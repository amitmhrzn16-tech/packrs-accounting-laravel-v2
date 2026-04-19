<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Accounting\PostingException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Accounting\StoreJournalEntryRequest;
use App\Models\JournalEntry;
use App\Services\Accounting\JournalLineDraft;
use App\Services\Accounting\PostingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class JournalEntryController extends Controller
{
    public function __construct(private readonly PostingService $posting) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeFor($request, 'gl.journal.view');

        $from = $request->query('from');
        $to = $request->query('to');
        $posted = $request->query('posted');

        $entries = JournalEntry::query()
            ->with(['lines.account:id,code,name_en', 'createdBy:id,name'])
            ->when($from, fn ($q) => $q->where('entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('entry_date', '<=', $to))
            ->when($posted !== null, fn ($q) => $q->where('is_posted', filter_var($posted, FILTER_VALIDATE_BOOLEAN)))
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->paginate((int) ($request->query('per_page', 50)));

        return response()->json($entries);
    }

    public function show(Request $request, string $companyId, int $entryId): JsonResponse
    {
        $this->authorizeFor($request, 'gl.journal.view');

        $entry = JournalEntry::query()
            ->with(['lines.account:id,code,name_en,type', 'createdBy:id,name', 'postedBy:id,name', 'fiscalPeriod'])
            ->findOrFail($entryId);

        return response()->json($entry);
    }

    public function store(StoreJournalEntryRequest $request): JsonResponse
    {
        $data = $request->validated();
        $company = app('currentCompany');
        $user = $request->user();

        $lines = collect($data['lines'])->map(fn ($l) => JournalLineDraft::fromArray($l))->all();
        $entryDate = CarbonImmutable::parse($data['entry_date']);

        try {
            $entry = ($data['is_posted'] ?? false)
                ? $this->posting->post(
                    company: $company,
                    entryDate: $entryDate,
                    currencyId: (int) $data['currency_id'],
                    exchangeRate: (string) $data['exchange_rate'],
                    lines: $lines,
                    memo: $data['memo'] ?? null,
                    createdBy: $user,
                )
                : $this->posting->draft(
                    company: $company,
                    entryDate: $entryDate,
                    currencyId: (int) $data['currency_id'],
                    exchangeRate: (string) $data['exchange_rate'],
                    lines: $lines,
                    memo: $data['memo'] ?? null,
                    createdBy: $user,
                );
        } catch (PostingException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($entry, 201);
    }

    public function post(Request $request, string $companyId, int $entryId): JsonResponse
    {
        if (! $request->user()?->can('gl.journal.post')) {
            abort(403);
        }

        $entry = JournalEntry::query()->findOrFail($entryId);

        try {
            $entry = $this->posting->postDraft($entry, $request->user());
        } catch (PostingException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($entry->fresh(['lines.account']));
    }

    public function reverse(Request $request, string $companyId, int $entryId): JsonResponse
    {
        if (! $request->user()?->can('gl.journal.reverse')) {
            abort(403);
        }

        $data = $request->validate([
            'reversal_date' => ['required', 'date'],
            'memo' => ['nullable', 'string', 'max:1000'],
        ]);

        $entry = JournalEntry::query()->findOrFail($entryId);

        try {
            $reversal = $this->posting->reverse(
                $entry,
                CarbonImmutable::parse($data['reversal_date']),
                $data['memo'] ?? null,
                $request->user(),
            );
        } catch (PostingException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($reversal, 201);
    }

    private function authorizeFor(Request $request, string $permission): void
    {
        if (! $request->user()?->can($permission)) {
            abort(403);
        }
    }
}
