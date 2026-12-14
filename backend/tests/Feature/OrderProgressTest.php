<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderProgressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:5173'], 'ordering.enabled' => true]);
        $this->withHeader('Origin', 'http://localhost:5173')->withCredentials();
        $this->seed();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('name', $role)->value('id')]);
        $this->actingAs($user, 'web');
        return $user;
    }

    private function createOrder(bool $includeDrink = true, string $drinkStation = 'bar'): array
    {
        $this->user('admin');
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);
        $table = DB::table('dining_tables')->insertGetId(['name' => 'T1', 'zone_id' => $zone, 'capacity' => 4, 'availability_status' => 'available']);
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
        $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $response->getCookie('customer_access')->getValue());
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/menu/items', ['category_id' => $category, 'name' => 'Meal',
            'price' => '100.00', 'destination' => 'kitchen'])->assertCreated();
        if ($includeDrink) {
            $this->postJson('/api/v1/admin/menu/items', ['category_id' => $category, 'name' => 'Drink',
                'price' => '20.00', 'destination' => $drinkStation])->assertCreated();
        }
        $items = collect($this->getJson('/api/v1/customer/menu')->assertOk()->json('data.items'))
            ->map(fn ($item) => ['menu_item_id' => $item['id'], 'quantity' => $item['name'] === 'Meal' ? 2 : 1,
                'revision' => $item['revision'], 'modifier_option_ids' => []])->all();
        $batch = $this->withHeader('Idempotency-Key', 'progress-order-111')
            ->postJson('/api/v1/customer/orders', ['items' => $items])->assertCreated()->json('data.batch_id');
        return [(int) DB::table('orders')->value('id'), $batch, $table];
    }

    public function test_cancellation_preserves_station_history_and_excludes_the_line_from_payment(): void
    {
        [$order, $batch] = $this->createOrder();
        $server = $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->getJson('/api/v1/order-progress')->assertOk()
            ->assertJsonPath('timezone', 'Asia/Manila')->assertJsonPath('data.0.items.0.status', 'awaiting_verification');
        $meal = DB::table('order_items')->where('name', 'Meal')->value('id');
        $cashier = $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $version = (int) DB::table('orders')->where('id', $order)->value('version');
        $path = "/api/v1/cashier/orders/$order/items/$meal/cancel";
        $this->postJson($path, ['version' => $version, 'reason' => 'Customer changed mind'])->assertStatus(409);
        $this->actingAs($server, 'web');
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        $this->assertDatabaseCount('preparation_tickets', 2);
        $this->assertSame(2, DB::table('preparation_tickets')->where('state', 'preparing')->count());
        $this->assertDatabaseCount('print_dispatches', 2);
        $drink = DB::table('order_items')->where('name', 'Drink')->value('id');
        $version = (int) DB::table('orders')->where('id', $order)->value('version');
        $path = "/api/v1/cashier/orders/$order/items/$meal/cancel";
        $this->postJson($path, ['version' => $version, 'reason' => 'Customer changed mind'])->assertForbidden();
        $this->user('cashier');
        $this->postJson($path, ['version' => $version, 'reason' => 'Customer changed mind'])->assertForbidden();
        $this->actingAs($cashier, 'web');
        $this->postJson($path, ['version' => $version, 'reason' => '   '])->assertUnprocessable();
        $this->postJson($path, ['version' => $version - 1, 'reason' => 'Customer changed mind'])->assertStatus(409);
        $this->postJson($path, ['version' => $version, 'reason' => 'Customer changed mind'])->assertOk();
        $this->postJson($path, ['version' => $version, 'reason' => 'Customer changed mind'])->assertStatus(409);
        $this->postJson($path, ['version' => $version + 1, 'reason' => 'Customer changed mind'])->assertStatus(409);
        $this->assertDatabaseHas('orders', ['id' => $order, 'subtotal' => '20.00', 'total' => '20.00']);
        $this->assertDatabaseHas('order_item_status_histories', ['order_item_id' => $meal, 'new_status' => 'cancelled',
            'actor_id' => $cashier->id, 'reason' => 'Customer changed mind']);
        $this->assertSame(1, DB::table('order_edit_logs')->where('reason', 'Customer changed mind')->count());
        $this->getJson('/api/v1/order-progress')->assertOk()->assertJsonPath('data.0.items.0.status', 'cancelled');
        $this->user('kitchen');
        $this->getJson('/api/v1/stations/kitchen/tickets')->assertOk()->assertJsonPath('data.0.items.0.state', 'cancelled');
        $this->user('bar');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $ticket = DB::table('preparation_tickets')->where('station', 'bar')->value('id');
        $this->postJson("/api/v1/stations/bar/tickets/$ticket/ready")->assertOk();
        $this->actingAs($cashier, 'web');
        $this->postJson("/api/v1/cashier/orders/$order/items/$drink/cancel", [
            'version' => DB::table('orders')->where('id', $order)->value('version'), 'reason' => 'Too late',
        ])->assertStatus(409);
        $this->actingAs($server, 'web');
        $this->getJson('/api/v1/order-progress')->assertOk()->assertJsonPath('data.0.items.1.status', 'ready')
            ->assertJsonPath('data.0.items.0.status', 'cancelled');
        $this->assertNotNull($this->getJson('/api/v1/order-progress')->json('data.0.items.1.ready_at'));
        $this->postJson("/api/v1/staff/orders/$order/serve", ['item_ids' => [$drink]])->assertOk();
        $bill = $this->postJson("/api/v1/staff/orders/$order/bill-out")->assertCreated()->json('data.bill_id');
        $this->actingAs($cashier, 'web');
        $this->getJson('/api/v1/cashier/bills')->assertOk()->assertJsonCount(1, 'data.0.orders.0.items')
            ->assertJsonPath('data.0.orders.0.items.0.name', 'Drink');
        $billVersion = DB::table('bills')->where('id', $bill)->value('version');
        $this->withHeader('Idempotency-Key', 'progress-payment-111')
            ->postJson("/api/v1/cashier/bills/$bill/cash", ['version' => $billVersion, 'amount_tendered' => '20.00'])->assertCreated();
        $snapshot = json_decode(DB::table('receipts')->value('content_snapshot'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Meal', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('Drink', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('payments', ['bill_id' => $bill, 'amount' => '20.00', 'status' => 'completed']);
        $this->assertSame(sprintf('BILL-%06d', $bill), DB::table('bills')->where('id', $bill)->value('bill_number'));
        $this->assertMatchesRegularExpression('/^RCT-\d{6}$/', DB::table('receipts')->value('receipt_number'));
        $this->assertSame(DB::table('receipts')->value('receipt_number'), $snapshot['receipt_number']);
    }

    public function test_admin_can_configure_bill_and_receipt_numbering(): void
    {
        $this->user('server');
        $this->putJson('/api/v1/admin/document-numbering', ['bill_prefix' => 'B', 'receipt_prefix' => 'R', 'number_digits' => 4])->assertForbidden();
        $this->user('admin');
        $this->getJson('/api/v1/admin/document-numbering')->assertOk()->assertJsonPath('data.bill_prefix', 'BILL');
        $this->putJson('/api/v1/admin/document-numbering', ['bill_prefix' => 'bad prefix', 'receipt_prefix' => 'R', 'number_digits' => 4])->assertUnprocessable();
        $this->putJson('/api/v1/admin/document-numbering', ['bill_prefix' => 'bill', 'receipt_prefix' => 'r', 'number_digits' => 2])->assertUnprocessable();
        $this->putJson('/api/v1/admin/document-numbering', ['bill_prefix' => 'inv', 'receipt_prefix' => 'or', 'number_digits' => 8])
            ->assertOk()->assertJsonPath('data.bill_prefix', 'INV')->assertJsonPath('data.number_digits', 8);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'document_numbering.updated')->count());
        $this->assertSame('INV-00000007', (new \App\Services\DocumentNumbers())->number('bill', 'bills', 'bill_number', 7));
    }

    public function test_preexisting_new_item_can_be_marked_ready_with_both_transitions_recorded(): void
    {
        [$order, $batch] = $this->createOrder(false);
        $server = $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        DB::table('order_items')->where('order_id', $order)->update(['status' => 'new']);
        DB::table('preparation_ticket_items')->where('order_id', $order)->update(['state' => 'new']);
        DB::table('preparation_tickets')->where('order_id', $order)->update(['state' => 'new']);
        $item = DB::table('order_items')->where('order_id', $order)->value('id');
        $this->postJson("/api/v1/order-progress/orders/$order/items/$item/ready")->assertOk();
        $this->assertDatabaseHas('order_items', ['id' => $item, 'status' => 'ready']);
        foreach (['preparing', 'ready'] as $status) {
            $this->assertDatabaseHas('order_item_status_histories', ['order_item_id' => $item, 'new_status' => $status, 'actor_id' => $server->id]);
        }
        $this->postJson("/api/v1/order-progress/orders/$order/items/$item/ready")->assertStatus(409);
    }

    public function test_preexisting_new_ticket_can_still_be_started(): void
    {
        [$order, $batch] = $this->createOrder(false);
        $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        DB::table('order_items')->where('order_id', $order)->update(['status' => 'new']);
        DB::table('preparation_ticket_items')->where('order_id', $order)->update(['state' => 'new']);
        DB::table('preparation_tickets')->where('order_id', $order)->update(['state' => 'new']);
        $item = DB::table('order_items')->where('order_id', $order)->value('id');
        $this->user('kitchen');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $ticket = DB::table('preparation_tickets')->where('order_id', $order)->value('id');
        $this->postJson("/api/v1/stations/kitchen/tickets/$ticket/start")->assertOk();
        $this->assertDatabaseHas('order_items', ['order_id' => $order, 'status' => 'preparing']);
    }

    public function test_waiter_and_cashier_advance_items_and_preserve_history_and_station_states(): void
    {
        [$order, $batch] = $this->createOrder();
        $server = $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        $meal = DB::table('order_items')->where('name', 'Meal')->value('id');
        $drink = DB::table('order_items')->where('name', 'Drink')->value('id');
        $mealPath = "/api/v1/order-progress/orders/$order/items/$meal";
        $drinkPath = "/api/v1/order-progress/orders/$order/items/$drink";
        $this->postJson("$mealPath/served")->assertStatus(409);
        $this->postJson("$mealPath/ready")->assertOk();
        $this->postJson("$mealPath/ready")->assertStatus(409);
        $this->assertDatabaseHas('order_item_status_histories', ['order_item_id' => $meal, 'new_status' => 'ready', 'actor_id' => $server->id]);
        $this->assertDatabaseHas('order_items', ['id' => $drink, 'status' => 'preparing']);
        $cashier = $this->user('cashier');
        $this->postJson("$mealPath/served")->assertForbidden()->assertJsonPath('code', 'attendance_required');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("$mealPath/served")->assertOk();
        $this->postJson("$mealPath/served")->assertStatus(409);
        $this->postJson("$drinkPath/ready")->assertOk();
        $this->assertDatabaseHas('order_item_status_histories', ['order_item_id' => $meal, 'new_status' => 'served', 'actor_id' => $cashier->id]);
        $this->assertDatabaseHas('order_item_status_histories', ['order_item_id' => $drink, 'new_status' => 'ready', 'actor_id' => $cashier->id]);
        $this->getJson('/api/v1/order-progress')->assertOk()->assertJsonPath('data.0.items.0.status', 'served')
            ->assertJsonPath('data.0.items.1.status', 'ready')->assertJsonPath('data.0.assigned_waiter', $server->name);
        $this->actingAs($server, 'web');
        $this->postJson("$drinkPath/served")->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $order, 'status' => 'served']);
        $this->assertDatabaseHas('preparation_ticket_items', ['order_item_id' => $drink, 'state' => 'served', 'served_by' => $server->id]);
        $this->user('bar');
        $this->postJson("$drinkPath/ready")->assertForbidden();
    }

    public function test_ticket_action_advances_active_lines_without_reviving_a_cancelled_line(): void
    {
        [$order, $batch] = $this->createOrder(true, 'kitchen');
        $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $meal = DB::table('order_items')->where('name', 'Meal')->value('id');
        $version = DB::table('orders')->where('id', $order)->value('version');
        $this->postJson("/api/v1/cashier/orders/$order/items/$meal/cancel", ['version' => $version, 'reason' => 'Unavailable'])->assertOk();
        $this->user('kitchen');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $ticket = DB::table('preparation_tickets')->where('order_id', $order)->value('id');
        $this->postJson("/api/v1/stations/kitchen/tickets/$ticket/ready")->assertOk();
        $this->assertDatabaseHas('preparation_tickets', ['id' => $ticket, 'state' => 'ready']);
        $this->assertDatabaseHas('order_items', ['id' => $meal, 'status' => 'cancelled']);
        $this->assertDatabaseHas('order_items', ['order_id' => $order, 'name' => 'Drink', 'status' => 'ready']);
    }

    public function test_cancelling_the_last_item_cancels_the_order_without_releasing_the_table(): void
    {
        [$order, $batch, $table] = $this->createOrder(false);
        $server = $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $item = DB::table('order_items')->where('order_id', $order)->value('id');
        $version = DB::table('orders')->where('id', $order)->value('version');
        $this->postJson("/api/v1/cashier/orders/$order/items/$item/cancel", ['version' => $version, 'reason' => 'Unavailable'])->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $order, 'status' => 'cancelled', 'total' => '0.00']);
        $this->assertDatabaseHas('preparation_tickets', ['order_id' => $order, 'state' => 'cancelled']);
        $this->assertDatabaseHas('dining_sessions', ['dining_table_id' => $table, 'ended_at' => null]);
        $this->assertDatabaseCount('bills', 0);
        $this->getJson('/api/v1/order-progress')->assertOk()->assertJsonPath('data.0.status', 'cancelled')
            ->assertJsonPath('data.0.items.0.status', 'cancelled');
        $this->postJson("/api/v1/order-progress/orders/$order/items/$item/ready")->assertStatus(409);
        $this->postJson("/api/v1/order-progress/orders/$order/items/$item/served")->assertStatus(409);
        $this->actingAs($server, 'web');
        $this->postJson("/api/v1/staff/customer-access/tables/$table/end")->assertOk();
        $this->assertNotNull(DB::table('dining_sessions')->where('dining_table_id', $table)->value('ended_at'));
    }
}
