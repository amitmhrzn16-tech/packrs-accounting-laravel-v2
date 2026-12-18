<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mcp\McpTool;
use App\Mcp\ToolRegistry;
use App\Models\Company;
use App\Models\McpConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Issuing a Claude connector from the browser, because a console is not
 * something everybody has.
 *
 * `mcp:connection` was always a stopgap — its own docblock said a screen
 * should come once it was clear who may mint one. It is clear: a connector
 * carries the access of the person it names and not one permission more, so
 * the person who may hold one is the person it is for. Nobody is escalated by
 * being handed their own access in another shape.
 *
 * So anybody with access to the company may issue one FOR THEMSELVES. The user
 * is taken from the session and never from the request: a field naming somebody
 * else would be a way to mint a credential that acts as them, which is the one
 * thing this must not be.
 *
 * A company admin additionally sees and may revoke everybody's. These are
 * long-lived bearer tokens on their books — unlike a browser session they do
 * not expire and do not stop at 2FA — so somebody has to be able to see the
 * list and end one.
 */
class McpConnectionController extends Controller
{
    public function index(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        $all = $this->isAdmin($request, $companyId);

        $connections = McpConnection::with('user:id,name,email')
            ->where('company_id', $companyId)
            ->when(! $all, fn ($q) => $q->where('user_id', $user->id))
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'data' => $connections->map(fn (McpConnection $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'is_active' => $c->is_active,
                'last_used_at' => $c->last_used_at?->toDateTimeString(),
                'created_at' => $c->created_at?->toDateTimeString(),
                'is_mine' => $c->user_id === $user->id,
                // Only where the list is already everybody's; on your own list
                // naming you back is noise.
                'owner' => $all ? $c->user?->name ?? $c->user?->email : null,
            ])->values(),
            'sees_everyone' => $all,
            'url' => url('/api/mcp'),
        ]);
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        $company = Company::findOrFail($companyId);

        ['connection' => $connection, 'token' => $token] = McpConnection::issue(
            $companyId, $user->id, trim($validated['name']), $user->id,
        );

        /*
         | The tools it can answer, worked out now rather than discovered later.
         |
         | A connector carries its owner's access and nothing more, so one
         | issued to somebody without the grants is empty — and from Claude's
         | end empty is indistinguishable from broken. Saying which gate closed
         | puts the answer in front of the person who can act on it, at the
         | moment they are already thinking about it.
         */
        app()->instance('currentCompany', $company);
        setPermissionsTeamId($companyId);

        $tools = collect(app(ToolRegistry::class)->all())->map(fn (McpTool $tool) => [
            'name' => $tool->name,
            'title' => $tool->title,
            'allowed' => ($reason = $tool->deniedReason($user, $companyId)) === null,
            'reason' => $reason,
        ])->values();

        return response()->json([
            'id' => $connection->id,
            'name' => $connection->name,
            // The only time it is ever returned. Only a hash is stored.
            'token' => $token,
            'url' => url('/api/mcp'),
            'tools' => $tools,
            'allowed_count' => $tools->where('allowed', true)->count(),
        ], 201);
    }

    public function revoke(Request $request, string $companyId, string $id): JsonResponse
    {
        $connection = McpConnection::where('company_id', $companyId)->findOrFail($id);

        // Yours, or anybody's if you run the company. Somebody else's is not
        // yours to end, and a 404 rather than a 403 keeps a stranger's
        // connector from being something you can confirm the existence of.
        if ($connection->user_id !== $request->user()->id && ! $this->isAdmin($request, $companyId)) {
            abort(404);
        }

        // Not deleted. The row stays so the list can still show it, and when
        // it was last used — which is the question somebody asks after
        // revoking one in a hurry.
        $connection->update(['is_active' => false]);

        return response()->json(['message' => 'Connector revoked. It stops working on its next request.']);
    }

    private function isAdmin(Request $request, string $companyId): bool
    {
        $user = $request->user();

        return $user->role === 'super_admin' || $user->companyRole($companyId) === 'company_admin';
    }
}
