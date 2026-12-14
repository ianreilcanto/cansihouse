<?php

namespace App\Http\Controllers;

use App\Services\CancelPreparationItem;
use App\Services\OrderLifecycle;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderProgressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('manage-orders') || $request->user()->can('cashier-orders')
            || $request->user()->can('process-cash'), 403);
        $orders = DB::table('orders')
            ->join('dining_sessions', 'dining_sessions.id', '=', 'orders.dining_session_id')
            ->join('dining_tables', 'dining_tables.id', '=', 'orders.dining_table_id')
            ->leftJoin('order_waiter_assignments', 'order_waiter_assignments.order_id', '=', 'orders.id')
            ->leftJoin('users as assigned_waiters', 'assigned_waiters.id', '=', 'order_waiter_assignments.waiter_id')
            ->whereNull('dining_sessions.ended_at')
            ->whereIn('orders.status', ['new', 'in_progress', 'ready_to_serve', 'served', 'bill_out', 'cancelled'])
            ->select('orders.id', 'orders.order_number', 'orders.dining_session_id', 'orders.status',
                'orders.currency', 'orders.total', 'orders.version', 'orders.created_at', 'dining_tables.name as table_name',
                'assigned_waiters.name as assigned_waiter')
            ->orderBy('orders.id')->get();
        $items = DB::table('order_items')->whereIn('order_id', $orders->pluck('id'))->orderBy('id')->get()->groupBy('order_id');
        $itemIds = $items->flatten(1)->pluck('id');
        $modifiers = DB::table('order_item_modifiers')->whereIn('order_item_id', $itemIds)
            ->select('order_item_id', 'group_name', 'option_name')->orderBy('id')->get()->groupBy('order_item_id');
        $batchNotes = DB::table('order_batches')->whereIn('order_id', $orders->pluck('id'))->pluck('notes', 'id');
        $readyTimes = DB::table('order_item_status_histories')->whereIn('order_item_id', $itemIds)
            ->where('new_status', 'ready')->selectRaw('order_item_id, MAX(occurred_at) as ready_at')
            ->groupBy('order_item_id')->pluck('ready_at', 'order_item_id');
        foreach ($orders as $order) {
            $order->created_at = $order->created_at ? CarbonImmutable::parse($order->created_at, 'UTC')->toISOString() : null;
            $order->items = $items->get($order->id, collect())->map(function ($item) use ($readyTimes, $modifiers, $batchNotes) {
                $ready = $readyTimes->get($item->id);
                return [
                    'id' => $item->id, 'name' => $item->name, 'quantity' => $item->quantity,
                    'destination' => $item->destination, 'status' => $item->status, 'line_total' => $item->line_total,
                    'notes' => $item->notes,
                    'batch_notes' => $batchNotes->get($item->batch_id),
                    'modifiers' => $modifiers->get($item->id, collect())->map(fn ($modifier) => [
                        'group_name' => $modifier->group_name, 'option_name' => $modifier->option_name,
                    ])->values(),
                    'submitted_at' => $item->created_at ? CarbonImmutable::parse($item->created_at, 'UTC')->toISOString() : null,
                    'ready_at' => $ready ? CarbonImmutable::parse($ready, 'UTC')->toISOString() : null,
                ];
            })->values();
        }
        $timezone = DB::table('restaurant_settings')->value('timezone');
        abort_unless($timezone, 503, 'Restaurant timezone is not configured.');
        return response()->json(['data' => $orders, 'timezone' => $timezone])->header('Cache-Control', 'no-store');
    }

    public function transition(Request $request, int $order, int $item, string $action, OrderLifecycle $lifecycle): JsonResponse
    {
        $user = $request->user();
        $cashier = DB::table('roles')->join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $user->id)->where('roles.name', 'cashier')->exists();
        abort_unless($user->can('manage-orders') || ($cashier && ($user->can('cashier-orders') || $user->can('process-cash'))), 403);
        DB::transaction(function () use ($order, $item, $action, $lifecycle, $user) {
            if ($action === 'served') {
                $lifecycle->serve($order, [$item], $user);
                return;
            }
            $line = DB::table('preparation_ticket_items')
                ->join('preparation_tickets', 'preparation_tickets.id', '=', 'preparation_ticket_items.ticket_id')
                ->where('preparation_ticket_items.order_id', $order)->where('preparation_ticket_items.order_item_id', $item)
                ->select('preparation_ticket_items.id', 'preparation_ticket_items.ticket_id', 'preparation_tickets.station',
                    'preparation_ticket_items.state')->first();
            abort_unless($line, 404, 'Preparation item not found.');
            // Legacy New items pass through Preparing so both transitions keep actor history.
            if ($line->state === 'new') {
                $lifecycle->stationItem($line->ticket_id, $line->id, $line->station, 'preparing', $user);
            }
            $lifecycle->stationItem($line->ticket_id, $line->id, $line->station, 'ready', $user);
        });
        return response()->json(['message' => $action === 'ready' ? 'Item marked ready.' : 'Item marked served.'])
            ->header('Cache-Control', 'no-store');
    }

    public function cancel(Request $request, int $order, int $item, CancelPreparationItem $cancellation): JsonResponse
    {
        $cashier = DB::table('roles')->join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $request->user()->id)->where('roles.name', 'cashier')->exists();
        abort_unless($cashier, 403);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:1000', 'regex:/\S/'],
        ]);
        $cancellation->cancel($order, $item, (int) $data['version'], trim($data['reason']), $request->user());
        return response()->json(['message' => 'Item cancelled.'])->header('Cache-Control', 'no-store');
    }
}
