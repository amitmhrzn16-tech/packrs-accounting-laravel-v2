<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TransactionComment;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /**
     * Recent comment notifications across companies the user can access.
     */
    public function comments(Request $request)
    {
        $user = $request->user();

        // Super admins see everything; others see comments on transactions in their companies.
        $companyIds = $user->isSuperAdmin()
            ? null
            : $user->companies()->pluck('companies.id')->all();

        $query = TransactionComment::with(['user', 'transaction.company'])
            ->where('user_id', '!=', $user->id) // exclude user's own comments
            ->orderByDesc('created_at')
            ->limit(20);

        if ($companyIds !== null) {
            $query->whereHas('transaction', function ($q) use ($companyIds) {
                $q->whereIn('company_id', $companyIds);
            });
        }

        $comments = $query->get();

        $notifications = $comments->map(function ($c) {
            $t = $c->transaction;

            return [
                'id' => $c->id,
                'transaction_id' => $c->transaction_id,
                'user_id' => $c->user_id,
                'user_name' => $c->user?->name,
                'comment' => $c->comment,
                'created_at' => $c->created_at,
                'txn_type' => $t?->type,
                'txn_amount' => $t?->amount,
                'txn_particulars' => $t?->particulars,
                'txn_date' => $t?->date,
                'company_id' => $t?->company_id,
                'company_name' => $t?->company?->name,
            ];
        });

        return response()->json(['notifications' => $notifications]);
    }
}
