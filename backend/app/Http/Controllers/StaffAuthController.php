<?php

namespace App\Http\Controllers;

use App\Http\Requests\StaffLoginRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class StaffAuthController extends Controller
{
    private const MOBILE_TOKEN_LIFETIME_DAYS = 30;

    public function login(StaffLoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();

        if (! Auth::guard('web')->attempt($credentials + ['is_active' => true])) {
            throw ValidationException::withMessages([
                'username' => ['The provided credentials are incorrect.'],
            ]);
        }

        $request->session()->regenerate();
        $request->session()->put('staff_session_version', (int) $request->user()->staff_session_version);

        return response()->json(['data' => $this->userData($request->user())]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->userData($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Logged out.']);
    }

    public function mobileLogin(StaffLoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();
        $user = User::where('username', $credentials['username'])->first();

        if (! $user || ! $user->is_active || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages([
                'username' => ['The provided credentials are incorrect.'],
            ]);
        }

        $roles = DB::table('roles')->join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $user->id)->pluck('roles.name');
        abort_unless($roles->contains(fn (string $role): bool => in_array($role, ['server', 'cashier'], true)), 403,
            'The Android app is available to waiter/server and cashier staff.');

        $expiresAt = now()->addDays(self::MOBILE_TOKEN_LIFETIME_DAYS);
        $token = $user->createToken('ros-pos-android', [
            'staff-mobile',
            'staff-session-version:'.(int) $user->staff_session_version,
        ], $expiresAt);

        return response()->json([
            'data' => $this->userData($user),
            'token' => $token->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    public function mobileLogout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && in_array('staff-mobile', $token->abilities, true), 403);
        $token->delete();

        return response()->json(['message' => 'Logged out.']);
    }

    private function userData(User $user): array
    {
        $roles = DB::table('roles')
            ->join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $user->id)
            ->orderBy('roles.name')
            ->pluck('roles.name');
        $permissions = DB::table('permissions')
            ->join('permission_role', 'permissions.id', '=', 'permission_role.permission_id')
            ->join('role_user', 'permission_role.role_id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $user->id)
            ->distinct()
            ->orderBy('permissions.name')
            ->pluck('permissions.name');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'roles' => $roles,
            'permissions' => $permissions,
        ];
    }
}
