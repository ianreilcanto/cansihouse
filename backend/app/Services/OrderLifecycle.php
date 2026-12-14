<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderLifecycle
{
    public function __construct(private PrintDispatchService $printer) {}

    public function lockOrder(int $id): object
    {
        $tableId = DB::table('orders')->where('id', $id)->value('dining_table_id');
        abort_unless($tableId, 404);
        DB::table('dining_tables')->where('id', $tableId)->lockForUpdate()->first();
        $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
        $dining = DB::table('dining_sessions')->where('id', $order->dining_session_id)->lockForUpdate()->first();
        abort_unless($dining && ! $dining->ended_at && ! $dining->paid_at, 409, 'Dining session is no longer active.');

        return $order;
    }

    public function verify(int $batchId, User $actor, ?int $version = null, bool $assignWaiter = true): void
    {
        $orderId = DB::table('order_batches')->where('id', $batchId)->value('order_id');
        abort_unless($orderId, 404);
        $order = $this->lockOrder($orderId);
        abort_if($version !== null && (int) $order->version !== $version, 409, 'Order changed. Refresh before verification.');
        $batch = DB::table('order_batches')->where('id', $batchId)->lockForUpdate()->first();
        abort_unless($batch && $batch->status === 'awaiting_verification'
            && in_array($order->status, ['new', 'in_progress', 'ready_to_serve', 'served'], true), 409, 'Batch is no longer awaiting verification.');
        $items = DB::table('order_items')->where('batch_id', $batchId)->orderBy('id')->lockForUpdate()->get();
        abort_if($items->isEmpty() || $items->contains(fn ($item) => $item->status !== 'awaiting_verification'), 409, 'Batch items are inconsistent.');
        $table = DB::table('dining_tables')->where('id', $order->dining_table_id)->first();
        $now = now();
        foreach ($items->groupBy('destination') as $station => $lines) {
            abort_unless(in_array($station, ['kitchen', 'bar', 'grilling'], true), 409, 'Invalid preparation station.');
            $number = 'TKT-'.Str::upper((string) Str::uuid());
            $ticket = DB::table('preparation_tickets')->insertGetId([
                'ticket_number' => $number, 'order_id' => $order->id, 'batch_id' => $batchId,
                'station' => $station, 'state' => 'preparing', 'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $snapshot = ['ticket_number' => $number, 'order_number' => $order->order_number,
                'table' => $table->name, 'station' => $station, 'notes' => $batch->notes, 'items' => []];
            foreach ($lines as $item) {
                $modifiers = DB::table('order_item_modifiers')->where('order_item_id', $item->id)
                    ->select('group_name', 'option_name', 'unit_price_adjustment')->get()->toArray();
                $itemSnapshot = ['name' => $item->name, 'code' => $item->code, 'quantity' => $item->quantity, 'notes' => $item->notes];
                $ticketItem = DB::table('preparation_ticket_items')->insertGetId([
                    'ticket_id' => $ticket, 'order_item_id' => $item->id, 'order_id' => $order->id, 'quantity' => $item->quantity,
                    'item_snapshot' => json_encode($itemSnapshot, JSON_THROW_ON_ERROR),
                    'modifier_snapshots' => json_encode($modifiers, JSON_THROW_ON_ERROR),
                    'notes_snapshot' => $item->notes, 'state' => 'preparing', 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('preparation_ticket_item_histories')->insert(['ticket_item_id' => $ticketItem, 'new_state' => 'preparing', 'actor_id' => $actor->id, 'occurred_at' => $now]);
                DB::table('order_items')->where('id', $item->id)->update(['status' => 'preparing', 'updated_at' => $now]);
                DB::table('order_item_status_histories')->insert(['order_item_id' => $item->id, 'old_status' => $item->status, 'new_status' => 'preparing', 'actor_id' => $actor->id, 'occurred_at' => $now]);
                $snapshot['items'][] = $itemSnapshot + ['modifiers' => $modifiers];
            }
            $this->dispatch('ticket_id', $ticket, $station, $snapshot);
        }
        DB::table('order_batches')->where('id', $batchId)->update(['status' => 'verified', 'verified_by' => $actor->id, 'verified_at' => $now]);
        $isWaiter = $assignWaiter && DB::table('role_user')->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $actor->id)->where('roles.name', 'server')->exists();
        if ($isWaiter && ! DB::table('order_waiter_assignments')->where('order_id', $order->id)->exists()) {
            DB::table('order_waiter_assignments')->insert([
                'order_id' => $order->id, 'waiter_id' => $actor->id, 'batch_id' => $batchId, 'assigned_at' => $now,
            ]);
        }
        $this->refreshStatus($order, $actor);
    }

    public function editItem(int $orderId, int $itemId, array $data, User $actor): void
    {
        $order = $this->lockOrder($orderId);
        abort_unless(in_array($order->status, ['new', 'in_progress', 'ready_to_serve', 'served'], true), 409, 'This order cannot be edited.');
        abort_if(Money::cents($order->discount) !== 0 || Money::cents($order->tax) !== 0 || Money::cents($order->service_charge) !== 0, 409, 'This order has unsupported charges.');
        abort_unless((int) $order->version === (int) $data['version'], 409, 'Order changed. Refresh before editing.');
        $item = DB::table('order_items')->where('order_id', $orderId)->where('id', $itemId)->lockForUpdate()->first();
        abort_unless($item, 404);
        $batch = DB::table('order_batches')->where('id', $item->batch_id)->where('order_id', $orderId)->lockForUpdate()->first();
        abort_unless($batch && $batch->status === 'awaiting_verification' && $item->status === 'awaiting_verification', 409, 'Only items awaiting verification can be edited.');
        $unit = Money::cents($item->unit_price);
        foreach (DB::table('order_item_modifiers')->where('order_item_id', $itemId)->lockForUpdate()->get() as $modifier) {
            $unit += Money::cents($modifier->unit_price_adjustment);
        }
        abort_if($unit < 0 || $unit * $item->quantity !== Money::cents($item->line_total), 409, 'Item amounts are inconsistent.');
        $lineTotal = $unit * $data['quantity'];
        $subtotal = Money::cents($order->subtotal) - Money::cents($item->line_total) + $lineTotal;
        abort_if($subtotal < 0 || $subtotal > Money::MAX_CENTS || $lineTotal > Money::MAX_CENTS, 422, 'Order total exceeds the supported amount.');
        $now = now();
        $before = ['item_id' => $itemId, 'quantity' => $item->quantity, 'notes' => $item->notes,
            'line_total' => $item->line_total, 'subtotal' => $order->subtotal];
        $after = ['item_id' => $itemId, 'quantity' => (int) $data['quantity'], 'notes' => $data['notes'],
            'line_total' => Money::decimal($lineTotal), 'subtotal' => Money::decimal($subtotal)];
        DB::table('order_items')->where('id', $itemId)->update([
            'quantity' => $after['quantity'], 'notes' => $after['notes'],
            'line_total' => $after['line_total'], 'updated_at' => $now,
        ]);
        DB::table('orders')->where('id', $orderId)->update([
            'subtotal' => $after['subtotal'], 'total' => $after['subtotal'], 'version' => $order->version + 1, 'updated_at' => $now,
        ]);
        DB::table('order_edit_logs')->insert(['order_id' => $orderId, 'actor_id' => $actor->id, 'occurred_at' => $now,
            'before' => json_encode($before, JSON_THROW_ON_ERROR), 'after' => json_encode($after, JSON_THROW_ON_ERROR)]);
    }

    public function station(int $ticketId, string $station, string $next, User $actor): void
    {
        $orderId = DB::table('preparation_tickets')->where('id', $ticketId)->where('station', $station)->value('order_id');
        abort_unless($orderId, 404);
        $order = $this->lockOrder($orderId);
        $ticket = DB::table('preparation_tickets')->where('id', $ticketId)->where('station', $station)->lockForUpdate()->first();
        $expected = $next === 'preparing' ? 'new' : 'preparing';
        abort_unless($ticket && $ticket->state === $expected, 409, 'Ticket cannot make this transition.');
        $lines = DB::table('preparation_ticket_items')->where('ticket_id', $ticketId)->where('state', '!=', 'cancelled')->orderBy('id')->lockForUpdate()->get();
        abort_if($lines->isEmpty() || $lines->contains(fn ($line) => $line->state !== $expected), 409, 'Ticket items are inconsistent.');
        $now = now();
        foreach ($lines as $line) {
            $item = DB::table('order_items')->where('id', $line->order_item_id)->lockForUpdate()->first();
            abort_unless($item && $item->status === $expected, 409, 'Order item state is inconsistent.');
            DB::table('preparation_ticket_items')->where('id', $line->id)->update(['state' => $next, 'updated_at' => $now]);
            DB::table('order_items')->where('id', $item->id)->update(['status' => $next, 'updated_at' => $now]);
            DB::table('preparation_ticket_item_histories')->insert(['ticket_item_id' => $line->id, 'old_state' => $expected, 'new_state' => $next, 'actor_id' => $actor->id, 'occurred_at' => $now]);
            DB::table('order_item_status_histories')->insert(['order_item_id' => $item->id, 'old_status' => $expected, 'new_status' => $next, 'actor_id' => $actor->id, 'occurred_at' => $now]);
        }
        DB::table('preparation_tickets')->where('id', $ticketId)->update(['state' => $next, 'updated_at' => $now]);
        $this->refreshStatus($order, $actor);
    }

    public function stationItem(int $ticketId, int $lineId, string $station, string $next, User $actor): void
    {
        $orderId = DB::table('preparation_tickets')->where('id', $ticketId)->where('station', $station)->value('order_id');
        abort_unless($orderId, 404);
        $order = $this->lockOrder($orderId);
        $ticket = DB::table('preparation_tickets')->where('id', $ticketId)->where('station', $station)->lockForUpdate()->first();
        abort_unless($ticket, 404);
        $line = DB::table('preparation_ticket_items')->where('ticket_id', $ticketId)->where('id', $lineId)->lockForUpdate()->first();
        abort_unless($line, 404);
        $expected = $next === 'preparing' ? 'new' : 'preparing';
        abort_unless($line->state === $expected, 409, 'Item cannot make this transition.');
        $item = DB::table('order_items')->where('id', $line->order_item_id)->where('order_id', $order->id)->lockForUpdate()->first();
        abort_unless($item && $item->status === $expected, 409, 'Order item state is inconsistent.');
        $now = now();
        DB::table('preparation_ticket_items')->where('id', $line->id)->update(['state' => $next, 'updated_at' => $now]);
        DB::table('order_items')->where('id', $item->id)->update(['status' => $next, 'updated_at' => $now]);
        DB::table('preparation_ticket_item_histories')->insert(['ticket_item_id' => $line->id, 'old_state' => $expected, 'new_state' => $next, 'actor_id' => $actor->id, 'occurred_at' => $now]);
        DB::table('order_item_status_histories')->insert(['order_item_id' => $item->id, 'old_status' => $expected, 'new_status' => $next, 'actor_id' => $actor->id, 'occurred_at' => $now]);
        $this->refreshTicketState($ticketId, $now);
        $this->refreshStatus($order, $actor);
    }

    public function serve(int $orderId, array $itemIds, User $actor): void
    {
        $order = $this->lockOrder($orderId);
        $items = DB::table('order_items')->where('order_id', $orderId)->whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get();
        abort_if($items->count() !== count($itemIds) || $items->contains(fn ($item) => $item->status !== 'ready'), 409, 'Only ready items can be served.');
        $now = now();
        $ticketIds = [];
        foreach ($items as $item) {
            $line = DB::table('preparation_ticket_items')->where('order_item_id', $item->id)->lockForUpdate()->first();
            abort_unless($line && $line->state === 'ready', 409, 'Ticket item is not ready.');
            DB::table('preparation_ticket_items')->where('id', $line->id)->update(['state' => 'served', 'served_by' => $actor->id, 'served_at' => $now, 'updated_at' => $now]);
            DB::table('order_items')->where('id', $item->id)->update(['status' => 'served', 'updated_at' => $now]);
            DB::table('preparation_ticket_item_histories')->insert(['ticket_item_id' => $line->id, 'old_state' => 'ready', 'new_state' => 'served', 'actor_id' => $actor->id, 'occurred_at' => $now]);
            DB::table('order_item_status_histories')->insert(['order_item_id' => $item->id, 'old_status' => 'ready', 'new_status' => 'served', 'actor_id' => $actor->id, 'occurred_at' => $now]);
            $ticketIds[$line->ticket_id] = $line->ticket_id;
        }
        foreach ($ticketIds as $ticketId) {
            $this->refreshTicketState($ticketId, $now);
        }
        $this->refreshStatus($order, $actor);
    }

    public function refreshTicketState(int $ticketId, CarbonInterface $now): void
    {
        $states = DB::table('preparation_ticket_items')->where('ticket_id', $ticketId)->lockForUpdate()->pluck('state');
        abort_if($states->isEmpty(), 409, 'Ticket has no items.');
        abort_if($states->contains(fn ($value) => ! in_array($value, ['new', 'preparing', 'ready', 'served', 'cancelled'], true)), 409, 'Ticket item state is inconsistent.');
        $states = $states->filter(fn ($value) => $value !== 'cancelled');
        $state = $states->isEmpty() ? 'cancelled' : ($states->every(fn ($value) => $value === 'served') ? 'served'
            : ($states->every(fn ($value) => in_array($value, ['ready', 'served'], true)) ? 'ready'
                : ($states->every(fn ($value) => $value === 'new') ? 'new' : 'preparing')));
        DB::table('preparation_tickets')->where('id', $ticketId)->update(['state' => $state, 'updated_at' => $now]);
    }

    public function billOut(int $orderId, User $actor): int
    {
        $order = $this->lockOrder($orderId);
        abort_unless($order->status === 'served', 409, 'All active items must be served before bill-out.');
        $items = DB::table('order_items')->where('order_id', $orderId)->where('status', '!=', 'cancelled')->lockForUpdate()->get();
        abort_if($items->isEmpty() || $items->contains(fn ($item) => $item->status !== 'served'), 409, 'All active items must be served before bill-out.');
        abort_if(DB::table('order_batches')->where('order_id', $orderId)->where('status', 'awaiting_verification')->exists(), 409, 'A batch still needs verification.');

        $now = now();
        $numbers = new DocumentNumbers;

        $table = DB::table('dining_tables')->where('id', $order->dining_table_id)->lockForUpdate()->first();
        $zone = DB::table('table_zones')->where('id', $table->zone_id)->lockForUpdate()->first();

        $subtotal = Money::cents($order->subtotal);
        $zonePercentageRate = Money::cents($zone->percentage_charge);
        $zoneCharge = intdiv($subtotal * $zonePercentageRate + 5000, 10000);
        $total = $subtotal + $zoneCharge;

        $bill = DB::table('bills')->insertGetId([
            'bill_number' => $numbers->placeholder('BILL'), 'status' => 'pending', 'currency' => $order->currency,
            'subtotal' => $order->subtotal, 'discount' => '0.00', 'zone_charge' => Money::decimal($zoneCharge),
            'zone_percentage_rate' => $zone->percentage_charge, 'zone_name' => $zone->name, 'service_charge' => '0.00', 'tax' => '0.00',
            'total' => Money::decimal($total), 'requested_by' => $actor->id, 'bill_out_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('bills')->where('id', $bill)->update(['bill_number' => $numbers->number('bill', 'bills', 'bill_number', $bill)]);
        DB::table('bill_orders')->insert(['bill_id' => $bill, 'order_id' => $orderId]);
        DB::table('orders')->where('id', $orderId)->update(['status' => 'bill_out', 'version' => $order->version + 1, 'updated_at' => $now]);
        DB::table('order_status_histories')->insert(['order_id' => $orderId, 'old_status' => $order->status, 'new_status' => 'bill_out', 'actor_id' => $actor->id, 'occurred_at' => $now]);

        return $bill;
    }

    public function dispatch(string $owner, int $id, string $station, array $snapshot): void
    {
        $printer = DB::table('printers')->where('station', $station)->where('is_enabled', true)->value('id');
        $dispatch = DB::table('print_dispatches')->insertGetId([
            $owner => $id, 'printer_id' => $printer, 'station' => $station,
            'payload_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'state' => 'queued',
            'queued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('print_dispatch_events')->insert([
            'dispatch_id' => $dispatch,
            'event' => 'queued',
            'occurred_at' => now(),
            'details' => json_encode(['printer_id' => $printer], JSON_THROW_ON_ERROR),
        ]);
        DB::afterCommit(fn () => $this->printer->printDispatch($dispatch));
    }

    public function refreshStatus(object $order, User $actor): void
    {
        $states = DB::table('order_items')->where('order_id', $order->id)->where('status', '!=', 'cancelled')->lockForUpdate()->pluck('status');
        $verified = DB::table('order_batches')->where('order_id', $order->id)->where('status', 'verified')->lockForUpdate()->first() !== null;
        $status = $states->isEmpty() ? 'cancelled' : (! $verified ? 'new' : ($states->every(fn ($state) => $state === 'served') ? 'served'
            : ($states->contains('ready') && $states->every(fn ($state) => in_array($state, ['ready', 'served'], true)) ? 'ready_to_serve' : 'in_progress')));
        DB::table('orders')->where('id', $order->id)->update(['status' => $status, 'version' => $order->version + 1, 'updated_at' => now()]);
        if ($order->status !== $status) {
            DB::table('order_status_histories')->insert(['order_id' => $order->id, 'old_status' => $order->status, 'new_status' => $status, 'actor_id' => $actor->id, 'occurred_at' => now()]);
        }
    }
}
