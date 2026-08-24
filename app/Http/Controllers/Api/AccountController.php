<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accounting\StoreAccountRequest;
use App\Http\Requests\Accounting\UpdateAccountRequest;
use App\Models\Account;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeFor($request, 'gl.account.view');

        $accounts = Account::query()
            ->orderBy('code')
            ->get(['id', 'code', 'name_en', 'name_ne', 'type', 'subtype', 'normal_balance', 'parent_id', 'currency_id', 'is_active', 'is_system', 'is_control', 'control_type']);

        return response()->json([
            'data' => $accounts,
        ]);
    }

    public function tree(Request $request): JsonResponse
    {
        $this->authorizeFor($request, 'gl.account.view');

        $all = Account::query()
            ->orderBy('code')
            ->get(['id', 'code', 'name_en', 'name_ne', 'type', 'subtype', 'normal_balance', 'parent_id', 'currency_id', 'is_active', 'is_system', 'is_control', 'control_type'])
            ->all();

        $byParent = [];
        foreach ($all as $a) {
            $byParent[$a->parent_id ?? 'root'][] = $a->toArray();
        }

        $build = function (string|int $parentKey) use (&$build, $byParent) {
            $nodes = $byParent[$parentKey] ?? [];
            foreach ($nodes as &$node) {
                $node['children'] = $build($node['id']);
            }

            return $nodes;
        };

        return response()->json([
            'data' => $build('root'),
        ]);
    }

    public function store(StoreAccountRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['normal_balance'] = in_array($data['type'], ['asset', 'expense'], true) ? 'debit' : 'credit';
        $data['is_system'] = false;

        $account = Account::create($data);

        return response()->json($account, 201);
    }

    public function show(Request $request, string $companyId, int $accountId): JsonResponse
    {
        $this->authorizeFor($request, 'gl.account.view');
        $account = Account::query()->with(['parent', 'children'])->findOrFail($accountId);

        return response()->json($account);
    }

    public function update(UpdateAccountRequest $request, string $companyId, int $accountId): JsonResponse
    {
        $account = Account::query()->findOrFail($accountId);
        if ($account->is_system) {
            return response()->json(['error' => 'System accounts cannot be renamed.'], 422);
        }
        $account->fill($request->validated())->save();

        return response()->json($account);
    }

    public function destroy(Request $request, string $companyId, int $accountId): JsonResponse
    {
        if (! $request->user()?->can('gl.account.delete')) {
            abort(403);
        }
        $account = Account::query()->findOrFail($accountId);

        if ($account->is_system) {
            return response()->json(['error' => 'System accounts cannot be deleted.'], 422);
        }
        if ($account->lines()->exists()) {
            return response()->json(['error' => 'Account has journal lines; deactivate it instead.'], 422);
        }
        if ($account->children()->exists()) {
            return response()->json(['error' => 'Account has children; delete them first.'], 422);
        }

        $account->delete();

        return response()->json(['deleted' => true]);
    }

    private function authorizeFor(Request $request, string $permission): void
    {
        if (! $request->user()?->can($permission)) {
            abort(403);
        }
    }
}
