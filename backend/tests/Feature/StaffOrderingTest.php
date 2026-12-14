<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StaffOrderingTest extends TestCase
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
        $token = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/menu/items', ['category_id' => $category, 'name' => 'Meal',
            'price' => '100.00', 'destination' => 'kitchen'])->assertCreated();
        return [$table, $token, $zone];
    }

    private function payload(string $path): array
    {
        $item = $this->getJson($path)->assertOk()->json('data.items.0');
        return ['items' => [['menu_item_id' => $item['id'], 'revision' => $item['revision'],
            'quantity' => 2, 'modifier_option_ids' => []]]];
    }

    public function test_waiter_opens_a_table_and_creates_an_order_awaiting_verification_without_a_customer_phone(): void
    {
        [$table, $token] = $this->fixture();
        $waiter = $this->user('server');
        $this->getJson('/api/v1/staff-ordering/tables')->assertOk()->assertJsonPath('data.0.table_id', $table)
            ->assertJsonPath('data.0.session_id', null);
        $this->postJson("/api/v1/staff-ordering/tables/$table/open")->assertForbidden()->assertJsonPath('code', 'attendance_required');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $dining = $this->postJson("/api/v1/staff-ordering/tables/$table/open")->assertCreated()->json('data.id');
        $this->postJson("/api/v1/staff-ordering/tables/$table/open")->assertStatus(409);
        $this->getJson('/api/v1/staff-ordering/tables')->assertOk()->assertJsonPath('data.0.session_id', $dining);
        $payload = $this->payload('/api/v1/staff/menu');
        $path = "/api/v1/staff/dining-sessions/$dining/orders";
        $stale = $payload;
        $stale['items'][0]['revision'] = str_repeat('0', 64);
        $this->withHeader('Idempotency-Key', 'waiter-first-order')->postJson($path, $stale)->assertStatus(409);
        $this->assertDatabaseCount('orders', 0);
        $batch = $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.status', 'awaiting_verification')->json('data.batch_id');
        $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.batch_id', $batch);
        $changed = $payload;
        $changed['items'][0]['quantity'] = 1;
        $this->postJson($path, $changed)->assertStatus(409);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_batches', 1);
        $this->assertDatabaseCount('customer_table_sessions', 0);
        $this->assertDatabaseCount('preparation_tickets', 0);
        $this->assertDatabaseHas('orders', ['dining_session_id' => $dining, 'created_by' => $waiter->id, 'total' => '200.00']);
        $this->assertDatabaseHas('order_batches', ['id' => $batch, 'submitted_by' => $waiter->id, 'status' => 'awaiting_verification']);
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        $this->assertDatabaseHas('preparation_tickets', ['batch_id' => $batch, 'station' => 'kitchen', 'state' => 'preparing']);
        $customer = $this->postJson('/api/v1/customer/table-sessions', ['token' => $token])->assertCreated();
        $this->withCookie('customer_access', $customer->getCookie('customer_access')->getValue())
            ->getJson('/api/v1/customer/order')->assertOk()->assertJsonPath('data.order_number', DB::table('orders')->value('order_number'));
    }

    public function test_cashier_opens_a_table_and_routes_a_first_order_with_retry_protection(): void
    {
        [$table] = $this->fixture();
        $cashier = $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $dining = $this->postJson("/api/v1/staff-ordering/tables/$table/open")->assertCreated()->json('data.id');
        $payload = $this->payload('/api/v1/cashier/order-menu');
        $path = "/api/v1/cashier/dining-sessions/$dining/orders";
        $batch = $this->withHeader('Idempotency-Key', 'cashier-first-order')
            ->postJson($path, $payload)->assertCreated()->assertJsonPath('data.status', 'verified')->json('data.batch_id');
        $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.batch_id', $batch);
        $this->assertDatabaseHas('order_batches', ['id' => $batch, 'submitted_by' => $cashier->id, 'verified_by' => $cashier->id]);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('preparation_tickets', 1);
        $this->assertDatabaseCount('print_dispatches', 1);
        $this->assertDatabaseCount('customer_table_sessions', 0);
    }

    public function test_waiter_can_add_to_a_cashier_order_without_reverifying_existing_work(): void
    {
        [$table] = $this->fixture();
        $cashier = $this->user('cashier');
        DB::table('role_user')->insert(['user_id' => $cashier->id, 'role_id' => DB::table('roles')->where('name', 'server')->value('id')]);
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $dining = $this->postJson("/api/v1/staff-ordering/tables/$table/open")->assertCreated()->json('data.id');
        $cashierBatch = $this->withHeader('Idempotency-Key', 'cashier-first-order')
            ->postJson("/api/v1/cashier/dining-sessions/$dining/orders", $this->payload('/api/v1/cashier/order-menu'))
            ->assertCreated()->json('data.batch_id');
        $this->assertDatabaseCount('order_waiter_assignments', 0);
        $firstWaiter = $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $waiterBatch = $this->withHeader('Idempotency-Key', 'waiter-second-order')
            ->postJson("/api/v1/staff/dining-sessions/$dining/orders", $this->payload('/api/v1/staff/menu'))
            ->assertCreated()->assertJsonPath('data.status', 'awaiting_verification')->json('data.batch_id');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('order_batches', ['id' => $cashierBatch, 'status' => 'verified']);
        $this->assertDatabaseHas('order_batches', ['id' => $waiterBatch, 'status' => 'awaiting_verification']);
        $this->assertDatabaseCount('preparation_tickets', 1);
        $this->assertDatabaseHas('orders', ['dining_session_id' => $dining, 'total' => '400.00']);
        $this->postJson("/api/v1/staff/batches/$waiterBatch/verify")->assertOk();
        $order = DB::table('orders')->where('dining_session_id', $dining)->value('id');
        $this->assertDatabaseHas('order_waiter_assignments', ['order_id' => $order, 'waiter_id' => $firstWaiter->id, 'batch_id' => $waiterBatch]);
        $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $laterBatch = $this->withHeader('Idempotency-Key', 'waiter-third-order')
            ->postJson("/api/v1/staff/dining-sessions/$dining/orders", $this->payload('/api/v1/staff/menu'))->assertCreated()->json('data.batch_id');
        $this->postJson("/api/v1/staff/batches/$laterBatch/verify")->assertOk();
        DB::table('role_user')->where('user_id', $firstWaiter->id)->delete();
        $this->getJson('/api/v1/order-progress')->assertOk()->assertJsonPath('data.0.assigned_waiter', $firstWaiter->name);
        $this->assertDatabaseCount('order_waiter_assignments', 1);
    }

    public function test_authorization_and_existing_table_safety_rules_are_preserved(): void
    {
        [$table, , $zone] = $this->fixture();
        $withoutQr = DB::table('dining_tables')->insertGetId(['name' => 'T2', 'zone_id' => $zone, 'capacity' => 2, 'availability_status' => 'available']);
        $this->user('bar');
        $this->getJson('/api/v1/staff-ordering/tables')->assertForbidden();
        $this->postJson("/api/v1/staff-ordering/tables/$table/open")->assertForbidden();
        $this->user('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->getJson('/api/v1/staff-ordering/tables')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/staff-ordering/tables/$withoutQr/open")->assertStatus(409);
        $dining = $this->postJson("/api/v1/staff-ordering/tables/$table/open")->assertCreated()->json('data.id');
        $this->postJson("/api/v1/staff/dining-sessions/$dining/orders", [])->assertForbidden();
        $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/cashier/dining-sessions/$dining/orders", [])->assertForbidden();
        DB::table('dining_sessions')->where('id', $dining)->update(['paid_at' => now()]);
        $this->getJson('/api/v1/staff-ordering/tables')->assertOk()->assertJsonCount(0, 'data');
        $this->withHeader('Idempotency-Key', 'waiter-closed-order')
            ->postJson("/api/v1/staff/dining-sessions/$dining/orders", $this->payload('/api/v1/staff/menu'))->assertStatus(409);
    }
}
