<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerOrders
{
    public function __construct(private CustomerMenu $menu, private Idempotency $idempotency, private OrderLifecycle $lifecycle) {}

    public function validated(Request $request): array
    {
        return $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.menu_item_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'between:1,50'],
            'items.*.revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'items.*.destination' => ['prohibited'],
            'items.*.modifier_option_ids' => ['present', 'array', 'max:100'],
            'items.*.modifier_option_ids.*' => ['integer', 'min:1'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    public function submit(Request $request, ?object $customer, array $data, ?int $staffOrderId = null, ?int $staffDiningSessionId = null, bool $verifyStaffBatch = true): array
    {
        $key = $this->idempotency->key($request);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $staff = $staffOrderId !== null || $staffDiningSessionId !== null ? $request->user() : null;
        abort_unless(($customer !== null) !== ($staff !== null) && ! ($staffOrderId !== null && $staffDiningSessionId !== null), 403);
        $scope = $staffDiningSessionId !== null ? ($verifyStaffBatch ? 'cashier:' : 'staff:').$staff->id.':dining:'.$staffDiningSessionId
            : ($staff ? 'staff:'.$staff->id.':order:'.$staffOrderId : 'customer:'.$customer->id);
        $operation = $staffDiningSessionId !== null ? ($verifyStaffBatch ? 'cashier.order.submit' : 'staff.order.submit') : ($staff ? 'staff.order.add' : 'customer.order');
        return DB::transaction(function () use ($customer, $staff, $staffOrderId, $staffDiningSessionId, $verifyStaffBatch, $data, $key, $hash, $scope, $operation) {
            if ($staffDiningSessionId !== null) {
                $tableId = DB::table('dining_sessions')->where('id', $staffDiningSessionId)->value('dining_table_id');
                abort_unless($tableId, 404);
                $table = DB::table('dining_tables')->where('id', $tableId)->lockForUpdate()->first();
                $dining = DB::table('dining_sessions')->where('id', $staffDiningSessionId)->lockForUpdate()->first();
                $order = DB::table('orders')->where('dining_session_id', $staffDiningSessionId)->lockForUpdate()->first();
                $session = null;
            } elseif ($staff) {
                $order = $this->lifecycle->lockOrder($staffOrderId);
                $table = DB::table('dining_tables')->where('id', $order->dining_table_id)->lockForUpdate()->first();
                $dining = DB::table('dining_sessions')->where('id', $order->dining_session_id)->lockForUpdate()->first();
                $session = null;
            } else {
                $table = DB::table('dining_tables')->where('id', $customer->dining_table_id)->lockForUpdate()->first();
                $dining = DB::table('dining_sessions')->where('id', $customer->dining_session_id)->lockForUpdate()->first();
                $session = DB::table('customer_table_sessions')->where('id', $customer->id)->lockForUpdate()->first();
                $qr = DB::table('table_qr_codes')->where('id', $customer->table_qr_code_id)->lockForUpdate()->first();
                abort_unless($table && $table->is_active && ! $table->deleted_at && $dining && ! $dining->ended_at && ! $dining->paid_at
                    && $session && ! $session->revoked_at && $qr && ! $qr->revoked_at
                    && (! $session->expires_at || $session->expires_at > now()->toDateTimeString()), 401, 'Table access has ended.');
                $order = DB::table('orders')->where('dining_session_id', $dining->id)->lockForUpdate()->first();
            }
            $replay = $this->idempotency->replay($scope, $operation, $key, $hash);
            if ($replay !== null) {
                return $replay;
            }
            if ($staffDiningSessionId !== null) {
                abort_unless($table && $table->is_active && ! $table->deleted_at && $dining && ! $dining->ended_at && ! $dining->paid_at,
                    409, 'This table session is no longer available for ordering.');
                abort_if(! $order && DB::table('orders')->where('dining_table_id', $table->id)
                    ->whereNotIn('status', ['completed', 'cancelled'])->lockForUpdate()->first(), 409, 'This table has an unfinished order that is not linked to this session.');
            }
            abort_if($order && ! in_array($order->status, ['new', 'in_progress', 'ready_to_serve', 'served'], true), 409, 'This order can no longer accept additions.');
            abort_if($order && (Money::cents($order->discount) !== 0 || Money::cents($order->tax) !== 0
                || Money::cents($order->service_charge) !== 0 || Money::cents($order->total) !== Money::cents($order->subtotal)),
                409, 'This order has unsupported charges or inconsistent totals.');

            DB::table('menu_categories')->orderBy('id')->lockForUpdate()->get();
            $sourceItems = DB::table('menu_items')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            DB::table('modifier_groups')->orderBy('id')->lockForUpdate()->get();
            $catalog = $this->menu->catalog(true);
            abort_if($order && $order->currency !== $catalog['currency'], 409, 'The order currency no longer matches the restaurant currency.');
            $items = collect($catalog['items'])->keyBy('id');
            $lines = [];
            $subtotal = $order ? Money::cents($order->subtotal) : 0;
            foreach ($data['items'] as $line) {
                $item = $items->get($line['menu_item_id']);
                abort_unless($item && $item['availability'] === 'available' && hash_equals($item['revision'], $line['revision']),
                    409, 'Menu details changed. Refresh the menu and review your selection before ordering.');
                $selected = array_map('intval', $line['modifier_option_ids']);
                if (count($selected) !== count(array_unique($selected))) {
                    throw ValidationException::withMessages(['items' => ['A modifier option cannot be selected more than once.']]);
                }
                $modifiers = [];
                $unit = Money::cents($item['price']);
                foreach ($item['modifier_groups'] as $group) {
                    $chosen = array_values(array_filter($group['options'], fn ($option) => in_array($option['id'], $selected, true)));
                    if (count($chosen) < $group['min_selections'] || count($chosen) > $group['max_selections']) {
                        throw ValidationException::withMessages(['items' => ['Choose the required number of options for '.$group['name'].'.']]);
                    }
                    foreach ($chosen as $option) {
                        $unit += Money::cents($option['price_adjustment']);
                        $modifiers[] = ['id' => $option['id'], 'group' => $group['name'], 'name' => $option['name'], 'price' => $option['price_adjustment']];
                    }
                }
                if (count($selected) !== count($modifiers) || $unit < 0 || $unit > Money::MAX_CENTS) {
                    throw ValidationException::withMessages(['items' => ['Invalid modifier selections or item price.']]);
                }
                $source = $sourceItems->get($item['id']);
                abort_unless($source && in_array($source->destination, ['kitchen', 'bar', 'grilling'], true), 409, 'Item has an invalid preparation station.');
                $lineTotal = $unit * $line['quantity'];
                $subtotal += $lineTotal;
                abort_if($lineTotal > Money::MAX_CENTS || $subtotal > Money::MAX_CENTS, 422, 'Order total exceeds the supported amount.');
                $lines[] = ['input' => $line, 'item' => $item, 'source' => $source,
                    'unit' => $unit, 'total' => $lineTotal, 'modifiers' => $modifiers];
            }
            $now = now();
            if (! $order) {
                $orderId = DB::table('orders')->insertGetId([
                    'order_number' => 'ORD-'.Str::upper((string) Str::uuid()), 'dining_table_id' => $table->id,
                    'dining_session_id' => $dining->id, 'customer_table_session_id' => $session?->id, 'created_by' => $staff?->id,
                    'status' => 'new', 'currency' => $catalog['currency'], 'subtotal' => '0.00',
                    'total' => '0.00', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $baseNumber = 'ORD-'.str_pad((string) $orderId, 6, '0', STR_PAD_LEFT);
                $orderNumber = $baseNumber;
                $suffix = 2;
                while (DB::table('orders')->where('order_number', $orderNumber)->exists()) {
                    $orderNumber = $baseNumber.'-'.$suffix++;
                }
                DB::table('orders')->where('id', $orderId)->update(['order_number' => $orderNumber]);
                DB::table('order_status_histories')->insert(['order_id' => $orderId, 'new_status' => 'new', 'actor_id' => $staff?->id, 'occurred_at' => $now]);
                $order = DB::table('orders')->where('id', $orderId)->first();
            }
            $batch = DB::table('order_batches')->insertGetId([
                'order_id' => $order->id, 'dining_session_id' => $dining->id, 'customer_table_session_id' => $session?->id,
                'submitted_by' => $staff?->id,
                'status' => 'awaiting_verification', 'notes' => $data['notes'] ?? null, 'created_at' => $now,
            ]);
            $createdItems = [];
            foreach ($lines as $line) {
                $itemId = DB::table('order_items')->insertGetId([
                    'order_id' => $order->id, 'batch_id' => $batch, 'menu_item_id' => $line['item']['id'],
                    'code' => $line['source']->code, 'name' => $line['item']['name'], 'description' => $line['item']['description'],
                    'unit_price' => $line['item']['price'], 'destination' => $line['source']->destination,
                    'quantity' => $line['input']['quantity'], 'notes' => $line['input']['notes'] ?? null,
                    'line_total' => Money::decimal($line['total']), 'status' => 'awaiting_verification',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('order_item_status_histories')->insert(['order_item_id' => $itemId, 'new_status' => 'awaiting_verification', 'actor_id' => $staff?->id, 'occurred_at' => $now]);
                foreach ($line['modifiers'] as $modifier) {
                    DB::table('order_item_modifiers')->insert([
                        'order_item_id' => $itemId, 'modifier_option_id' => $modifier['id'], 'group_name' => $modifier['group'],
                        'option_name' => $modifier['name'], 'unit_price_adjustment' => $modifier['price'],
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                $createdItems[] = ['id' => $itemId, 'name' => $line['item']['name'], 'quantity' => (int) $line['input']['quantity'],
                    'notes' => $line['input']['notes'] ?? null, 'destination' => $line['source']->destination,
                    'line_total' => Money::decimal($line['total']), 'modifiers' => $line['modifiers']];
            }
            $status = $order->status === 'new' ? 'new' : 'in_progress';
            DB::table('orders')->where('id', $order->id)->update([
                'subtotal' => Money::decimal($subtotal), 'total' => Money::decimal($subtotal),
                'status' => $status, 'version' => $order->version + 1, 'updated_at' => $now,
            ]);
            if ($order->status !== $status) {
                DB::table('order_status_histories')->insert(['order_id' => $order->id, 'old_status' => $order->status, 'new_status' => $status, 'actor_id' => $staff?->id, 'occurred_at' => $now]);
            }
            if ($staff) {
                DB::table('order_edit_logs')->insert(['order_id' => $order->id, 'actor_id' => $staff->id,
                    'occurred_at' => $now, 'before' => json_encode(['subtotal' => $order->subtotal], JSON_THROW_ON_ERROR),
                    'after' => json_encode(['batch_id' => $batch, 'subtotal' => Money::decimal($subtotal), 'items' => $createdItems], JSON_THROW_ON_ERROR)]);
            }
            if ($staffDiningSessionId !== null && $verifyStaffBatch) {
                $this->lifecycle->verify($batch, $staff, assignWaiter: false);
            }
            $response = ['data' => ['order_number' => $order->order_number, 'batch_id' => $batch,
                'status' => $staffDiningSessionId !== null && $verifyStaffBatch ? 'verified' : 'awaiting_verification']];
            $this->idempotency->save($scope, $operation, $key, $hash, 201, $response);
            return $response;
        });
    }
}
