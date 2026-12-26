<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CodCashout;
use App\Models\VendorHold;
use App\Services\Dms\Invoices\VendorHolds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** COD kept back from vendors: what is held, holding more, and paying it out. */
class VendorHoldController extends Controller
{
    public function __construct(private readonly VendorHolds $holds) {}

    /** GET …/vendor-holds: what is still held, the oldest first, and the last ones that ended. */
    public function index(string $companyId): JsonResponse
    {
        $all = VendorHold::where('company_id', $companyId)->with(['cashout:id,invoice_no,status', 'release:id,invoice_no,status'])
            ->orderBy('held_on')->orderBy('created_at')->get();
        [$held, $ended] = $all->partition(fn (VendorHold $h) => $h->state() === 'held');

        return response()->json([
            'held' => $held->map($this->present(...))->values(),
            'total' => round($held->sum('amount'), 2),
            'ended' => $ended->sortByDesc('updated_at')->take(20)->map($this->present(...))->values(),
        ]);
    }

    /** POST …/cod-cashouts/{id}/hold */
    public function store(Request $request, string $companyId, string $id): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'reason' => ['required', 'string', 'max:255']]);
        $cashout = CodCashout::where('company_id', $companyId)->findOrFail($id);

        return $this->answer(fn () => $this->holds->hold($cashout, (float) $data['amount'], $data['reason'], $request->user()->id), 201);
    }

    /** POST …/vendor-holds/{id}/release: a waiting cashout for it. */
    public function release(Request $request, string $companyId, string $id): JsonResponse
    {
        $hold = VendorHold::where('company_id', $companyId)->findOrFail($id);

        return $this->answer(fn () => $this->holds->release($hold, $request->user()->id));
    }

    /** POST …/vendor-holds/{id}/cancel: back on the cashout it came off. */
    public function cancel(string $companyId, string $id): JsonResponse
    {
        $hold = VendorHold::where('company_id', $companyId)->findOrFail($id);

        return $this->answer(fn () => $this->holds->cancel($hold));
    }

    private function answer(\Closure $do, int $status = 200): JsonResponse
    {
        try {
            return response()->json($this->present($do()), $status);
        } catch (RuntimeException $e) {
            if ($e::class !== RuntimeException::class) {
                throw $e;
            }

            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** @return array<string, mixed> */
    private function present(VendorHold $h): array
    {
        return $h->only(['id', 'vendor_name', 'amount', 'reason', 'reference_no', 'cod_cashout_id', 'released_cashout_id']) + [
            'held_on' => $h->held_on->toDateString(),
            'state' => $h->state(),
            'cashout_no' => $h->cashout?->invoice_no,
            'release_no' => $h->state() === 'released' ? $h->release?->invoice_no : null,
            // Before its cashout is paid, a mistake can still be put back on it.
            'can_cancel' => $h->state() === 'held' && $h->cashout?->status === 'pending',
        ];
    }
}
