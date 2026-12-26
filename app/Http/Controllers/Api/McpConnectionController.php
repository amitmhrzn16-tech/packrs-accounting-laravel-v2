<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mcp\McpTool;
use App\Mcp\ScopedTools;
use App\Mcp\ToolRegistry;
use App\Models\Company;
use App\Models\EntryLog;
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
                'scope' => $c->scope,
                'is_active' => $c->is_active,
                'can_write' => $c->can_write,
                'last_used_at' => $c->last_used_at?->toDateTimeString(),
                'created_at' => $c->created_at?->toDateTimeString(),
                'is_mine' => $c->user_id === $user->id,
                // Only where the list is already everybody's; on your own list
                // naming you back is noise.
                'owner' => $all ? $c->user?->name ?? $c->user?->email : null,
            ])->values(),
            'sees_everyone' => $all,
            'can_allow_writing' => $all,
            'url' => McpConnection::addressFor(Company::findOrFail($companyId)),
        ]);
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'scope' => ['nullable', 'in:'.implode(',', McpConnection::SCOPES)],
        ]);
        $scope = $validated['scope'] ?? null;

        $user = $request->user();
        $company = Company::findOrFail($companyId);
        $forSupport = $scope === McpConnection::SUPPORT_SITE;
        // It shows every vendor's money to another system, so an admin decides that.
        abort_if($forSupport && ! $this->isAdmin($request, $companyId), 403, 'Only a company admin can make the support system\'s key.');

        ['connection' => $connection, 'token' => $token] = McpConnection::issue(
            $companyId, $user->id, trim($validated['name']), $user->id, $scope,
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

        $tools = $forSupport ? collect() : collect((ScopedTools::for($scope) ?? app(ToolRegistry::class))->all())->map(fn (McpTool $tool) => [
            'name' => $tool->name,
            'title' => $tool->title,
            'allowed' => ($reason = $tool->deniedReason($user, $companyId)) === null,
            'reason' => $reason,
        ])->values();

        return response()->json([
            'id' => $connection->id,
            'name' => $connection->name,
            'scope' => $connection->scope,
            // The only time it is ever returned. Only a hash is stored.
            'token' => $token,
            'url' => $forSupport ? url('/') : McpConnection::addressFor($company),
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
        $connection->update(['is_active' => false, 'can_write' => false]);

        return response()->json(['message' => 'Connector revoked. It stops working on its next request.']);
    }

    /**
     * Let a connector add and approve entries, or take that back.
     *
     * Turning it on is an admin's to do, and is done to one connector at a
     * time: a connector reads with its owner's access from the day it is
     * issued, and writing with it is a second decision, made by whoever runs
     * the company. It still never does more than its owner could in the app.
     * Turning it off is anybody's who could revoke it.
     *
     * The token does not change, so nothing has to be set up again in Claude.
     */
    public function writing(Request $request, string $companyId, string $id): JsonResponse
    {
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = (bool) $validated['enabled'];
        $admin = $this->isAdmin($request, $companyId);

        $connection = McpConnection::where('company_id', $companyId)->findOrFail($id);

        if ($connection->user_id !== $request->user()->id && ! $admin) {
            abort(404);
        }
        if ($enabled && ! $admin) {
            abort(403, 'Only a company admin can let a connector make changes.');
        }
        if ($enabled && ! $connection->is_active) {
            return response()->json(['message' => 'This connector has been revoked.'], 422);
        }

        if ($enabled && $connection->scope === McpConnection::SUPPORT_SITE) {
            return response()->json(['message' => 'The support system only reads.'], 422);
        }

        if ($connection->can_write !== $enabled) {
            $connection->update([
                'can_write' => $enabled,
                'write_changed_by' => $request->user()->id,
                'write_changed_at' => now(),
            ]);

            EntryLog::create([
                'company_id' => $companyId,
                'module' => 'mcp_connections',
                'entry_id' => $connection->id,
                'action' => $enabled ? 'writing_allowed' : 'writing_stopped',
                'performed_by' => $request->user()->id,
                'performed_by_type' => 'user',
                'performed_by_name' => $request->user()->name,
                'notes' => "Claude connector \"{$connection->name}\"",
                'created_at' => now(),
            ]);
        }

        return response()->json([
            'can_write' => $enabled,
            'message' => $enabled
                ? 'This connector can now add and approve entries.'
                : 'This connector only reads now.',
        ]);
    }

    private function isAdmin(Request $request, string $companyId): bool
    {
        $user = $request->user();

        return $user->role === 'super_admin' || $user->companyRole($companyId) === 'company_admin';
    }
}
