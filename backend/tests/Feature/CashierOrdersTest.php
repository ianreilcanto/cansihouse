<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OrderLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CashierOrdersTest extends TestCase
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

    private function fixture(): array
    {
        $this->user('admin');
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);
        $table = DB::table('dining_tables')->insertGetId(['name' => 'T1', 'zone_id' => $zone, 'capacity' => 4, 'availability_status' => 'available']);
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
        $customer = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $customer->getCookie('customer_access')->getValue());
        $dining = DB::table('dining_sessions')->where('dining_table_id', $table)->value('id');
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->assertCreated()->json('data.id');
        $group = $this->postJson('/api/v1/admin/menu/modifier-groups', ['name' => 'Side', 'min_selections' => 1,
            'max_selections' => 1, 'options' => [['name' => 'Rice', 'price_adjustment' => '10.00']]])->assertCreated()->json('data.id');
        $meal = $this->postJson('/api/v1/admin/menu/items', ['category_id' => $category, 'name' => 'Meal',
            'price' => '100.00', 'destination' => 'kitchen'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/menu/items', ['category_id' => $category, 'name' => 'Drink',
            'price' => '20.00', 'destination' => 'bar'])->assertCreated();
        $this->putJson("/api/v1/admin/menu/items/$meal/modifier-groups", ['group_ids' => [$group]])->assertOk();
        $menu = $this->getJson('/api/v1/customer/menu')->assertOk()->json('data.items');
        $items = array_map(fn ($item) => ['menu_item_id' => $item['id'], 'revision' => $item['revision'],
            'quantity' => 1, 'modifier_option_ids' => array_map(fn ($option) => $option['id'],
                $item['modifier_groups'][0]['options'] ?? [])], $menu);
        return [$table, $dining, ['items' => $items]];
    }

    public function test_cashier_submits_and_routes_own_batches_without_verifying_customers(): void
    {
        [$table, $dining, $payload] = $this->fixture();
        $customerResponse = $this->withHeader('Idempotency-Key', 'customer-test-111')->postJson('/api/v1/customer/orders', $payload)
            ->assertCreated();
        $number = 'ORD-'.str_pad((string) DB::table('orders')->value('id'), 6, '0', STR_PAD_LEFT);
        $customerResponse->assertJsonPath('data.order_number', $number);
        $customerBatch = $customerResponse->json('data.batch_id');
        $cashier = $this->user('cashier');
        $this->getJson('/api/v1/cashier/order-tables')->assertOk()->assertJsonPath('data.0.session_id', $dining);
        $this->getJson('/api/v1/cashier/order-menu')->assertOk()->assertJsonCount(2, 'data.items');
        $this->postJson("/api/v1/staff/batches/$customerBatch/verify")->assertForbidden();
        $path = "/api/v1/cashier/dining-sessions/$dining/orders";
        $this->withHeader('Idempotency-Key', 'cashier-order-first')->postJson($path, $payload)->assertForbidden()->assertJsonPath('code', 'attendance_required');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $batch = $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.status', 'verified')
            ->assertJsonPath('data.order_number', $number)->json('data.batch_id');
        $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.batch_id', $batch)->assertJsonPath('data.order_number', $number);
        $changed = $payload;
        $changed['items'][0]['quantity'] = 2;
        $this->postJson($path, $changed)->assertStatus(409);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_batches', 2);
        $this->assertDatabaseHas('order_batches', ['id' => $customerBatch, 'status' => 'awaiting_verification']);
        $this->assertDatabaseHas('order_batches', ['id' => $batch, 'submitted_by' => $cashier->id, 'verified_by' => $cashier->id, 'status' => 'verified']);
        $this->assertDatabaseHas('preparation_tickets', ['batch_id' => $batch, 'station' => 'kitchen']);
        $this->assertDatabaseHas('preparation_tickets', ['batch_id' => $batch, 'station' => 'bar']);
        $this->assertDatabaseCount('print_dispatches', 2);
        $this->assertEquals(260, (float) DB::table('orders')->value('total'));
        $this->postJson('/api/v1/staff/orders/'.DB::table('orders')->value('id').'/bill-out')->assertForbidden();
        $this->user('bar');
        $this->getJson('/api/v1/cashier/order-tables')->assertForbidden();
        $this->postJson($path, $payload)->assertForbidden();
    }

    public function test_first_order_replays_after_session_closes_but_new_orders_are_rejected(): void
    {
        [$table, $dining, $payload] = $this->fixture();
        $cashier = $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $path = "/api/v1/cashier/dining-sessions/$dining/orders";
        $stale = $payload;
        $stale['items'][0]['revision'] = str_repeat('0', 64);
        $this->withHeader('Idempotency-Key', 'cashier-order-first')->postJson($path, $stale)->assertStatus(409);
        $this->assertDatabaseCount('orders', 0);
        $response = $this->postJson($path, $payload)->assertCreated();
        $batch = $response->json('data.batch_id');
        $number = 'ORD-'.str_pad((string) DB::table('orders')->value('id'), 6, '0', STR_PAD_LEFT);
        $response->assertJsonPath('data.order_number', $number);
        $this->assertDatabaseHas('orders', ['dining_session_id' => $dining, 'customer_table_session_id' => null, 'created_by' => $cashier->id]);
        $this->assertDatabaseHas('order_batches', ['id' => $batch, 'submitted_by' => $cashier->id, 'status' => 'verified']);
        DB::table('dining_sessions')->where('id', $dining)->update(['paid_at' => now(), 'ended_at' => now()]);
        $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.batch_id', $batch)->assertJsonPath('data.order_number', $number);
        $this->withHeader('Idempotency-Key', 'cashier-order-second')->postJson($path, $payload)->assertStatus(409);
        $this->getJson('/api/v1/cashier/order-tables')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('order_batches', 1);
        $this->assertDatabaseCount('print_dispatches', 2);
    }

    public function test_closed_paid_inactive_and_billed_tables_cannot_accept_new_batches(): void
    {
        [$table, $dining, $payload] = $this->fixture();
        $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $path = "/api/v1/cashier/dining-sessions/$dining/orders";
        $this->withHeader('Idempotency-Key', 'cashier-order-first');
        DB::table('dining_tables')->where('id', $table)->update(['is_active' => false]);
        $this->postJson($path, $payload)->assertStatus(409);
        DB::table('dining_tables')->where('id', $table)->update(['is_active' => true]);
        DB::table('dining_sessions')->where('id', $dining)->update(['paid_at' => now()]);
        $this->postJson($path, $payload)->assertStatus(409);
        DB::table('dining_sessions')->where('id', $dining)->update(['paid_at' => null, 'ended_at' => now()]);
        $this->postJson($path, $payload)->assertStatus(409);
        DB::table('dining_sessions')->where('id', $dining)->update(['ended_at' => null]);
        $this->postJson($path, $payload)->assertCreated();
        DB::table('orders')->where('dining_session_id', $dining)->update(['status' => 'bill_out']);
        $this->withHeader('Idempotency-Key', 'cashier-order-second')->postJson($path, $payload)->assertStatus(409);
        $this->getJson('/api/v1/cashier/order-tables')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('order_batches', 1);
    }

    public function test_failed_routing_rolls_back_the_whole_submission(): void
    {
        [, $dining, $payload] = $this->fixture();
        $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->mock(OrderLifecycle::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andThrow(new \RuntimeException('Routing failed.'));
        });
        $this->withHeader('Idempotency-Key', 'cashier-order-first')
            ->postJson("/api/v1/cashier/dining-sessions/$dining/orders", $payload)->assertStatus(500);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_batches', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('idempotency_records', 0);
    }

    public function test_cashier_does_not_infer_a_legacy_orders_session_from_its_table(): void
    {
        [$table, $dining, $payload] = $this->fixture();
        $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $path = "/api/v1/cashier/dining-sessions/$dining/orders";
        DB::table('orders')->insert(['order_number' => 'LEGACY', 'dining_table_id' => $table, 'dining_session_id' => null,
            'status' => 'new', 'currency' => 'PHP', 'subtotal' => '0.00', 'total' => '0.00']);
        $this->withHeader('Idempotency-Key', 'cashier-order-second')->postJson($path, $payload)->assertStatus(409);
        $this->getJson('/api/v1/cashier/order-tables')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_batches', 0);
    }

    public function test_legacy_number_collisions_do_not_block_new_orders(): void
    {
        [$table, $dining, $payload] = $this->fixture();
        DB::table('orders')->insert(['id' => 1000000, 'order_number' => 'ORD-1000001', 'dining_table_id' => $table,
            'status' => 'completed', 'currency' => 'PHP', 'subtotal' => '0.00', 'total' => '0.00']);
        $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->withHeader('Idempotency-Key', 'cashier-order-first')
            ->postJson("/api/v1/cashier/dining-sessions/$dining/orders", $payload)
            ->assertCreated()->assertJsonPath('data.order_number', 'ORD-1000001-2');
        $this->assertDatabaseHas('orders', ['order_number' => 'ORD-1000001', 'status' => 'completed']);
        $this->assertDatabaseHas('orders', ['order_number' => 'ORD-1000001-2', 'dining_session_id' => $dining]);
    }

    public function test_new_orders_have_distinct_numbers_and_ticket_snapshots_use_them(): void
    {
        [$table, $dining, $payload] = $this->fixture();
        $zone = DB::table('dining_tables')->where('id', $table)->value('zone_id');
        $otherTable = DB::table('dining_tables')->insertGetId(['name' => 'T2', 'zone_id' => $zone, 'capacity' => 4, 'availability_status' => 'available']);
        $otherDining = DB::table('dining_sessions')->insertGetId(['dining_table_id' => $otherTable, 'opened_at' => now()]);
        $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $first = $this->withHeader('Idempotency-Key', 'cashier-order-first')
            ->postJson("/api/v1/cashier/dining-sessions/$dining/orders", $payload)
            ->assertCreated()->json('data.order_number');
        $second = $this->withHeader('Idempotency-Key', 'cashier-order-second')
            ->postJson("/api/v1/cashier/dining-sessions/$otherDining/orders", $payload)
            ->assertCreated()->json('data.order_number');
        $firstId = DB::table('orders')->where('dining_session_id', $dining)->value('id');
        $secondId = DB::table('orders')->where('dining_session_id', $otherDining)->value('id');
        $this->assertSame('ORD-'.str_pad((string) $firstId, 6, '0', STR_PAD_LEFT), $first);
        $this->assertSame('ORD-'.str_pad((string) $secondId, 6, '0', STR_PAD_LEFT), $second);
        $this->assertNotSame($first, $second);
        $dispatch = json_decode(DB::table('print_dispatches')->orderBy('id')->value('payload_snapshot'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($first, $dispatch['order_number']);
        $this->assertDatabaseCount('orders', 2);
    }
}
