<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Services\Integrations\IntegrationSync;
use App\Support\IntegrationModules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Manage a company's connections to outside systems.
 *
 * Scoped on company_id in every query, like VendorController — the company in
 * the URL is the only company a request can reach.
 */
class IntegrationController extends Controller
{
    public function __construct(private readonly IntegrationSync $sync)
    {
    }

    /** The module catalogue, so the UI doesn't hardcode its own copy. */
    public function modules(Request $request, string $companyId): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $modules = [];
        foreach (IntegrationModules::all() as $key => $definition) {
            $modules[] = ['key' => $key, 'label' => $definition['label'], 'match_on' => $definition['match_on']];
        }

        return response()->json(['data' => $modules]);
    }

    public function index(Request $request, string $companyId): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connections = IntegrationConnection::query()
            ->where('company_id', $companyId)
            ->orderBy('name')
            ->get()
            ->map(fn (IntegrationConnection $c) => $this->present($c));

        return response()->json(['data' => $connections]);
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $data = $request->validate($this->rules(true));

        $signingSecret = IntegrationConnection::newSecret();

        $connection = IntegrationConnection::create($data + [
            'company_id' => $companyId,
            'signing_secret' => $signingSecret,
            'created_by' => $request->user()->id,
        ]);

        // The only time the signing secret is ever returned. It is not
        // recoverable afterwards — rotate to get a new one.
        return response()->json(
            $this->present($connection) + ['signing_secret' => $signingSecret],
            201
        );
    }

    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connection = $this->find($companyId, $id);
        $connection->update($request->validate($this->rules(false)));

        return response()->json($this->present($connection->fresh()));
    }

    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $this->find($companyId, $id)->delete();

        return response()->json(['message' => 'Connection removed.']);
    }

    /**
     * Issue new secrets. Both change together: the URL secret is what
     * identifies the caller and the signing secret is what proves it, so
     * rotating one while leaving the other is a half-measure that reads as
     * safer than it is.
     */
    public function rotate(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connection = $this->find($companyId, $id);
        $signingSecret = IntegrationConnection::newSecret();

        $connection->update([
            'inbound_secret' => IntegrationConnection::newSecret(),
            'signing_secret' => $signingSecret,
        ]);

        return response()->json(
            $this->present($connection->fresh()) + ['signing_secret' => $signingSecret]
        );
    }

    /** Pull now, rather than waiting for the schedule. */
    public function pull(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connection = $this->find($companyId, $id);

        if (! $connection->is_active || ! $connection->pull_enabled) {
            return response()->json(['message' => 'Pull is switched off for this connection.'], 422);
        }

        $result = $this->sync->pull($connection);

        return response()->json([
            'message' => "Pulled {$result['pulled']} record(s).",
        ] + $result);
    }

    public function events(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connection = $this->find($companyId, $id);

        $events = IntegrationEvent::query()
            ->where('connection_id', $connection->id)
            ->where('company_id', $companyId)
            ->orderByDesc('created_at')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($events);
    }

    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes|required';

        return [
            'name' => "{$required}|string|max:255",
            'target_url' => 'nullable|url|max:2048',
            'modules' => 'nullable|array',
            'modules.*' => ['string', Rule::in(IntegrationModules::keys())],
            'push_enabled' => 'boolean',
            'pull_enabled' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    private function find(string $companyId, string $id): IntegrationConnection
    {
        return IntegrationConnection::query()
            ->where('company_id', $companyId)
            ->findOrFail($id);
    }

    private function authorizeCompany(Request $request, string $companyId): void
    {
        if (! $request->user()?->hasCompanyAccess($companyId)) {
            abort(403, 'Unauthorized');
        }
    }

    /** @return array<string, mixed> */
    private function present(IntegrationConnection $connection): array
    {
        return [
            'id' => $connection->id,
            'name' => $connection->name,
            'target_url' => $connection->target_url,
            'modules' => $connection->syncableModules(),
            'push_enabled' => $connection->push_enabled,
            'pull_enabled' => $connection->pull_enabled,
            'is_active' => $connection->is_active,
            'last_push_at' => $connection->last_push_at,
            'last_pull_at' => $connection->last_pull_at,
            'inbound_url' => $connection->inboundUrl(),
            'inbound_secret_hint' => $connection->maskedInboundSecret(),
            'has_signing_secret' => (string) ($connection->signing_secret ?? '') !== '',
            'created_at' => $connection->created_at,
        ];
    }
}
