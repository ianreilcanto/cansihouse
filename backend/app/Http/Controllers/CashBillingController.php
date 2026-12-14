<?php

namespace App\Http\Controllers;

use App\Services\CashBilling;
use App\Services\ReportRange;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CashBillingController extends Controller
{
    public function transactions(Request $request, ReportRange $ranges): JsonResponse
    {
        $data = $request->validate([
            'before_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['sometimes', 'required', 'string', 'max:100'],
            'cashier' => ['sometimes', 'required', 'string', 'max:100'],
        ]);
        $range = isset($data['from']) ? $ranges->parse($request) : null;
        $rows = $this->completedPayments()
            ->when(isset($data['before_id']), fn ($query) => $query->where('payments.id', '<', $data['before_id']))
            ->when($range, fn ($query) => $query->where('payments.paid_at', '>=', $range['start'])
                ->where('payments.paid_at', '<', $range['end']))
            ->when(isset($data['search']), function ($query) use ($data) {
                $search = '%'.$data['search'].'%';
                $query->where(fn ($query) => $query->where('bills.bill_number', 'like', $search)
                    ->orWhere('receipts.receipt_number', 'like', $search));
            })
            ->when(isset($data['cashier']), fn ($query) => $query->where('users.name', 'like', '%'.$data['cashier'].'%'))
            ->select('payments.id', 'payments.amount', 'payments.paid_at', 'bills.bill_number', 'bills.currency',
                'payment_methods.name as method', 'users.name as cashier', 'receipts.receipt_number')
            ->orderByDesc('payments.id')->limit(21)->get();
        $hasMore = $rows->count() > 20;
        if ($hasMore) {
            $rows->pop();
        }
        foreach ($rows as $row) {
            $row->paid_at = $row->paid_at ? Carbon::parse($row->paid_at, 'UTC')->toISOString() : null;
        }
        return response()->json(['data' => $rows, 'next_before_id' => $hasMore ? $rows->last()->id : null])
            ->header('Cache-Control', 'no-store');
    }

    public function transaction(int $payment): JsonResponse
    {
        $row = $this->completedPayments()->where('payments.id', $payment)
            ->leftJoin('print_dispatches', 'print_dispatches.receipt_id', '=', 'receipts.id')
            ->select('payments.id', 'payments.amount', 'payments.amount_tendered', 'payments.change', 'payments.paid_at',
                'bills.bill_number', 'bills.currency', 'payment_methods.name as method', 'users.name as cashier',
                'receipts.receipt_number', 'receipts.content_snapshot', 'print_dispatches.state as print_state')->first();
        abort_unless($row, 404);
        $row->paid_at = $row->paid_at ? Carbon::parse($row->paid_at, 'UTC')->toISOString() : null;
        $row->receipt = $row->content_snapshot === null ? null : json_decode($row->content_snapshot, true, 512, JSON_THROW_ON_ERROR);
        unset($row->content_snapshot);
        return response()->json(['data' => $row])->header('Cache-Control', 'no-store');
    }

    private function completedPayments(): \Illuminate\Database\Query\Builder
    {
        return DB::table('payments')->join('bills', 'bills.id', '=', 'payments.bill_id')
            ->join('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
            ->join('users', 'users.id', '=', 'payments.cashier_id')
            ->leftJoin('receipts', 'receipts.bill_id', '=', 'bills.id')
            ->where('payments.status', 'completed')->where('bills.status', 'completed');
    }

    public function bills(): JsonResponse
    {
        $bills = DB::table('bills')->where('status', 'pending')->orderBy('id')->get();
        foreach ($bills as $bill) {
            $bill->orders = DB::table('bill_orders')->join('orders', 'orders.id', '=', 'bill_orders.order_id')
                ->join('dining_tables', 'dining_tables.id', '=', 'orders.dining_table_id')
                ->leftJoin('table_zones', 'table_zones.id', '=', 'dining_tables.zone_id')
                ->where('bill_orders.bill_id', $bill->id)
                ->select('orders.id', 'orders.order_number', 'dining_tables.name as table_name', 'table_zones.name as current_zone_name')->get();
            foreach ($bill->orders as $order) {
                $order->items = DB::table('order_items')->where('order_id', $order->id)->where('status', '!=', 'cancelled')
                    ->select('id', 'name', 'quantity', 'line_total', 'notes')->orderBy('id')->get();
                foreach ($order->items as $item) {
                    $item->modifiers = DB::table('order_item_modifiers')->where('order_item_id', $item->id)
                        ->select('group_name', 'option_name')->get();
                }
            }
            $bill->discount_requests = DB::table('discount_requests')->where('bill_id', $bill->id)->orderBy('id')->get();
        }
        return response()->json(['data' => $bills]);
    }

    public function requestDiscount(Request $request, int $bill, CashBilling $billing): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:fixed,percentage'],
            'value' => ['required', 'string', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'reason' => ['required', 'string', 'max:1000', 'regex:/\S/'],
        ]);
        $id = DB::transaction(fn () => $billing->requestDiscount($bill, $data, $request->user()));
        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function paymentStatus(int $bill): JsonResponse
    {
        $row = DB::table('bills')->where('id', $bill)->select('id', 'bill_number', 'status', 'currency', 'total')->first();
        abort_unless($row, 404);
        $payment = DB::table('payments')->where('bill_id', $bill)->where('status', 'completed')
            ->select('amount', 'amount_tendered', 'change', 'paid_at')->first();
        $receipt = DB::table('receipts')->where('bill_id', $bill)->value('receipt_number');
        return response()->json(['data' => ['bill' => $row, 'payment' => $payment, 'receipt_number' => $receipt]])
            ->header('Cache-Control', 'no-store');
    }

    public function requests(): JsonResponse
    {
        return response()->json(['data' => DB::table('discount_requests')
            ->join('bills', 'bills.id', '=', 'discount_requests.bill_id')
            ->join('users', 'users.id', '=', 'discount_requests.requested_by')
            ->where('discount_requests.status', 'pending')
            ->select('discount_requests.*', 'bills.bill_number', 'bills.subtotal', 'users.name as requester')
            ->orderBy('discount_requests.id')->get()]);
    }

    public function decide(Request $request, int $discount, CashBilling $billing): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,reject']]);
        DB::transaction(fn () => $billing->decide($discount, $data['decision'], $request->user()));
        return response()->json(['message' => 'Discount request reviewed.']);
    }

    public function cash(Request $request, int $bill, CashBilling $billing): JsonResponse
    {
        $data = $request->validate([
            'amount_tendered' => ['required', 'string', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        return response()->json($billing->pay($request, $bill, $data['amount_tendered'], (int) $data['version']), 201)->header('Cache-Control', 'no-store');
    }
}
