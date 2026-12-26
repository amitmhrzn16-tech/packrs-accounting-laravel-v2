<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EntryLog;
use App\Models\Vendor;
use App\Models\VendorKey;
use App\Models\VendorKeyUse;
use App\Services\Vendors\Keys\VendorScope;
use App\Services\Vendors\Keys\VendorTools;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Vendor companies and their keys. Admins only: a key shows money to somebody outside. */
class VendorKeyController extends Controller
{
    public function index(Request $request, string $companyId): JsonResponse
    {
        $this->adminsOnly($request, $companyId);
        $keys = VendorKey::with('vendor')->where('company_id', $companyId)->orderByRaw('ended_at IS NOT NULL')->orderByDesc('created_at')->get();
        $today = VendorKeyUse::whereIn('vendor_key_id', $keys->modelKeys())
            ->where('created_at', '>=', CarbonImmutable::now('Asia/Kathmandu')->startOfDay()->utc())
            ->selectRaw('vendor_key_id, COUNT(*) as n')->groupBy('vendor_key_id')->pluck('n', 'vendor_key_id');

        return response()->json([
            'data' => $keys->map(fn (VendorKey $k) => $this->shown($k) + ['used_today' => (int) ($today[$k->id] ?? 0)])->values(),
            'tools' => collect(VendorTools::all())->map(fn (array $t, string $name) => ['name' => $name, 'title' => $t['title'], 'about' => $t['about'], 'writes' => $t['writes']])->values(),
            'vendors' => Vendor::where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map->only(['id', 'name']),
            'address' => url('/api/vendor'),
        ]);
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $this->adminsOnly($request, $companyId);
        $in = $request->validate([
            'vendor_id' => ['nullable', 'required_without:new_vendor', 'prohibits:new_vendor', Rule::exists('vendors', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'new_vendor.name' => ['required_without:vendor_id', 'string', 'max:255'],
            'new_vendor.phone' => ['nullable', 'string', 'max:20'],
            'new_vendor.email' => ['nullable', 'email', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
        ] + $this->rules());

        return DB::transaction(function () use ($request, $companyId, $in) {
            $vendor = isset($in['vendor_id']) ? Vendor::findOrFail($in['vendor_id']) : $this->newVendor($request, $companyId, $in['new_vendor']);
            $key = new VendorKey([
                'company_id' => $companyId, 'vendor_id' => $vendor->id, 'name' => trim($in['name']),
                'tools' => array_values(array_unique($in['tools'] ?? [])), 'daily_limit' => $in['daily_limit'] ?? 1000, 'created_by' => $request->user()->id,
            ]);
            $token = $key->renew();
            $key->save();
            $this->log($request, $key, 'created');

            return response()->json($this->shown($key->load('vendor')) + ['token' => $token], 201);
        });
    }

    /** Change its tools, its limit or its name, or pause it. The key itself stays the same. */
    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        $key = $this->find($request, $companyId, $id);
        $in = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:255'], 'paused' => ['sometimes', 'boolean']] + $this->rules());

        $key->fill(array_intersect_key($in, array_flip(['name', 'daily_limit'])));
        if (array_key_exists('tools', $in)) {
            $key->tools = array_values(array_unique($in['tools']));
        }
        if (array_key_exists('paused', $in)) {
            $key->paused_at = $in['paused'] ? ($key->paused_at ?? now()) : null;
        }
        $changed = array_keys($key->getDirty());
        $key->save();
        if ($changed) {
            $this->log($request, $key, 'updated', implode(', ', $changed));
        }

        return response()->json($this->shown($key));
    }

    /** A new secret for the same vendor and tools. The old one stops at once. */
    public function replace(Request $request, string $companyId, string $id): JsonResponse
    {
        $key = $this->find($request, $companyId, $id);
        $token = $key->renew();
        $key->save();
        $this->log($request, $key, 'replaced');

        return response()->json($this->shown($key) + ['token' => $token]);
    }

    /** For good. The row stays, so the list can still say when it was last used. */
    public function end(Request $request, string $companyId, string $id): JsonResponse
    {
        $key = $this->find($request, $companyId, $id);
        $key->update(['ended_at' => now()]);
        $this->log($request, $key, 'ended');

        return response()->json($this->shown($key));
    }

    public function uses(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->adminsOnly($request, $companyId);
        $key = VendorKey::where('company_id', $companyId)->findOrFail($id);

        return response()->json(['data' => $key->uses()->latest('id')->limit(50)->get(['tool', 'outcome', 'ip', 'created_at'])]);
    }

    private function rules(): array
    {
        return [
            'tools' => ['sometimes', 'array'],
            'tools.*' => [Rule::in(array_keys(VendorTools::all()))],
            'daily_limit' => ['sometimes', 'integer', 'min:1', 'max:20000'],
        ];
    }

    private function find(Request $request, string $companyId, string $id): VendorKey
    {
        $this->adminsOnly($request, $companyId);
        $key = VendorKey::with('vendor')->where('company_id', $companyId)->findOrFail($id);
        abort_if($key->ended_at !== null, 422, 'This key has ended. Make a new one.');

        return $key;
    }

    /** A vendor record and nothing more: no login, no books and no modules of its own. */
    private function newVendor(Request $request, string $companyId, array $new): Vendor
    {
        $name = trim($new['name']);
        abort_if(Vendor::where('company_id', $companyId)->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])->exists(), 422,
            'A vendor with this name is already here. Please choose it from the list.');

        return Vendor::create(['company_id' => $companyId, 'name' => $name, 'phone' => $new['phone'] ?? null, 'email' => $new['email'] ?? null,
            'is_active' => true, 'created_by' => $request->user()->id]);
    }

    private function shown(VendorKey $key): array
    {
        return [
            'id' => $key->id,
            'name' => $key->name,
            'vendor_id' => $key->vendor_id,
            'vendor' => $key->vendor?->name,
            'ends_with' => $key->token_end,
            'tools' => $key->tools ?? [],
            'daily_limit' => $key->daily_limit,
            'state' => $key->state(),
            'last_used_at' => $key->last_used_at?->toIso8601String(),
            // Payments and COD are matched by name, so they stay shut until this is sorted out.
            'name_is_shared' => $key->vendor && (new VendorScope($key->vendor))->nameIsShared(),
        ];
    }

    private function log(Request $request, VendorKey $key, string $action, ?string $what = null): void
    {
        EntryLog::create([
            'company_id' => $key->company_id, 'module' => 'vendor_keys', 'entry_id' => $key->id, 'action' => $action,
            'performed_by' => $request->user()->id, 'performed_by_type' => 'user', 'performed_by_name' => $request->user()->name,
            'notes' => "Vendor key \"{$key->name}\"".($what ? " ({$what})" : ''), 'created_at' => now(),
        ]);
    }

    private function adminsOnly(Request $request, string $companyId): void
    {
        $user = $request->user();
        abort_unless($user->role === 'super_admin' || $user->companyRole($companyId) === 'company_admin', 403, 'Only a company admin can manage vendor keys.');
    }
}
