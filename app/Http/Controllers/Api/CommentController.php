<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\TransactionComment;
use Illuminate\Http\Request;

class CommentController extends Controller
{
    /**
     * List comments for a transaction with user info.
     *
     * Route: GET /companies/{companyId}/transactions/{transactionId}/comments
     * Both route params must be declared so Laravel binds them positionally.
     */
    public function index(Request $request, $companyId, $transactionId)
    {
        Transaction::where('company_id', $companyId)->findOrFail($transactionId);

        $comments = TransactionComment::where('transaction_id', $transactionId)
            ->orderBy('created_at', 'desc')
            ->with('user')
            ->paginate(50);

        return response()->json($comments);
    }

    /**
     * Add comment to transaction.
     */
    public function store(Request $request, $companyId, $transactionId)
    {
        Transaction::where('company_id', $companyId)->findOrFail($transactionId);

        $validated = $request->validate([
            'comment' => 'required|string|max:5000',
        ]);

        $comment = TransactionComment::create([
            'transaction_id' => $transactionId,
            'user_id' => auth()->id(),
            'content' => $validated['comment'],
        ]);

        return response()->json($comment->load('user'), 201);
    }

    /**
     * Get comment counts for multiple transactions.
     * Accepts UUID strings (transactions use UUID primary keys).
     */
    public function commentCounts(Request $request)
    {
        $validated = $request->validate([
            'transaction_ids' => 'required|array',
            'transaction_ids.*' => 'string|exists:transactions,id',
        ]);

        $counts = TransactionComment::whereIn('transaction_id', $validated['transaction_ids'])
            ->selectRaw('transaction_id, COUNT(*) as count')
            ->groupBy('transaction_id')
            ->pluck('count', 'transaction_id');

        // Ensure all requested IDs are in the response
        $result = [];
        foreach ($validated['transaction_ids'] as $id) {
            $result[$id] = $counts[$id] ?? 0;
        }

        return response()->json($result);
    }
}
