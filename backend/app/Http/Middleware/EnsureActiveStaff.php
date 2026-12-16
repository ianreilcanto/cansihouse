<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $authenticatedUser = $request->user();
        $token = $request->bearerToken() !== null
            ? PersonalAccessToken::findToken($request->bearerToken())
            : $authenticatedUser->currentAccessToken();
        if ($request->bearerToken() !== null && ! $token instanceof PersonalAccessToken) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        $user = User::find($authenticatedUser->getKey());
        if (! $user || ! $user->is_active) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($token instanceof PersonalAccessToken) {
            $expectedVersion = 'staff-session-version:'.(int) $user->staff_session_version;
            if ($token->tokenable_type !== $user->getMorphClass() || (int) $token->tokenable_id !== (int) $user->id
                || ! in_array('staff-mobile', $token->abilities, true)
                || ! in_array($expectedVersion, $token->abilities, true)) {
                $token->delete();

                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        } else {
            $version = $request->session()->get('staff_session_version');
            if ($version === null ? (int) $user->staff_session_version !== 0 : (int) $version !== (int) $user->staff_session_version) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
            if ($version === null) {
                $request->session()->put('staff_session_version', (int) $user->staff_session_version);
            }
        }
        if ($token instanceof PersonalAccessToken) {
            $user->withAccessToken($token);
            $request->setUserResolver(fn (): User => $user);
        }
        Auth::guard('web')->setUser($user);

        return $next($request);
    }
}
