<?php

namespace App\Http\Controllers;

use App\Services\OrderLifecycle;
use App\Services\CustomerMenu;
use App\Services\CustomerOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StaffOrdersController extends Controller
{
    public function index(): JsonResponse
    {
        $orders = DB::table('orders')->join('dining_tables', 'orders.dining_table_id', '=', 'dining_tables.id')
            ->whereNotNull('orders.dining_session_id')->whereIn('orders.status', ['new', 'in_progress', 'ready_to_serve', 'served', 'bill_out'])
            ->select('orders.*', 'dining_tables.name as table_name')->orderBy('orders.id')->get();
        foreach ($orders as $order) {
            $order->batches = DB::table('order_batches')->where('order_id', $order->id)->orderBy('id')->get();
            $order->items = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get();
            foreach ($order->items as $item) {
                $item->modifiers = DB::table('order_item_modifiers')->where('order_item_id', $item->id)
                    ->select('group_name', 'option_name')->get();
            }

        }
        return response()->json(['data' => $orders]);
    }

    public function menu(CustomerMenu $menu): JsonResponse
    {
        return response()->json(['data' => $menu->catalog()])->header('Cache-Control', 'no-store');
    }

    public function add(Request $request, int $order, CustomerOrders $orders): JsonResponse
    {
        return response()->json($orders->submit($request, null, $orders->validated($request), $order), 201);
    }

    public function edit(Request $request, int $order, int $item, OrderLifecycle $lifecycle): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'between:1,50'],
            'notes' => ['present', 'nullable', 'string', 'max:1000'],
            'destination' => ['prohibited'],
        ]);
        DB::transaction(fn () => $lifecycle->editItem($order, $item, $data, $request->user()));
        return response()->json(['message' => 'Item updated.']);
    }

    public function verify(Request $request, int $batch, OrderLifecycle $lifecycle): JsonResponse
    {
        $data = $request->validate(['version' => ['sometimes', 'required', 'integer', 'min:1']]);
        DB::transaction(fn () => $lifecycle->verify($batch, $request->user(), isset($data['version']) ? (int) $data['version'] : null));
        return response()->json(['message' => 'Batch verified. Print jobs are queued; printer integration is not configured.']);
    }

    public function serve(Request $request, int $order, OrderLifecycle $lifecycle): JsonResponse
    {
        $data = $request->validate(['item_ids' => ['required', 'array', 'min:1', 'max:100'], 'item_ids.*' => ['integer', 'distinct']]);
        DB::transaction(fn () => $lifecycle->serve($order, $data['item_ids'], $request->user()));
        return response()->json(['message' => 'Items served.']);
    }

    public function billOut(Request $request, int $order, OrderLifecycle $lifecycle): JsonResponse
    {
        $id = DB::transaction(fn () => $lifecycle->billOut($order, $request->user()));
        return response()->json(['data' => ['bill_id' => $id]], 201);
    }

    public function tickets(Request $request, string $station): JsonResponse
    {
        $this->authorizeStation($request, $station);
        $tickets = DB::table('preparation_tickets')->join('orders', 'orders.id', '=', 'preparation_tickets.order_id')
            ->join('dining_tables', 'dining_tables.id', '=', 'orders.dining_table_id')
            ->leftJoin('order_batches', 'order_batches.id', '=', 'preparation_tickets.batch_id')
            ->where('preparation_tickets.station', $station)
            ->where(function ($query) {
                $query->whereIn('preparation_tickets.state', ['new', 'preparing', 'ready'])
                    ->orWhereExists(function ($cancelled) {
                        $cancelled->selectRaw('1')->from('preparation_ticket_items')
                            ->join('dining_sessions', 'dining_sessions.id', '=', 'orders.dining_session_id')
                            ->whereColumn('preparation_ticket_items.ticket_id', 'preparation_tickets.id')
                            ->where('preparation_ticket_items.state', 'cancelled')->whereNull('dining_sessions.ended_at');
                    });
            })
            ->select('preparation_tickets.*', 'orders.order_number', 'dining_tables.name as table_name', 'order_batches.notes as batch_notes')
            ->orderBy('preparation_tickets.id')->get();
        foreach ($tickets as $ticket) {
            $ticket->items = DB::table('preparation_ticket_items')->where('ticket_id', $ticket->id)->get();
            foreach ($ticket->items as $item) {
                $item->item_snapshot = json_decode($item->item_snapshot, true, 512, JSON_THROW_ON_ERROR);
                $item->modifier_snapshots = json_decode($item->modifier_snapshots, true, 512, JSON_THROW_ON_ERROR);
            }
            $ticket->print_status = DB::table('print_dispatches')->where('ticket_id', $ticket->id)->value('state');
        }
        return response()->json(['data' => $tickets]);
    }

    public function transition(Request $request, string $station, int $ticket, string $action, OrderLifecycle $lifecycle): JsonResponse
    {
        $this->authorizeStation($request, $station);
        DB::transaction(fn () => $lifecycle->station($ticket, $station, $action === 'start' ? 'preparing' : 'ready', $request->user()));
        return response()->json(['message' => 'Ticket updated.']);
    }

    public function transitionItem(Request $request, string $station, int $ticket, int $item, string $action, OrderLifecycle $lifecycle): JsonResponse
    {
        $this->authorizeStation($request, $station);
        DB::transaction(fn () => $lifecycle->stationItem($ticket, $item, $station, $action === 'start' ? 'preparing' : 'ready', $request->user()));
        return response()->json(['message' => 'Item updated.']);
    }

    private function authorizeStation(Request $request, string $station): void
    {
        abort_unless(in_array($station, ['kitchen', 'bar', 'grilling'], true), 404);
        abort_unless($request->user()->can('station-'.$station), 403);
    }
}
