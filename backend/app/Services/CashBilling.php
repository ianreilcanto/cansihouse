<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CashBilling
{
    public function __construct(private Idempotency $idempotency, private OrderLifecycle $lifecycle, private MasterDataAudit $audit) {}

    public function requestDiscount(int $billId, array $data, User $cashier): int
    {
        $bill = $this->lockBill($billId);
        $this->requirePending($bill);
        $this->assertDiscount($bill, $data['type'], $data['value']);
        abort_if(DB::table('discount_requests')->where('bill_id', $billId)->whereIn('status', ['pending', 'approved'])->lockForUpdate()->first(), 409, 'This bill already has a pending or approved discount.');
        return DB::table('discount_requests')->insertGetId([
            'bill_id' => $billId, 'type' => $data['type'], 'value' => $data['value'], 'reason' => $data['reason'],
            'status' => 'pending', 'requested_by' => $cashier->id, 'requested_at' => now(),
        ]);
    }

    public function decide(int $requestId, string $decision, User $manager): void
    {
        $billId = DB::table('discount_requests')->where('id', $requestId)->value('bill_id');
        abort_unless($billId, 404);
        $bill = $this->lockBill($billId);
        $request = DB::table('discount_requests')->where('id', $requestId)->lockForUpdate()->first();
        $this->requirePending($bill);
        abort_unless($request && $request->status === 'pending', 409, 'Discount request is no longer pending.');
        abort_if((int) $request->requested_by === (int) $manager->id, 403, 'A different manager must review the request.');
        $before = ['discount' => $bill->discount, 'total' => $bill->total, 'request_status' => $request->status];
        if ($decision === 'approve') {
            $amount = $this->assertDiscount($bill, $request->type, (string) $request->value);
            abort_if(Money::cents($bill->discount) !== 0, 409, 'This bill already has a discount.');
            $discountedSubtotal = Money::cents($bill->subtotal) - $amount;
            $zoneCharge = intdiv($discountedSubtotal * Money::cents($bill->zone_percentage_rate) + 5000, 10000);
            $newTotal = $discountedSubtotal + $zoneCharge;
            DB::table('bills')->where('id', $billId)->update([
                'discount' => Money::decimal($amount),
                'zone_charge' => Money::decimal($zoneCharge),
                'total' => Money::decimal($newTotal),
                'version' => $bill->version + 1, 'updated_at' => now(),
            ]);
        }
        DB::table('discount_requests')->where('id', $requestId)->update([
            'status' => $decision === 'approve' ? 'approved' : 'rejected',
            'decided_by' => $manager->id, 'decided_at' => now(),
        ]);
        $after = DB::table('bills')->where('id', $billId)->first();
        $this->audit->record($manager, 'discount.'.$decision, 'bill', $billId, $before,
            ['discount' => $after->discount, 'zone_charge' => $after->zone_charge, 'total' => $after->total, 'request_id' => $requestId]);
    }

    public function pay(Request $request, int $billId, string $tendered, int $version): array
    {
        $key = $this->idempotency->key($request);
        $hash = hash('sha256', json_encode(['amount_tendered' => $tendered, 'version' => $version], JSON_THROW_ON_ERROR));
        $scope = 'cashier:'.$request->user()->id.':bill:'.$billId;
        return DB::transaction(function () use ($request, $billId, $tendered, $version, $key, $hash, $scope) {
            $orderIds = DB::table('bill_orders')->where('bill_id', $billId)->pluck('order_id');
            abort_unless($orderIds->count() === 1, 409, 'Cash payment requires one linked shared order.');
            $tableId = DB::table('orders')->where('id', $orderIds[0])->value('dining_table_id');
            abort_unless($tableId, 409, 'The bill has no valid order.');
            $table = DB::table('dining_tables')->where('id', $tableId)->lockForUpdate()->first();
            $order = DB::table('orders')->where('id', $orderIds[0])->lockForUpdate()->first();
            $dining = DB::table('dining_sessions')->where('id', $order->dining_session_id)->lockForUpdate()->first();
            $bill = $this->lockBill($billId);
            $replay = $this->idempotency->replay($scope, 'cash.payment', $key, $hash);
            if ($replay !== null) {
                return $replay;
            }
            $this->requirePending($bill);
            abort_unless((int) $bill->version === $version, 409, 'Bill changed. Refresh and review the amount before taking payment.');
            abort_unless($dining && (int) $dining->dining_table_id === (int) $tableId && ! $dining->ended_at && ! $dining->paid_at && $order->status === 'bill_out', 409, 'Order is not eligible for payment.');
            $items = DB::table('order_items')->where('order_id', $order->id)->where('status', '!=', 'cancelled')->lockForUpdate()->get();
            abort_if($items->isEmpty() || $items->contains(fn ($item) => $item->status !== 'served')
                || Money::cents($order->subtotal) !== Money::cents($bill->subtotal)
                || Money::cents($bill->total) !== Money::cents($bill->subtotal) - Money::cents($bill->discount) + Money::cents($bill->zone_charge),
                409, 'Bill or order amounts and item states are inconsistent.');
            abort_if(DB::table('payments')->where('bill_id', $billId)->where('status', 'completed')->exists(), 409, 'Bill is already paid.');
            $cash = DB::table('payment_methods')->where('code', 'cash')->where('is_active', true)->lockForUpdate()->first();
            abort_unless($cash, 409, 'Cash payment is not configured.');
            $due = Money::cents($bill->total);
            $paid = Money::cents($tendered);
            abort_if($due < 0 || $paid < $due, 422, 'Cash tendered must cover the full amount due.');
            $now = now();
            $paymentId = DB::table('payments')->insertGetId([
                'bill_id' => $billId, 'payment_method_id' => $cash->id, 'cashier_id' => $request->user()->id,
                'status' => 'completed', 'amount' => Money::decimal($due), 'amount_tendered' => Money::decimal($paid),
                'change' => Money::decimal($paid - $due), 'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('payment_events')->insert(['payment_id' => $paymentId, 'event' => 'completed', 'occurred_at' => $now]);
            DB::table('bills')->where('id', $billId)->update(['status' => 'completed', 'completed_by' => $request->user()->id, 'completed_at' => $now, 'version' => $bill->version + 1, 'updated_at' => $now]);
            DB::table('orders')->where('id', $order->id)->update(['status' => 'completed', 'completed_by' => $request->user()->id, 'completed_at' => $now, 'version' => $order->version + 1, 'updated_at' => $now]);
            DB::table('order_status_histories')->insert(['order_id' => $order->id, 'old_status' => 'bill_out', 'new_status' => 'completed', 'actor_id' => $request->user()->id, 'occurred_at' => $now]);
            DB::table('discount_requests')->where('bill_id', $billId)->where('status', 'pending')->update(['status' => 'cancelled_on_payment', 'decided_at' => $now]);
            DB::table('dining_sessions')->where('id', $dining->id)->update([
                'paid_at' => $now, 'ended_at' => $now, 'ended_by' => $request->user()->id,
            ]);
            DB::table('customer_table_sessions')->where('dining_session_id', $dining->id)->whereNull('revoked_at')->update(['revoked_at' => $now]);
            if ($table->availability_status === 'occupied') {
                DB::table('dining_tables')->where('id', $tableId)->update(['availability_status' => 'available', 'updated_at' => $now]);
                $this->audit->record($request->user(), 'table.updated', 'dining_table', $tableId, $table,
                    DB::table('dining_tables')->where('id', $tableId)->first());
            }
            $this->audit->record($request->user(), 'dining_session.ended', 'dining_session', $dining->id, $dining,
                ['table_id' => $tableId, 'ended_at' => $now, 'ended_by' => $request->user()->id]);
            foreach ($items as $item) {
                $item->modifiers = DB::table('order_item_modifiers')->where('order_item_id', $item->id)
                    ->select('group_name', 'option_name', 'unit_price_adjustment')->get();
            }
            $restaurant = DB::table('restaurant_settings')->select('name', 'address', 'contact_details')->first();
            abort_unless($restaurant, 503, 'Restaurant settings are not configured.');
            $numbers = new DocumentNumbers();
            $receiptNumber = $numbers->placeholder('RCT');
            $snapshot = ['receipt_number' => $receiptNumber, 'restaurant' => $restaurant, 'bill_number' => $bill->bill_number,
                'order_number' => $order->order_number, 'table' => DB::table('dining_tables')->where('id', $tableId)->value('name'),
                'currency' => $bill->currency, 'items' => $items, 'subtotal' => $bill->subtotal, 'discount' => $bill->discount,
                'zone_percentage_rate' => $bill->zone_percentage_rate, 'zone_charge' => $bill->zone_charge,
                'total' => Money::decimal($due), 'method' => 'cash', 'amount_tendered' => Money::decimal($paid),
                'change' => Money::decimal($paid - $due), 'cashier' => $request->user()->name, 'paid_at' => $now->toISOString()];
            $receipt = DB::table('receipts')->insertGetId(['receipt_number' => $receiptNumber, 'bill_id' => $billId,
                'content_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'issued_at' => $now]);
                            $receiptNumber = $numbers->number('receipt', 'receipts', 'receipt_number', $receipt);
                            $snapshot['receipt_number'] = $receiptNumber;
                            DB::table('receipts')->where('id', $receipt)->update(['receipt_number' => $receiptNumber,
                                'content_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
            $this->lifecycle->dispatch('receipt_id', $receipt, 'cashier', $snapshot);
            $this->audit->record($request->user(), 'payment.cash.completed', 'bill', $billId, null, ['payment_id' => $paymentId, 'receipt_id' => $receipt]);
            $response = ['data' => ['payment_id' => $paymentId, 'receipt_id' => $receipt, 'receipt_number' => $receiptNumber,
                'amount' => Money::decimal($due), 'amount_tendered' => Money::decimal($paid), 'change' => Money::decimal($paid - $due)]];
            $this->idempotency->save($scope, 'cash.payment', $key, $hash, 201, $response);
            return $response;
        });
    }

    private function lockBill(int $id): object
    {
        return DB::table('bills')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
    }

    private function requirePending(object $bill): void
    {
        abort_unless($bill->status === 'pending', 409, 'Bill is not pending.');
        abort_if(Money::cents($bill->tax) !== 0 || Money::cents($bill->service_charge) !== 0, 409, 'This bill uses unsupported charges.');
    }

    private function assertDiscount(object $bill, string $type, string $value): int
    {
        $number = Money::cents($value);
        $subtotal = Money::cents($bill->subtotal);
        abort_if($number < 0 || ($type === 'percentage' && $number > 10000), 422, 'Invalid discount value.');
        $amount = $type === 'percentage' ? intdiv($subtotal * $number + 5000, 10000) : $number;
        abort_if($amount > $subtotal, 422, 'Discount cannot exceed the subtotal.');
        return $amount;
    }
}
