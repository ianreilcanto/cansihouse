<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ZonePercentageChargeTest extends TestCase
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
        $zone = DB::table('table_zones')->insertGetId(['name' => 'AC Room', 'percentage_charge' => 5]);
        $table = DB::table('dining_tables')->insertGetId(['name' => 'T1', 'zone_id' => $zone, 'capacity' => 4, 'availability_status' => 'available']);
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
        $customer = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $customer->getCookie('customer_access')->getValue());
        $dining = DB::table('dining_sessions')->where('dining_table_id', $table)->value('id');
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->assertCreated()->json('data.id');
        $meal = $this->postJson('/api/v1/admin/menu/items', ['category_id' => $category, 'name' => 'Meal',
            'price' => '1000.00', 'destination' => 'kitchen'])->assertCreated()->json('data.id');
        $menu = $this->getJson('/api/v1/customer/menu')->assertOk()->json('data.items');
        $items = array_map(fn ($item) => ['menu_item_id' => $item['id'], 'revision' => $item['revision'],
            'quantity' => 1, 'modifier_option_ids' => []], $menu);
        return [$table, $dining, $zone, ['items' => $items]];
    }

    public function test_zone_with_zero_percentage_adds_no_charge(): void
    {
        $this->user('admin');
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Free Zone', 'percentage_charge' => 0]);
        $table = DB::table('dining_tables')->insertGetId(['name' => 'T2', 'zone_id' => $zone, 'capacity' => 4, 'availability_status' => 'available']);
        
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
        $customer = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $customer->getCookie('customer_access')->getValue());
        
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/menu/items', ['category_id' => $category, 'name' => 'Meal',
            'price' => '1000.00', 'destination' => 'kitchen'])->assertCreated();
        
        $menu = $this->getJson('/api/v1/customer/menu')->assertOk()->json('data.items');
        $items = array_map(fn ($item) => ['menu_item_id' => $item['id'], 'revision' => $item['revision'],
            'quantity' => 1, 'modifier_option_ids' => []], $menu);
        
        $batch = $this->withHeader('Idempotency-Key', 'test-zero-pct')->postJson('/api/v1/customer/orders', ['items' => $items])
            ->assertCreated()->json('data.batch_id');
        
        $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        
        $orderId = DB::table('order_batches')->where('id', $batch)->value('order_id');
        
        // Properly transition: order items and ticket items through the full workflow
        DB::table('order_items')->where('order_id', $orderId)->update(['status' => 'ready']);
        DB::table('preparation_ticket_items')->whereIn('order_item_id',
            DB::table('order_items')->where('order_id', $orderId)->pluck('id'))
            ->update(['state' => 'ready']);
        
        // Now mark as served
        DB::table('order_items')->where('order_id', $orderId)->update(['status' => 'served']);
        DB::table('preparation_ticket_items')->whereIn('order_item_id',
            DB::table('order_items')->where('order_id', $orderId)->pluck('id'))
            ->update(['state' => 'served']);
        
        // Order status to served
        DB::table('orders')->where('id', $orderId)->update(['status' => 'served']);
        
        // Go straight to bill-out
        $response = $this->postJson("/api/v1/staff/orders/$orderId/bill-out");
        if ($response->status() !== 201) {
            dump('Bill-out response:', $response->json());
        }
        $response->assertCreated();
        $billId = $response->json('data.bill_id');
        
        $bill = DB::table('bills')->where('id', $billId)->first();
        $this->assertEquals('1000.00', $bill->subtotal);
        $this->assertEquals('0.00', $bill->zone_charge);
        $this->assertEquals('0.0000', $bill->zone_percentage_rate);
        $this->assertEquals('1000.00', $bill->total);
    }

    public function test_zone_with_5_percent_adds_correct_charge(): void
    {
        [$table, $dining, $zone, $payload] = $this->fixture();
        
        $batch = $this->withHeader('Idempotency-Key', 'test-5pct')->postJson('/api/v1/customer/orders', $payload)
            ->assertCreated()->json('data.batch_id');
        
        $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        
        $orderId = DB::table('order_batches')->where('id', $batch)->value('order_id');
        
        // Properly transition: order items and ticket items through the full workflow
        DB::table('order_items')->where('order_id', $orderId)->update(['status' => 'ready']);
        DB::table('preparation_ticket_items')->whereIn('order_item_id',
            DB::table('order_items')->where('order_id', $orderId)->pluck('id'))
            ->update(['state' => 'ready']);
        
        // Now mark as served
        DB::table('order_items')->where('order_id', $orderId)->update(['status' => 'served']);
        DB::table('preparation_ticket_items')->whereIn('order_item_id',
            DB::table('order_items')->where('order_id', $orderId)->pluck('id'))
            ->update(['state' => 'served']);
        
        // Order status to served
        DB::table('orders')->where('id', $orderId)->update(['status' => 'served']);
        
        // Go to bill-out
        $response = $this->postJson("/api/v1/staff/orders/$orderId/bill-out")->assertCreated();
        $billId = $response->json('data.bill_id');
        
        $bill = DB::table('bills')->where('id', $billId)->first();
        $this->assertEquals('1000.00', $bill->subtotal);
        $this->assertEquals('50.00', $bill->zone_charge);
        $this->assertEquals('5.0000', $bill->zone_percentage_rate);
        $this->assertEquals('1050.00', $bill->total);
    }

    public function test_admin_can_edit_zone_percentage(): void
    {
        $this->user('admin');
        
        $zoneId = DB::table('table_zones')->insertGetId(['name' => 'Test Zone', 'percentage_charge' => 0]);
        
        $response = $this->patchJson("/api/v1/admin/table-zones/$zoneId", [
            'percentage_charge' => '7.5',
        ])->assertOk();
        
        $response->assertJsonPath('data.percentage_charge', 7.5);
        
        $zone = DB::table('table_zones')->where('id', $zoneId)->first();
        $this->assertEquals('7.5000', $zone->percentage_charge);
    }

    public function test_zone_percentage_validation(): void
    {
        $this->user('admin');
        
        $zoneId = DB::table('table_zones')->insertGetId(['name' => 'Test Zone', 'percentage_charge' => 0]);
        
        $this->patchJson("/api/v1/admin/table-zones/$zoneId", [
            'percentage_charge' => '-1',
        ])->assertUnprocessable();
        
        $this->patchJson("/api/v1/admin/table-zones/$zoneId", [
            'percentage_charge' => '101',
        ])->assertUnprocessable();
    }

    public function test_zone_charge_snapshot_persists_rate(): void
    {
        [$table, $dining, $zone, $payload] = $this->fixture();
        
        $batch = $this->withHeader('Idempotency-Key', 'test-snapshot')->postJson('/api/v1/customer/orders', $payload)
            ->assertCreated()->json('data.batch_id');
        
        $this->user('server');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        
        $orderId = DB::table('order_batches')->where('id', $batch)->value('order_id');
        
        // Properly transition: order items and ticket items through the full workflow
        DB::table('order_items')->where('order_id', $orderId)->update(['status' => 'ready']);
        DB::table('preparation_ticket_items')->whereIn('order_item_id',
            DB::table('order_items')->where('order_id', $orderId)->pluck('id'))
            ->update(['state' => 'ready']);
        
        // Now mark as served
        DB::table('order_items')->where('order_id', $orderId)->update(['status' => 'served']);
        DB::table('preparation_ticket_items')->whereIn('order_item_id',
            DB::table('order_items')->where('order_id', $orderId)->pluck('id'))
            ->update(['state' => 'served']);
        
        // Order status to served
        DB::table('orders')->where('id', $orderId)->update(['status' => 'served']);
        
        // Go to bill-out
        $response = $this->postJson("/api/v1/staff/orders/$orderId/bill-out")->assertCreated();
        $billId = $response->json('data.bill_id');
        $originalBill = DB::table('bills')->where('id', $billId)->first();
        
        $this->assertEquals('50.00', $originalBill->zone_charge);
        $this->assertEquals('5.0000', $originalBill->zone_percentage_rate);
        $this->assertSame('AC Room', $originalBill->zone_name);
        
        $this->user('admin');
        
        $this->patchJson("/api/v1/admin/table-zones/$zone", ['name' => 'Renamed zone', 'percentage_charge' => '10'])->assertOk();
        
        $bill = DB::table('bills')->where('id', $billId)->first();
        
        $this->assertEquals('50.00', $bill->zone_charge);
        $this->assertEquals('5.0000', $bill->zone_percentage_rate);
        $this->assertSame('AC Room', $bill->zone_name);

        $this->user('cashier');
        $response = $this->getJson('/api/v1/cashier/bills')->assertOk()
            ->assertJsonPath('data.0.zone_name', 'AC Room')
            ->assertJsonPath('data.0.orders.0.current_zone_name', 'Renamed zone');
        $this->assertEquals('50.00', $response->json('data.0.zone_charge'));
        $this->assertEquals('5.0000', $response->json('data.0.zone_percentage_rate'));

        DB::table('bills')->where('id', $billId)->update(['zone_name' => null]);
        $this->getJson('/api/v1/cashier/bills')->assertOk()
            ->assertJsonPath('data.0.zone_name', null)
            ->assertJsonPath('data.0.orders.0.current_zone_name', 'Renamed zone');
    }
}
