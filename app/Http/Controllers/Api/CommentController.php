<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TransactionComment;
use App\Models\Transaction;
use Illuminate\Http\Request;

class CommentController extends Controller
{
    /**
     * List comments for a transaction with user info
     */
    public function index($transactionId)
    {
        $transaction = Transaction::findOrFail($transactionId);

        $comments = TransactionComment::where('transaction_id', $transactionId)
            ->orderBy('created_at', 'desc')
            ->with('user')
            ->paginate(50);

        return response()->json($comments);
    }

    /**
     * Add comment to transaction
     */
    public function store(Request $request, $transactionId)
    {
        $transaction = Transaction::findOrFail($transactionId);

        $validated = $request->validate([
            'comment' => 'required|string|max:5000',
        ]);

        $comment = TransactionComment::create([
            'transaction_id' => $transactionId,
            'user_id' => auth()->id(),
            'comment' => $validated['comment'],
        ]);

        return response()->json($comment->load('user'), 201);
    }

    /**
     * Get comment counts for multiple transactions
     * Accept array of transaction IDs, return count per ID
     */
    public function commentCounts(Request $request)
    {
        $validated = $request->validate([
            'transaction_ids' => 'required|array',
            'transaction_ids.*' => 'integer|exists:transactions,id',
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
