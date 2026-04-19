<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    /**
     * List all users (super_admin only).
     */
    public function index(Request $request)
    {
        if (!$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Only super admins can list users'], 403);
        }

        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'role' => 'nullable|in:super_admin,company_admin,user,staff',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = User::query();

        if (!empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if (!empty($validated['role'])) {
            $query->where('role', $validated['role']);
        }

        $perPage = $validated['per_page'] ?? 20;
        $users = $query->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return response()->json($users);
    }

    /**
     * Create a new user (super_admin only).
     */
    public function store(Request $request)
    {
        if (!$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Only super admins can create users'], 403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'role' => 'required|in:super_admin,company_admin,accountant,viewer,user,staff',
            'password' => 'required|string|min:6',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
            'password_hash' => Hash::make($validated['password']),
        ]);

        return response()->json($user, 201);
    }

    /**
     * Delete a user (super_admin only).
     */
    public function destroy(Request $request, $id)
    {
        if (!$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Only super admins can delete users'], 403);
        }

        if ($request->user()->id === $id) {
            return response()->json(['message' => 'You cannot delete your own account'], 400);
        }

        User::findOrFail($id)->delete();

        return response()->json(['message' => 'User deleted']);
    }

    /**
     * Get a specific user's details.
     */
    public function show(Request $request, $id)
    {
        if (!$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Only super admins can view user details'], 403);
        }

        $user = User::with('companyUsers.company', 'companies')
            ->findOrFail($id);

        return response()->json($user);
    }

    /**
     * Update user role or name (super_admin only).
     */
    public function update(Request $request, $id)
    {
        if (!$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Only super admins can update users'], 403);
        }

        $user = User::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'role' => 'sometimes|required|in:super_admin,company_admin,user,staff',
            'email' => 'sometimes|required|email|unique:users,email,' . $id,
        ]);

        $user->update($validated);

        $user->load('companyUsers.company');

        return response()->json($user);
    }

    /**
     * Get all companies a user belongs to.
     */
    public function userCompanies(Request $request, $id)
    {
        if (!$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Only super admins can view user companies'], 403);
        }

        $user = User::with('companies')
            ->findOrFail($id);

        $companies = $user->companies()
            ->select('companies.*')
            ->selectRaw('company_users.role as user_role')
            ->get();

        return response()->json($companies);
    }
}
