<?php

namespace App\Http\Controllers;

use App\Services\CustomerOrders;
use App\Services\MasterDataAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StaffOrderingController extends Controller
{
    public function tables(Request $request): JsonResponse
    {
        $this->authorizeOrdering($request);
        $tables = DB::table('dining_tables')
            ->join('table_zones', 'table_zones.id', '=', 'dining_tables.zone_id')
            ->leftJoin('dining_sessions', function ($join) {
                $join->on('dining_sessions.dining_table_id', '=', 'dining_tables.id')->whereNull('dining_sessions.ended_at');
            })
            ->leftJoin('orders', 'orders.dining_session_id', '=', 'dining_sessions.id')
            ->whereNull('dining_tables.deleted_at')->where('dining_tables.is_active', true)
            ->where(function ($query) {
                $query->where(function ($open) {
                    $open->whereNotNull('dining_sessions.id')->whereNull('dining_sessions.paid_at')
                        ->where(function ($order) {
                            $order->whereIn('orders.status', ['new', 'in_progress', 'ready_to_serve', 'served'])
                                ->orWhere(function ($empty) {
                                    $empty->whereNull('orders.id')->whereNotExists(function ($unfinished) {
                                        $unfinished->selectRaw('1')->from('orders as unfinished')
                                            ->whereColumn('unfinished.dining_table_id', 'dining_tables.id')
                                            ->whereNotIn('unfinished.status', ['completed', 'cancelled']);
                                    });
                                });
                        });
                })->orWhere(function ($available) {
                    $available->whereNull('dining_sessions.id')->where('dining_tables.availability_status', 'available')
                        ->whereExists(function ($qr) {
                            $qr->selectRaw('1')->from('table_qr_codes')->whereColumn('table_qr_codes.dining_table_id', 'dining_tables.id')
                                ->whereNull('table_qr_codes.revoked_at');
                        })->whereNotExists(function ($unfinished) {
                            $unfinished->selectRaw('1')->from('orders as unfinished')
                                ->whereColumn('unfinished.dining_table_id', 'dining_tables.id')
                                ->whereNotIn('unfinished.status', ['completed', 'cancelled']);
                        });
                });
            })
            ->select('dining_tables.id as table_id', 'dining_tables.name as table_name', 'dining_tables.capacity',
                'table_zones.name as zone', 'dining_sessions.id as session_id', 'orders.order_number')
            ->orderBy('dining_tables.name')->get();
        return response()->json(['data' => $tables])->header('Cache-Control', 'no-store');
    }

    public function open(Request $request, int $table, CustomerAccessStaffController $access, MasterDataAudit $audit): JsonResponse
    {
        $this->authorizeOrdering($request);
        return $access->open($request, $table, $audit);
    }

    public function submit(Request $request, int $dining, CustomerOrders $orders): JsonResponse
    {
        return response()->json($orders->submit($request, null, $orders->validated($request),
            staffDiningSessionId: $dining, verifyStaffBatch: false), 201)->header('Cache-Control', 'no-store');
    }

    private function authorizeOrdering(Request $request): void
    {
        abort_unless($request->user()->can('manage-orders') || $request->user()->can('cashier-orders'), 403);
    }
}
