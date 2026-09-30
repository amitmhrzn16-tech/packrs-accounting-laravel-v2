<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Accounting\BackfillService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bring the ledger up to date with the company's own records.
 *
 * The books and the day-to-day data were built as two separate things. A
 * transaction, a salary payment, an advance, a day's cash, a COD settlement —
 * none of them post a journal entry when they are saved, so the trial balance
 * only knows about whatever has been converted. This is the conversion, on
 * demand, and it also runs nightly (routes/console.php).
 *
 * Safe to press twice: BackfillService skips any row already linked to an entry
 * by source_type/source_id, so a second run posts nothing and reports how much
 * it skipped.
 *
 * Gated on gl.journal.post rather than a mere edit, because this writes posted
 * journal entries — it is not a report, it changes the books.
 */
class LedgerRebuildController extends Controller
{
    public function __invoke(Request $request, string $companyId, BackfillService $backfill): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (! $request->user()->can('gl.journal.post')) {
            return response()->json([
                'message' => 'Rebuilding the ledger posts journal entries, which your role does not allow.',
            ], 403);
        }

        $company = Company::findOrFail($companyId);

        if ($company->accounts()->count() === 0) {
            return response()->json([
                'message' => 'This company has no chart of accounts yet, so there is nowhere to post. '
                    .'Provision one first.',
            ], 422);
        }

        $result = $backfill->run($company, $request->user());

        $migrated = 0;
        $skipped = 0;
        $errors = [];
        foreach ($result as $source => $counts) {
            $migrated += $counts['migrated'];
            $skipped += $counts['skipped'];
            foreach ($counts['errors'] as $error) {
                $errors[] = $error + ['source' => $source];
            }
        }

        return response()->json([
            'by_source' => $result,
            'migrated' => $migrated,
            'skipped' => $skipped,
            'errors' => $errors,
            'message' => $migrated === 0 && $errors === []
                ? 'The ledger was already up to date.'
                : sprintf(
                    '%d entr%s posted, %d already recorded.',
                    $migrated,
                    $migrated === 1 ? 'y' : 'ies',
                    $skipped,
                ),
        ]);
    }
}
