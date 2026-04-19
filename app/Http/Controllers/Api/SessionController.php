<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $currentSessionId = $request->session()->getId();
        $user = $request->user();

        $sessions = DB::table('sessions')
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity']);

        return response()->json([
            'sessions' => $sessions->map(fn ($s) => [
                'id' => $s->id,
                'ip_address' => $s->ip_address,
                'user_agent' => $s->user_agent,
                'last_activity' => (int) $s->last_activity,
                'is_current' => $s->id === $currentSessionId,
            ]),
        ]);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $currentSessionId = $request->session()->getId();

        if ($id === $currentSessionId) {
            return response()->json(['error' => 'Cannot revoke the current session. Use /auth/logout instead.'], 400);
        }

        $deleted = DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('id', $id)
            ->delete();

        return response()->json(['revoked' => $deleted > 0]);
    }

    public function revokeOthers(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentSessionId = $request->session()->getId();

        $deleted = DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('id', '!=', $currentSessionId)
            ->delete();

        return response()->json(['revoked_count' => $deleted]);
    }
}
