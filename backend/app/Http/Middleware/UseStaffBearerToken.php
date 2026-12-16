<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class UseStaffBearerToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainTextToken = $request->bearerToken();
        if ($plainTextToken === null) {
            $user = Auth::guard('web')->user();
            abort_unless($user instanceof User, 401, 'Unauthenticated.');
            $request->setUserResolver(fn (): User => $user);

            return $next($request);
        }

        $token = PersonalAccessToken::findToken($plainTextToken);
        abort_unless($token instanceof PersonalAccessToken && $token->tokenable instanceof User
            && $token->expires_at && $token->expires_at->isFuture(), 401, 'Unauthenticated.');

        $user = $token->tokenable->withAccessToken($token);
        $request->setUserResolver(fn (): User => $user);
        Auth::guard('web')->setUser($user);

        return $next($request);
    }
}
