<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class CancelPreparationItem
{
    public function __construct(private OrderLifecycle $lifecycle, private MasterDataAudit $audit) {}

    public function cancel(int $orderId, int $itemId, int $version, string $reason, User $actor): void
    {
        DB::transaction(function () use ($orderId, $itemId, $version, $reason, $actor) {
            $order = $this->lifecycle->lockOrder($orderId);
            abort_unless(in_array($order->status, ['new', 'in_progress', 'ready_to_serve', 'served'], true), 409, 'This order cannot be changed.');
            abort_unless((int) $order->version === $version, 409, 'Order changed. Refresh before cancellation.');
            abort_if(Money::cents($order->discount) !== 0 || Money::cents($order->tax) !== 0
                || Money::cents($order->service_charge) !== 0 || Money::cents($order->total) !== Money::cents($order->subtotal),
                409, 'This order has unsupported charges or inconsistent totals.');
            $items = DB::table('order_items')->where('order_id', $orderId)->orderBy('id')->lockForUpdate()->get();
            $item = $items->firstWhere('id', $itemId);
            abort_unless($item, 404);
            abort_unless(in_array($item->status, ['new', 'preparing'], true), 409, 'Only new or preparing items can be cancelled.');
            $line = DB::table('preparation_ticket_items')->where('order_item_id', $itemId)->lockForUpdate()->first();
            abort_unless($line && $line->state === $item->status, 409, 'Ticket item state is inconsistent.');
            $subtotal = $items->filter(fn ($row) => $row->status !== 'cancelled')
                ->sum(fn ($row) => Money::cents($row->line_total));
            abort_unless($subtotal === Money::cents($order->subtotal), 409, 'Order amounts are inconsistent.');
            $newSubtotal = $subtotal - Money::cents($item->line_total);
            abort_if($newSubtotal < 0, 409, 'Order amounts are inconsistent.');
            $now = now();
            DB::table('order_items')->where('id', $itemId)->update(['status' => 'cancelled', 'updated_at' => $now]);
            DB::table('preparation_ticket_items')->where('id', $line->id)->update(['state' => 'cancelled', 'updated_at' => $now]);
            DB::table('order_item_status_histories')->insert([
                'order_item_id' => $itemId, 'old_status' => $item->status, 'new_status' => 'cancelled',
                'actor_id' => $actor->id, 'occurred_at' => $now, 'reason' => $reason,
            ]);
            DB::table('preparation_ticket_item_histories')->insert([
                'ticket_item_id' => $line->id, 'old_state' => $line->state, 'new_state' => 'cancelled',
                'actor_id' => $actor->id, 'occurred_at' => $now, 'reason' => $reason,
            ]);
            $before = ['item_id' => $itemId, 'status' => $item->status, 'subtotal' => $order->subtotal];
            $after = ['item_id' => $itemId, 'status' => 'cancelled', 'subtotal' => Money::decimal($newSubtotal), 'reason' => $reason];
            DB::table('orders')->where('id', $orderId)->update([
                'subtotal' => $after['subtotal'], 'total' => $after['subtotal'], 'updated_at' => $now,
            ]);
            DB::table('order_edit_logs')->insert([
                'order_id' => $orderId, 'actor_id' => $actor->id, 'occurred_at' => $now, 'reason' => $reason,
                'before' => json_encode($before, JSON_THROW_ON_ERROR), 'after' => json_encode($after, JSON_THROW_ON_ERROR),
            ]);
            $this->audit->record($actor, 'order_item.cancelled', 'order_item', $itemId, $before, $after);
            $this->lifecycle->refreshTicketState($line->ticket_id, $now);
            $this->lifecycle->refreshStatus($order, $actor);
        });
    }
}
