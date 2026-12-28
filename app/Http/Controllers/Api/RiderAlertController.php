<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderAlert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** The signed-in rider's own alerts. */
class RiderAlertController extends Controller
{
    /** GET /api/rider/alerts */
    public function index(): JsonResponse
    {
        $mine = RiderAlert::where('staff_id', Auth::guard('staff')->id());

        return response()->json([
            'unread' => (clone $mine)->whereNull('read_at')->count(),
            'alerts' => $mine->latest()->limit(30)->get(['id', 'kind', 'title', 'body', 'link', 'read_at', 'created_at']),
        ]);
    }

    /** POST /api/rider/alerts/read: the ones named, or all of them. */
    public function read(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['nullable', 'array', 'max:100'], 'ids.*' => ['uuid']]);
        RiderAlert::where('staff_id', Auth::guard('staff')->id())->whereNull('read_at')
            ->when(isset($data['ids']), fn ($q) => $q->whereIn('id', $data['ids']))
            ->update(['read_at' => now()]);

        return $this->index();
    }
}
