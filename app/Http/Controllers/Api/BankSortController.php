<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankSort;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\PaymentMethod;
use App\Services\Banking\BankLineSorter;
use App\Services\Banking\StatementLines;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Bank lines added without a file, and many of them sorted at once. */
class BankSortController extends Controller
{
    public function __construct(private readonly BankLineSorter $sorter) {}

    /** Lines from anywhere but a statement file, like the bank's own mails. */
    public function addLines(Request $request, string $companyId, StatementLines $statement): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $asked = $request->validate([
            'bank_account_id' => 'required|string',
            'name' => 'nullable|string|max:255',
            'lines' => 'required|array|min:1|max:500',
            'lines.*.date' => 'required|date_format:Y-m-d',
            'lines.*.description' => 'required|string|max:1000',
            'lines.*.debit' => 'nullable|numeric|min:0',
            'lines.*.credit' => 'nullable|numeric|min:0',
            'lines.*.balance' => 'nullable|numeric',
        ]);
        $account = $this->account($companyId, $asked['bank_account_id']);

        $lines = array_map(fn (array $line) => [
            'date' => $line['date'], 'description' => $line['description'],
            'debit' => round((float) ($line['debit'] ?? 0), 2), 'credit' => round((float) ($line['credit'] ?? 0), 2),
            'balance' => round((float) ($line['balance'] ?? 0), 2),
        ], array_values($asked['lines']));
        foreach ($lines as $i => $line) {
            if (($line['debit'] > 0) === ($line['credit'] > 0)) {
                return response()->json(['message' => 'Line '.($i + 1).' needs an amount out or an amount in, and not both.'], 422);
            }
        }

        return DB::transaction(function () use ($request, $companyId, $account, $asked, $lines, $statement) {
            $batch = ImportBatch::create([
                'company_id' => $companyId, 'file_name' => $asked['name'] ?? 'Added by hand', 'file_type' => 'lines',
                'imported_by' => $request->user()->id, 'imported_at' => now(),
            ]);
            $done = $statement->add($account, $batch, $lines);
            if ($done['added'] === 0) {
                $batch->delete();
            }

            return response()->json($done + ['import_batch_id' => $done['added'] ? $batch->id : null], 201);
        });
    }

    /** Which open lines fit, before anything is done with them. */
    public function preview(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $asked = $request->validate(['bank_account_id' => 'required|string'] + $this->which());

        return response()->json($this->sorter->preview($this->account($companyId, $asked['bank_account_id']), $asked));
    }

    public function sort(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $asked = $request->validate([
            'bank_account_id' => 'required|string',
            'category_id' => 'required_without:other_method|nullable|string',
            'other_method' => 'required_without:category_id|prohibits:category_id|nullable|string',
            'lines' => 'required|integer|min:1',
            'total' => 'required|numeric|min:0.01',
            'approve' => 'nullable|boolean',
        ] + $this->which());

        $approve = (bool) ($asked['approve'] ?? false);
        if ($approve && ! $request->user()->canApprove($companyId)) {
            return response()->json(['message' => 'Only admins or accountants can approve entries'], 403);
        }

        $as = isset($asked['category_id'])
            ? Category::where('company_id', $companyId)->findOrFail($asked['category_id'])
            : PaymentMethod::where('company_id', $companyId)->where('is_active', true)->where('key', $asked['other_method'])->firstOrFail();

        return $this->orRefuse(fn () => response()->json($this->sorter->sort(
            $this->account($companyId, $asked['bank_account_id']), $asked, $as,
            (int) $asked['lines'], (float) $asked['total'], $request->user(), $approve,
        ), 201));
    }

    public function undoSort(Request $request, string $companyId, string $sortId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $sort = BankSort::where('company_id', $companyId)->findOrFail($sortId);

        return $this->orRefuse(fn () => response()->json(['lines_open_again' => $this->sorter->undo($sort, $request->user())]));
    }

    public function removeImport(Request $request, string $companyId, string $batchId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $batch = ImportBatch::where('company_id', $companyId)->findOrFail($batchId);

        return $this->orRefuse(fn () => response()->json(['lines_removed' => $this->sorter->removeImport($batch)]));
    }

    /** @return array<string, string> */
    private function which(): array
    {
        return [
            'direction' => 'required|in:in,out',
            'contains' => 'nullable|string|max:255',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ];
    }

    private function account(string $companyId, string $id): BankAccount
    {
        return BankAccount::where('company_id', $companyId)->findOrFail($id);
    }

    private function orRefuse(Closure $work): JsonResponse
    {
        try {
            return $work();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
