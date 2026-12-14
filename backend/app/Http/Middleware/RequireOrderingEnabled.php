<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class RequireOrderingEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::available()) {
            return response()->json(['code' => 'ordering_unavailable', 'message' => 'Ordering is not available until the staff workflow is ready.'], 503);
        }
        return $next($request);
    }

    public static function available(): bool
    {
        return config('ordering.enabled') && Schema::hasColumn('dining_sessions', 'paid_at')
            && Schema::hasColumn('dining_sessions', 'opened_from_qr')
            && Schema::hasColumn('order_batches', 'submitted_by') && Schema::hasTable('discount_requests');
    }
}
