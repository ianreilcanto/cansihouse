<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = User::find($request->user()->getKey());
        $version = $request->session()->get('staff_session_version');
        if (! $user || ! $user->is_active
            || ($version === null ? (int) $user->staff_session_version !== 0 : (int) $version !== (int) $user->staff_session_version)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($version === null) {
            $request->session()->put('staff_session_version', (int) $user->staff_session_version);
        }
        Auth::guard('web')->setUser($user);

        return $next($request);
    }
}
