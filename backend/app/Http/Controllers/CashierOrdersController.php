<?php

namespace App\Http\Controllers;

use App\Services\CustomerMenu;
use App\Services\CustomerOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CashierOrdersController extends Controller
{
    public function tables(): JsonResponse
    {
        $tables = DB::table('dining_sessions')
            ->join('dining_tables', 'dining_tables.id', '=', 'dining_sessions.dining_table_id')
            ->join('table_zones', 'table_zones.id', '=', 'dining_tables.zone_id')
            ->leftJoin('orders', 'orders.dining_session_id', '=', 'dining_sessions.id')
            ->whereNull('dining_sessions.ended_at')->whereNull('dining_sessions.paid_at')
            ->whereNull('dining_tables.deleted_at')->where('dining_tables.is_active', true)
            ->where(function ($query) {
                $query->whereIn('orders.status', ['new', 'in_progress', 'ready_to_serve', 'served'])
                    ->orWhere(function ($empty) {
                        $empty->whereNull('orders.id')->whereNotExists(function ($unfinished) {
                            $unfinished->selectRaw('1')->from('orders as unfinished')
                                ->whereColumn('unfinished.dining_table_id', 'dining_tables.id')
                                ->whereNotIn('unfinished.status', ['completed', 'cancelled']);
                        });
                    });
            })
            ->select('dining_sessions.id as session_id', 'dining_tables.name as table_name', 'table_zones.name as zone',
                'orders.order_number', 'orders.status as order_status')
            ->orderBy('dining_tables.name')->get();
        return response()->json(['data' => $tables])->header('Cache-Control', 'no-store');
    }

    public function menu(CustomerMenu $menu): JsonResponse
    {
        return response()->json(['data' => $menu->catalog()])->header('Cache-Control', 'no-store');
    }

    public function submit(Request $request, int $dining, CustomerOrders $orders): JsonResponse
    {
        return response()->json($orders->submit($request, null, $orders->validated($request), staffDiningSessionId: $dining), 201)
            ->header('Cache-Control', 'no-store');
    }
}
