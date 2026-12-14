<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ServerOrdersTest extends TestCase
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

    public function test_server_edits_adds_verifies_serves_and_bills_a_shared_order(): void
    {
        $this->user('admin');
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);
        $table = DB::table('dining_tables')->insertGetId(['name' => 'T1', 'zone_id' => $zone, 'capacity' => 4, 'availability_status' => 'available']);
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
        $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $response->getCookie('customer_access')->getValue());
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->json('data.id');
        $group = $this->postJson('/api/v1/admin/menu/modifier-groups', ['name' => 'Side', 'min_selections' => 1,
            'max_selections' => 1, 'options' => [['name' => 'Rice', 'price_adjustment' => '10.00']]])->json('data.id');
        $meal = $this->postJson('/api/v1/admin/menu/items', ['category_id' => $category, 'name' => 'Meal',
            'price' => '100.00', 'destination' => 'kitchen'])->assertCreated()->json('data.id');
        $drink = $this->postJson('/api/v1/admin/menu/items', ['category_id' => $category, 'name' => 'Drink',
            'price' => '20.00', 'destination' => 'bar'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/admin/menu/items/$meal/modifier-groups", ['group_ids' => [$group]])->assertOk();
        $menu = collect($this->getJson('/api/v1/customer/menu')->assertOk()->json('data.items'))->keyBy('id');
        $rice = $menu[$meal]['modifier_groups'][0]['options'][0]['id'];
        $payload = ['items' => [['menu_item_id' => $meal, 'quantity' => 1, 'revision' => $menu[$meal]['revision'], 'modifier_option_ids' => [$rice]]]];
        $batch = $this->withHeader('Idempotency-Key', 'customer-test-111')->postJson('/api/v1/customer/orders', $payload)->assertCreated()->json('data.batch_id');
        $order = DB::table('orders')->value('id');
        $line = DB::table('order_items')->value('id');
        $version = DB::table('orders')->value('version');
        $employee = $this->user('server');
        $edit = ['quantity' => 2, 'notes' => 'Less spicy', 'version' => $version];
        $this->patchJson("/api/v1/staff/orders/$order/items/$line", $edit)->assertForbidden();
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->getJson('/api/v1/staff/menu')->assertOk();
        $this->patchJson("/api/v1/staff/orders/$order/items/$line", $edit + ['destination' => 'bar'])->assertUnprocessable();
        $this->patchJson("/api/v1/staff/orders/$order/items/$line", $edit)->assertOk();
        $this->assertSame(220.0, (float) DB::table('orders')->where('id', $order)->value('subtotal'));
        $this->assertDatabaseHas('order_items', ['id' => $line, 'destination' => 'kitchen', 'quantity' => 2, 'notes' => 'Less spicy']);
        $this->patchJson("/api/v1/staff/orders/$order/items/$line", $edit)->assertStatus(409);
        $this->postJson("/api/v1/staff/batches/$batch/verify", ['version' => $version])->assertStatus(409);
        $this->postJson("/api/v1/staff/batches/$batch/verify", ['version' => DB::table('orders')->value('version')])->assertOk();
        $this->postJson("/api/v1/staff/batches/$batch/verify", ['version' => DB::table('orders')->value('version')])->assertStatus(409);
        $this->patchJson("/api/v1/staff/orders/$order/items/$line", ['quantity' => 3, 'notes' => null, 'version' => DB::table('orders')->value('version')])->assertStatus(409);
        $addition = ['items' => [['menu_item_id' => $drink, 'quantity' => 1, 'revision' => $menu[$drink]['revision'], 'modifier_option_ids' => []]]];
        $this->withHeader('Idempotency-Key', 'staff-add-test-111');
        $stale = $addition;
        $stale['items'][0]['revision'] = str_repeat('0', 64);
        $this->postJson("/api/v1/staff/orders/$order/batches", $stale)->assertStatus(409);
        $wrongStation = $addition;
        $wrongStation['items'][0]['destination'] = 'kitchen';
        $this->postJson("/api/v1/staff/orders/$order/batches", $wrongStation)->assertUnprocessable();
        $second = $this->postJson("/api/v1/staff/orders/$order/batches", $addition)->assertCreated()->json('data.batch_id');
        $this->postJson("/api/v1/staff/orders/$order/batches", $addition)->assertCreated()->assertJsonPath('data.batch_id', $second);
        $changed = $addition;
        $changed['items'][0]['quantity'] = 2;
        $this->postJson("/api/v1/staff/orders/$order/batches", $changed)->assertStatus(409);
        $this->assertDatabaseHas('order_batches', ['id' => $second, 'customer_table_session_id' => null, 'submitted_by' => $employee->id]);
        $this->assertDatabaseCount('order_batches', 2);
        $this->assertDatabaseCount('order_edit_logs', 2);
        $this->postJson("/api/v1/staff/orders/$order/bill-out")->assertStatus(409);
        $beforeSecondVerification = DB::table('orders')->value('version');
        $this->postJson("/api/v1/staff/batches/$second/verify")->assertOk();
        $this->assertSame((int) $beforeSecondVerification + 1, (int) DB::table('orders')->value('version'));
        $this->assertDatabaseHas('preparation_tickets', ['batch_id' => $batch, 'station' => 'kitchen']);
        $this->assertDatabaseHas('preparation_tickets', ['batch_id' => $second, 'station' => 'bar']);
        $this->assertDatabaseCount('print_dispatches', 2);
        $snapshot = json_decode(DB::table('preparation_ticket_items')->where('order_item_id', $line)->value('item_snapshot'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $snapshot['quantity']);
        $this->assertSame('Less spicy', $snapshot['notes']);
        $this->user('kitchen');
        $this->getJson('/api/v1/staff/orders')->assertForbidden();
        $this->getJson('/api/v1/stations/bar/tickets')->assertForbidden();
        $this->getJson('/api/v1/stations/kitchen/tickets')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.table_name', 'T1')->assertJsonPath('data.0.items.0.item_snapshot.name', 'Meal')
            ->assertJsonMissing(['name' => 'Drink']);
        $this->patchJson("/api/v1/staff/orders/$order/items/$line", $edit)->assertForbidden();
        $kitchenTicket = DB::table('preparation_tickets')->where('station', 'kitchen')->value('id');
        $this->postJson("/api/v1/stations/kitchen/tickets/$kitchenTicket/start")->assertStatus(409);
        $this->postJson("/api/v1/stations/kitchen/tickets/$kitchenTicket/ready")->assertOk();
        $this->actingAs($employee, 'web');
        $this->postJson("/api/v1/staff/orders/$order/serve", ['item_ids' => [$line]])->assertOk();
        $this->postJson("/api/v1/staff/orders/$order/bill-out")->assertStatus(409);
        $this->user('bar');
        $barTicket = DB::table('preparation_tickets')->where('station', 'bar')->value('id');
        $this->postJson("/api/v1/stations/bar/tickets/$barTicket/start")->assertStatus(409);
        $this->postJson("/api/v1/stations/bar/tickets/$barTicket/ready")->assertOk();
        $this->actingAs($employee, 'web');
        $drinkLine = DB::table('order_items')->where('batch_id', $second)->value('id');
        $this->postJson("/api/v1/staff/orders/$order/serve", ['item_ids' => [$drinkLine]])->assertOk();
        $this->postJson("/api/v1/staff/orders/$order/bill-out")->assertCreated();
        $this->withHeader('Idempotency-Key', 'staff-add-test-222')
            ->postJson("/api/v1/staff/orders/$order/batches", $addition)->assertStatus(409);
        $this->assertDatabaseHas('bills', ['status' => 'pending', 'subtotal' => '240.00']);
    }

    public function test_station_lines_advance_independently_and_partial_serving_preserves_the_queue(): void
    {
        $this->user('admin');
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);
        $table = DB::table('dining_tables')->insertGetId(['name' => 'T1', 'zone_id' => $zone, 'capacity' => 4, 'availability_status' => 'available']);
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
        $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $response->getCookie('customer_access')->getValue());
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->assertCreated()->json('data.id');
        foreach (['Meal', 'Soup'] as $name) {
            $this->postJson('/api/v1/admin/menu/items', ['category_id' => $category, 'name' => $name,
                'price' => '100.00', 'destination' => 'kitchen'])->assertCreated();
        }
        $items = $this->getJson('/api/v1/customer/menu')->assertOk()->json('data.items');
        $payload = ['items' => array_map(fn ($item) => ['menu_item_id' => $item['id'], 'quantity' => 1,
            'revision' => $item['revision'], 'modifier_option_ids' => []], $items)];
        $batch = $this->withHeader('Idempotency-Key', 'independent-item-test')->postJson('/api/v1/customer/orders', $payload)
            ->assertCreated()->json('data.batch_id');
        $employee = $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        $ticket = DB::table('preparation_tickets')->value('id');
        $lines = DB::table('preparation_ticket_items')->orderBy('id')->get();
        $first = $lines[0];
        $second = $lines[1];
        $order = DB::table('orders')->value('id');
        $kitchen = $this->user('kitchen');
        DB::table('role_user')->insert(['user_id' => $kitchen->id, 'role_id' => DB::table('roles')->where('name', 'server')->value('id')]);
        $path = "/api/v1/stations/kitchen/tickets/$ticket/items/{$first->id}";
        $this->postJson("$path/ready")->assertForbidden()->assertJsonPath('code', 'attendance_required');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("$path/start")->assertStatus(409);
        $this->postJson("$path/ready")->assertOk();
        $this->postJson("$path/ready")->assertStatus(409);
        $this->postJson("/api/v1/stations/kitchen/tickets/$ticket/items/999999/start")->assertNotFound();
        $this->postJson("/api/v1/stations/bar/tickets/$ticket/items/{$first->id}/start")->assertForbidden();
        $this->assertDatabaseHas('preparation_tickets', ['id' => $ticket, 'state' => 'preparing']);
        $this->assertDatabaseHas('preparation_ticket_items', ['id' => $second->id, 'state' => 'preparing']);
        $this->actingAs($employee, 'web')->getJson('/api/v1/staff/orders')->assertOk()
            ->assertJsonPath('data.0.status', 'in_progress')
            ->assertJsonPath('data.0.items.0.status', 'ready')
            ->assertJsonPath('data.0.items.1.status', 'preparing');
        $this->postJson("/api/v1/staff/orders/$order/serve", ['item_ids' => [$second->order_item_id]])->assertStatus(409);
        $this->postJson("/api/v1/staff/orders/$order/serve", ['item_ids' => [$first->order_item_id]])->assertOk();
        $this->assertDatabaseHas('order_items', ['id' => $first->order_item_id, 'status' => 'served']);
        $this->assertDatabaseHas('order_items', ['id' => $second->order_item_id, 'status' => 'preparing']);
        $this->assertDatabaseHas('preparation_tickets', ['id' => $ticket, 'state' => 'preparing']);
        $this->actingAs($kitchen, 'web');
        $this->getJson('/api/v1/stations/kitchen/tickets')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.items.0.state', 'served')->assertJsonPath('data.0.items.1.state', 'preparing');
        $secondPath = "/api/v1/stations/kitchen/tickets/$ticket/items/{$second->id}";
        $this->postJson("$secondPath/start")->assertStatus(409);
        $this->postJson("$secondPath/ready")->assertOk();
        $this->assertDatabaseHas('preparation_tickets', ['id' => $ticket, 'state' => 'ready']);
        $this->actingAs($employee, 'web')->postJson("/api/v1/staff/orders/$order/serve", ['item_ids' => [$second->order_item_id]])->assertOk();
        $this->assertDatabaseHas('preparation_tickets', ['id' => $ticket, 'state' => 'served']);
        $this->assertDatabaseHas('orders', ['id' => $order, 'status' => 'served']);
        $this->assertDatabaseCount('print_dispatches', 1);
    }
}
