<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireOrderingEnabled;
use App\Services\CustomerAccess;
use App\Services\CustomerMenu;
use App\Services\CustomerOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CustomerOrderingController extends Controller
{
    public function exchange(Request $request, CustomerAccess $access): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/']]);
        abort_unless(Schema::hasColumn('dining_sessions', 'opened_from_qr'), 503, 'Table assignment is unavailable until the database is upgraded.');
        $token = bin2hex(random_bytes(32));
        DB::transaction(function () use ($data, $token) {
            $qr = DB::table('table_qr_codes')->where('token_hash', hash('sha256', $data['token']))->first();
            abort_unless($qr, 404, 'Invalid table QR code.');
            $table = DB::table('dining_tables')->where('id', $qr->dining_table_id)->lockForUpdate()->first();
            abort_unless($table && $table->is_active && ! $table->deleted_at, 409, 'This table is unavailable.');
            $qr = DB::table('table_qr_codes')->where('id', $qr->id)->whereNull('revoked_at')->lockForUpdate()->first();
            abort_unless($qr, 404, 'Invalid table QR code.');
            $dining = DB::table('dining_sessions')->where('dining_table_id', $table->id)->whereNull('ended_at')->lockForUpdate()->first();
            abort_if($dining && ($dining->paid_at ?? null), 409, 'This table is awaiting staff reset.');
            if (! $dining) {
                abort_unless($table->availability_status === 'available', 409, 'This table is not available. Please ask staff for help.');
                abort_if(DB::table('orders')->where('dining_table_id', $table->id)
                    ->whereNotIn('status', ['completed', 'cancelled'])->lockForUpdate()->first(), 409, 'This table has an unfinished order. Please ask staff for help.');
                $id = DB::table('dining_sessions')->insertGetId([
                    'dining_table_id' => $table->id, 'opened_by' => null, 'opened_from_qr' => true, 'opened_at' => now(),
                ]);
                $dining = DB::table('dining_sessions')->where('id', $id)->first();
            }
            DB::table('customer_table_sessions')->insert([
                'dining_table_id' => $table->id, 'table_qr_code_id' => $qr->id, 'dining_session_id' => $dining->id,
                'credential_hash' => hash('sha256', $token), 'approval_reference' => strtoupper(Str::random(10)),
                'confirmed_at' => now(), 'expires_at' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
        $cookie = Cookie::make('customer_access', $token, 525600, '/api/v1/customer', null, $request->isSecure(), true, false, 'lax');
        $request->cookies->set('customer_access', $token);
        return response()->json(['data' => $access->display($access->current($request))], 201)
            ->withCookie($cookie)->header('Cache-Control', 'no-store');
    }

    public function session(Request $request, CustomerAccess $access): JsonResponse
    {
        return response()->json(['data' => $access->display($access->current($request))])->header('Cache-Control', 'no-store');
    }

    public function menu(Request $request, CustomerAccess $access, CustomerMenu $menu): JsonResponse
    {
        $access->current($request);
        return response()->json(['data' => $menu->catalog()])
            ->header('Cache-Control', 'no-store');
    }

    public function currentOrder(Request $request, CustomerAccess $access): JsonResponse
    {
        $customer = $access->current($request);
        $order = DB::transaction(function () use ($request, $access, $customer) {
            DB::table('dining_tables')->where('id', $customer->dining_table_id)->lockForUpdate()->first();
            $current = $access->current($request);
            abort_unless($current->id === $customer->id, 401, 'Table access has ended.');
            $order = DB::table('orders')->where('dining_session_id', $current->dining_session_id)
                ->select('id', 'order_number', 'status', 'currency', 'subtotal')->first();
            if (! $order) {
                return null;
            }
            $items = DB::table('order_items')->where('order_id', $order->id)
                ->select('id', 'name', 'quantity', 'line_total', 'status', 'notes')->orderBy('id')->get();
            foreach ($items as $item) {
                $item->modifiers = DB::table('order_item_modifiers')->where('order_item_id', $item->id)
                    ->select('group_name', 'option_name')->get();
            }
            unset($order->id);
            $order->items = $items;
            return $order;
        });
        return response()->json(['data' => $order])->header('Cache-Control', 'no-store');
    }

    public function order(Request $request, CustomerAccess $access, CustomerOrders $orders): JsonResponse
    {
        $customer = $access->current($request);
        if (! RequireOrderingEnabled::available()) {
            return response()->json(['code' => 'ordering_unavailable', 'message' => 'Ordering is not available until the staff workflow is ready.'], 503)
                ->header('Cache-Control', 'no-store');
        }
        $data = $orders->validated($request);
        return response()->json($orders->submit($request, $customer, $data), 201)->header('Cache-Control', 'no-store');
    }
}
