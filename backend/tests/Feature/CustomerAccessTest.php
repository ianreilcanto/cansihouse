<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OrderLifecycle;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CustomerAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->withCredentials();
        $this->seed();
    }

    private function signIn(string $role): User
    {
        $user = User::factory()->create();
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('name', $role)->value('id')]);
        $this->actingAs($user, 'web');

        return $user;
    }

    private function table(): int
    {
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);

        return DB::table('dining_tables')->insertGetId([
            'name' => 'T1', 'zone_id' => $zone, 'capacity' => 4, 'availability_status' => 'available',
        ]);
    }

    public function test_only_configured_lan_origin_can_use_customer_sessions(): void
    {
        config(['sanctum.stateful' => ['localhost:5173', '192.168.254.101:5173']]);
        $this->withHeader('Origin', 'http://192.168.254.101:5173')
            ->getJson('/api/v1/customer/table-session')->assertUnauthorized();
        $this->withHeader('Origin', 'http://192.168.254.102:5173')
            ->getJson('/api/v1/customer/table-session')->assertForbidden()
            ->assertJsonPath('message', 'A first-party session is required.');
    }

    public function test_scan_opens_table_and_allows_ordering_without_access_approval(): void
    {
        config(['ordering.enabled' => false]);
        $this->signIn('admin');
        $table = $this->table();
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
        $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated()
            ->assertJsonPath('data.table.name', 'T1');
        $credential = $response->getCookie('customer_access')->getValue();
        $this->withCookie('customer_access', $credential);
        $this->assertDatabaseHas('dining_sessions', ['dining_table_id' => $table, 'opened_by' => null, 'opened_from_qr' => true]);
        $this->getJson('/api/v1/customer/menu')->assertOk();
        $this->getJson('/api/v1/customer/order')->assertStatus(503);
        $this->postJson('/api/v1/customer/orders', [])->assertStatus(503)->assertJsonPath('code', 'ordering_unavailable');
        $this->assertDatabaseCount('orders', 0);
        $this->postJson("/api/v1/staff/customer-access/tables/$table/end")->assertOk();
        $this->getJson('/api/v1/customer/menu')->assertUnauthorized();
        $this->getJson('/api/v1/customer/table-session')->assertUnauthorized();
        $second = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $second->getCookie('customer_access')->getValue());
        $this->getJson('/api/v1/customer/menu')->assertOk();
        $this->assertDatabaseCount('dining_sessions', 2);
    }

    public function test_session_reset_requires_permission_and_attendance_and_revoked_qr_stops_access(): void
    {
        $this->signIn('admin');
        $table = $this->table();
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->json('data.token');
        $this->postJson("/api/v1/staff/customer-access/tables/$table/open")->assertCreated();
        $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $response->getCookie('customer_access')->getValue());
        $this->signIn('kitchen');
        $this->postJson("/api/v1/staff/customer-access/tables/$table/end")->assertForbidden();
        $this->signIn('server');
        $this->postJson("/api/v1/staff/customer-access/tables/$table/end")
            ->assertForbidden()->assertJsonPath('code', 'attendance_required');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->getJson('/api/v1/customer/menu')->assertOk();
        $this->signIn('admin');
        $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated();
        $this->getJson('/api/v1/customer/menu')->assertUnauthorized();
        $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertNotFound();
    }

    public function test_admin_with_server_role_can_manage_sessions_without_attendance(): void
    {
        $admin = $this->signIn('admin');
        DB::table('role_user')->insert([
            'user_id' => $admin->id,
            'role_id' => DB::table('roles')->where('name', 'server')->value('id'),
        ]);
        $table = $this->table();
        $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated();
        $this->postJson("/api/v1/staff/customer-access/tables/$table/open")->assertCreated();
        $this->postJson("/api/v1/staff/customer-access/tables/$table/end")->assertOk();
        $this->assertDatabaseCount('attendance_sessions', 0);
    }

    public function test_customer_menu_respects_availability_and_returns_safe_modifier_options(): void
    {
        $this->signIn('admin');
        $table = $this->table();
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->json('data.token');
        $this->postJson("/api/v1/staff/customer-access/tables/$table/open")->assertCreated();
        $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $response->getCookie('customer_access')->getValue());
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->json('data.id');
        $group = $this->postJson('/api/v1/admin/menu/modifier-groups', [
            'name' => 'Side', 'min_selections' => 1, 'max_selections' => 1,
            'options' => [['name' => 'Rice', 'price_adjustment' => '10.00']],
        ])->json('data.id');
        $this->putJson("/api/v1/admin/menu/categories/$category/modifier-groups", ['group_ids' => [$group]])->assertOk();
        $this->postJson('/api/v1/admin/menu/items', [
            'category_id' => $category, 'name' => 'Meal', 'price' => '100.00', 'destination' => 'grilling',
        ])->assertCreated();
        $this->getJson('/api/v1/customer/menu')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.modifier_groups.0.options.0.name', 'Rice')
            ->assertJsonMissingPath('data.items.0.destination');
        $this->patchJson("/api/v1/admin/menu/modifier-groups/$group", ['options' => []])->assertOk();
        $this->getJson('/api/v1/customer/menu')->assertJsonPath('data.items.0.availability', 'unavailable');
        $empty = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Empty', 'slug' => 'empty'])->json('data.id');
        $this->getJson('/api/v1/customer/menu')->assertJsonCount(1, 'data.categories');
        DB::table('restaurant_settings')->update(['show_empty_categories' => true]);
        $this->getJson('/api/v1/customer/menu')->assertJsonCount(2, 'data.categories');
        $this->patchJson("/api/v1/admin/menu/categories/$empty", ['is_visible' => false])->assertOk();
        $this->getJson('/api/v1/customer/menu')->assertJsonCount(1, 'data.categories');
    }

    public function test_unavailable_tables_and_unfinished_orders_cannot_start_a_new_session(): void
    {
        $this->signIn('admin');
        $table = $this->table();
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
        DB::table('dining_tables')->where('id', $table)->update(['availability_status' => 'occupied']);
        $this->postJson("/api/v1/staff/customer-access/tables/$table/open")->assertStatus(409);
        $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertStatus(409);
        DB::table('dining_tables')->where('id', $table)->update(['availability_status' => 'available']);
        DB::table('orders')->insert([
            'order_number' => 'pending-1', 'dining_table_id' => $table, 'status' => 'new',
            'currency' => 'PHP', 'subtotal' => 0, 'total' => 0,
        ]);
        $this->postJson("/api/v1/staff/customer-access/tables/$table/open")->assertStatus(409);
        $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertStatus(409);
        $this->assertDatabaseCount('dining_sessions', 0);
    }

    public function test_two_qr_customers_submit_batches_to_one_order_before_waiter_verification(): void
    {
        config(['ordering.enabled' => true]);
        $this->signIn('admin');
        $table = $this->table();
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/menu/items', [
            'category_id' => $category, 'name' => 'Meal', 'price' => '100.00', 'destination' => 'kitchen',
        ])->assertCreated();
        foreach (['customer-one', 'customer-two'] as $key) {
            $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
            $this->withCookie('customer_access', $response->getCookie('customer_access')->getValue());
            $item = $this->getJson('/api/v1/customer/menu')->assertOk()->json('data.items.0');
            $this->withHeader('Idempotency-Key', $key)->postJson('/api/v1/customer/orders', [
                'items' => [['menu_item_id' => $item['id'], 'quantity' => 1,
                    'revision' => $item['revision'], 'modifier_option_ids' => []]],
            ])->assertCreated()->assertJsonPath('data.status', 'awaiting_verification');
        }
        $this->assertDatabaseCount('dining_sessions', 1);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_batches', 2);
        $this->assertDatabaseCount('preparation_tickets', 0);
    }

    public function test_inactive_table_with_an_open_session_can_still_be_closed(): void
    {
        $this->signIn('admin');
        $table = $this->table();
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->json('data.token');
        $this->postJson("/api/v1/staff/customer-access/tables/$table/open")->assertCreated();
        $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $response->getCookie('customer_access')->getValue());
        DB::table('dining_tables')->where('id', $table)->update(['is_active' => false]);
        $this->getJson('/api/v1/staff/customer-access/tables')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/customer/menu')->assertUnauthorized();
        $this->postJson("/api/v1/staff/customer-access/tables/$table/end")->assertOk();
    }

    public function test_paid_dining_session_cannot_be_accessed_or_joined_until_staff_reset_it(): void
    {
        $this->signIn('admin');
        $table = $this->table();
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->json('data.token');
        $this->postJson("/api/v1/staff/customer-access/tables/$table/open")->assertCreated();
        $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $response->getCookie('customer_access')->getValue());
        DB::table('dining_sessions')->update(['paid_at' => now()]);
        $this->getJson('/api/v1/customer/table-session')->assertUnauthorized();
        $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertStatus(409);
        $this->assertDatabaseCount('customer_table_sessions', 1);
        $this->postJson("/api/v1/staff/customer-access/tables/$table/end")->assertOk();
        $this->postJson("/api/v1/staff/customer-access/tables/$table/open")->assertCreated();
        $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
    }

    public function test_customer_access_remains_available_before_ordering_migration(): void
    {
        Schema::table('dining_sessions', fn (Blueprint $table) => $table->dropColumn('paid_at'));
        $this->signIn('admin');
        $table = $this->table();
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->json('data.token');
        $this->postJson("/api/v1/staff/customer-access/tables/$table/open")->assertCreated();
        $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $this->withCookie('customer_access', $response->getCookie('customer_access')->getValue());
        $this->getJson('/api/v1/staff/customer-access/tables')->assertOk();
        $this->getJson('/api/v1/customer/menu')->assertOk();
    }

    public function test_shared_order_is_visible_to_qr_sessions_only_for_their_current_table(): void
    {
        config(['ordering.enabled' => true]);
        $this->signIn('admin');
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);
        $tables = [];
        foreach (['T1', 'T2'] as $name) {
            $table = DB::table('dining_tables')->insertGetId(['name' => $name, 'zone_id' => $zone, 'capacity' => 4, 'availability_status' => 'available']);
            $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->assertCreated()->json('data.token');
            $this->postJson("/api/v1/staff/customer-access/tables/$table/open")->assertCreated();
            $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
            $tables[] = ['id' => $table, 'qr' => $qr, 'cookie' => $response->getCookie('customer_access')->getValue()];
        }
        $this->withCookie('customer_access', $tables[0]['cookie']);
        $this->getJson('/api/v1/customer/order')->assertOk()->assertJsonPath('data', null);
        $dining = DB::table('dining_sessions')->where('dining_table_id', $tables[0]['id'])->value('id');
        $order = DB::table('orders')->insertGetId(['order_number' => 'private-order', 'dining_table_id' => $tables[0]['id'],
            'dining_session_id' => $dining, 'status' => 'new', 'currency' => 'PHP', 'subtotal' => '10.00', 'total' => '10.00']);
        DB::table('order_items')->insert(['order_id' => $order, 'name' => 'Private item', 'quantity' => 1,
            'unit_price' => '10.00', 'line_total' => '10.00', 'destination' => 'kitchen', 'status' => 'awaiting_verification']);
        $this->getJson('/api/v1/customer/order')->assertOk()->assertJsonPath('data.order_number', 'private-order');
        $joining = $this->postJson('/api/v1/customer/table-sessions', ['token' => $tables[0]['qr']])->assertCreated();
        $this->withCookie('customer_access', $joining->getCookie('customer_access')->getValue());
        $this->getJson('/api/v1/customer/order')->assertOk()->assertJsonPath('data.order_number', 'private-order');
        $this->assertSame(1, DB::table('dining_sessions')->where('dining_table_id', $tables[0]['id'])->count());
        $this->withCookie('customer_access', $tables[1]['cookie']);
        $this->getJson('/api/v1/customer/order')->assertOk()->assertJsonPath('data', null)->assertDontSee('private-order');
    }

    public function test_gated_order_lifecycle_and_cash_settlement(): void
    {
        config(['ordering.enabled' => true]);
        $this->signIn('admin');
        $table = $this->table();
        $qr = $this->postJson("/api/v1/admin/tables/$table/qr-codes")->json('data.token');
        $response = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $customerCredential = $response->getCookie('customer_access')->getValue();
        $this->withCookie('customer_access', $customerCredential);
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->json('data.id');
        $this->postJson('/api/v1/admin/menu/items', [
            'category_id' => $category, 'name' => 'Meal', 'price' => '100.00', 'destination' => 'kitchen',
        ])->assertCreated();
        $item = $this->getJson('/api/v1/customer/menu')->json('data.items.0');
        $payload = ['items' => [['menu_item_id' => $item['id'], 'quantity' => 1,
            'revision' => $item['revision'], 'modifier_option_ids' => []]]];
        $this->withHeader('Idempotency-Key', 'customer-test-1');
        $stale = $payload;
        $stale['items'][0]['revision'] = str_repeat('0', 64);
        $this->postJson('/api/v1/customer/orders', $stale)->assertStatus(409);
        $batch = $this->postJson('/api/v1/customer/orders', $payload)->assertCreated()->json('data.batch_id');
        $this->postJson('/api/v1/customer/orders', $payload)->assertCreated()->assertJsonPath('data.batch_id', $batch);
        $this->getJson('/api/v1/customer/order')->assertOk()->assertJsonPath('data.items.0.name', 'Meal')
            ->assertJsonPath('data.items.0.status', 'awaiting_verification')->assertJsonMissingPath('data.id');
        $order = DB::table('orders')->value('id');
        $employee = $this->signIn('server');
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertForbidden();
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/staff/batches/$batch/verify")->assertOk();
        $ticket = DB::table('preparation_tickets')->value('id');
        $this->postJson("/api/v1/stations/kitchen/tickets/$ticket/start")->assertForbidden();
        $this->signIn('kitchen');
        $this->postJson("/api/v1/stations/kitchen/tickets/$ticket/start")->assertStatus(409);
        $this->postJson("/api/v1/stations/kitchen/tickets/$ticket/ready")->assertOk();
        $this->actingAs($employee, 'web');
        $line = DB::table('order_items')->value('id');
        $this->postJson("/api/v1/staff/orders/$order/serve", ['item_ids' => [$line]])->assertOk();
        $bill = $this->postJson("/api/v1/staff/orders/$order/bill-out")->assertCreated()->json('data.bill_id');
        $this->postJson("/api/v1/cashier/bills/$bill/cash", ['amount_tendered' => '100.00'])->assertForbidden();
        $cashier = $this->signIn('cashier');
        $this->getJson('/api/v1/cashier/transactions')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/cashier/bills/$bill/discount-requests", ['type' => 'percentage', 'value' => '12.50', 'reason' => 'Approved promotion'])->assertForbidden();
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $discount = $this->postJson("/api/v1/cashier/bills/$bill/discount-requests", ['type' => 'percentage', 'value' => '12.50', 'reason' => 'Approved promotion'])->assertCreated()->json('data.id');
        $this->signIn('manager');
        $this->postJson("/api/v1/manager/discount-requests/$discount/decision", ['decision' => 'approve'])->assertForbidden();
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/manager/discount-requests/$discount/decision", ['decision' => 'approve'])->assertOk();
        $this->assertSame(87.5, (float) DB::table('bills')->where('id', $bill)->value('total'));
        $this->actingAs($cashier, 'web')->withHeader('Idempotency-Key', 'cash-payment-1');
        $version = DB::table('bills')->where('id', $bill)->value('version');
        $dining = DB::table('orders')->where('id', $order)->value('dining_session_id');
        DB::table('dining_tables')->where('id', $table)->update(['availability_status' => 'occupied']);
        $this->postJson("/api/v1/cashier/bills/$bill/gcash", [])->assertNotFound();
        $this->postJson("/api/v1/cashier/bills/$bill/cash", ['amount_tendered' => '100.00', 'version' => $version - 1])->assertStatus(409);
        $this->postJson("/api/v1/cashier/bills/$bill/cash", ['amount_tendered' => '80.00', 'version' => $version])->assertStatus(422);
        $this->assertDatabaseHas('dining_sessions', ['id' => $dining, 'paid_at' => null, 'ended_at' => null]);
        $this->assertDatabaseHas('dining_tables', ['id' => $table, 'availability_status' => 'occupied']);
        $result = $this->postJson("/api/v1/cashier/bills/$bill/cash", ['amount_tendered' => '100.00', 'version' => $version])->assertCreated()->assertJsonPath('data.change', '12.50')->json();
        $this->assertDatabaseHas('dining_sessions', ['id' => $dining, 'ended_by' => $cashier->id]);
        $this->assertNotNull(DB::table('dining_sessions')->where('id', $dining)->value('paid_at'));
        $this->assertNotNull(DB::table('dining_sessions')->where('id', $dining)->value('ended_at'));
        $this->assertDatabaseHas('dining_tables', ['id' => $table, 'availability_status' => 'available']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dining_session.ended', 'target_id' => (string) $dining, 'actor_id' => $cashier->id]);
        $this->postJson("/api/v1/cashier/bills/$bill/cash", ['amount_tendered' => '100.00', 'version' => $version])->assertCreated()->assertExactJson($result);
        $this->postJson("/api/v1/cashier/bills/$bill/cash", ['amount_tendered' => '101.00', 'version' => $version])->assertStatus(409);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('receipts', 1);
        $this->assertDatabaseCount('print_dispatches', 2);
        $this->getJson("/api/v1/cashier/bills/$bill/payment-status")->assertOk()
            ->assertJsonPath('data.bill.status', 'completed')->assertJsonPath('data.receipt_number', $result['data']['receipt_number']);
        $payment = $result['data']['payment_id'];
        $this->getJson('/api/v1/cashier/transactions')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.receipt_number', $result['data']['receipt_number']);
        $this->getJson("/api/v1/cashier/transactions/$payment")->assertOk()
            ->assertJsonPath('data.receipt.items.0.name', 'Meal')->assertJsonPath('data.print_state', 'failed')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($employee, 'web')->getJson('/api/v1/cashier/transactions')->assertForbidden();
        $this->getJson("/api/v1/cashier/transactions/$payment")->assertForbidden();
        $this->getJson('/api/v1/customer/table-session')->assertUnauthorized();
        $this->getJson('/api/v1/customer/order')->assertUnauthorized();
        $this->getJson('/api/v1/staff-ordering/tables')->assertOk()
            ->assertJsonPath('data.0.table_id', $table)->assertJsonPath('data.0.session_id', null);
        $next = $this->postJson('/api/v1/customer/table-sessions', ['token' => $qr])->assertCreated();
        $nextDining = DB::table('dining_sessions')->where('dining_table_id', $table)->whereNull('ended_at')->value('id');
        $this->assertNotEquals($dining, $nextDining);
        $this->withCookie('customer_access', $customerCredential)->getJson('/api/v1/customer/order')->assertUnauthorized();
        $this->withCookie('customer_access', $next->getCookie('customer_access')->getValue())
            ->getJson('/api/v1/customer/order')->assertOk()->assertJsonPath('data', null);
        $this->withHeader('Idempotency-Key', 'next-party-order')->postJson('/api/v1/customer/orders', $payload)
            ->assertCreated();
        $this->getJson('/api/v1/customer/order')->assertOk()->assertJsonPath('data.items.0.name', 'Meal');
        $this->actingAs($cashier, 'web')->withHeader('Idempotency-Key', 'cash-payment-1')
            ->postJson("/api/v1/cashier/bills/$bill/cash", ['amount_tendered' => '100.00', 'version' => $version])
            ->assertCreated()->assertExactJson($result);
        $this->assertDatabaseHas('dining_sessions', ['id' => $nextDining, 'ended_at' => null, 'paid_at' => null]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'dining_session.ended')->where('target_id', (string) $dining)->count());
    }

    public function test_completed_transactions_use_stable_pages_and_exclude_unpaid_bills(): void
    {
        config(['ordering.enabled' => true]);
        $cashier = $this->signIn('cashier');
        $method = DB::table('payment_methods')->where('code', 'cash')->value('id');
        for ($i = 1; $i <= 22; $i++) {
            $bill = DB::table('bills')->insertGetId(['bill_number' => "bill-$i", 'status' => 'completed',
                'currency' => 'PHP', 'subtotal' => '10.00', 'total' => '10.00']);
            DB::table('payments')->insert(['bill_id' => $bill, 'payment_method_id' => $method, 'cashier_id' => $cashier->id,
                'status' => 'completed', 'amount' => '10.00', 'amount_tendered' => '20.00', 'change' => '10.00', 'paid_at' => now()]);
            if ($i !== 1) {
                DB::table('receipts')->insert(['bill_id' => $bill, 'receipt_number' => "receipt-$i",
                    'content_snapshot' => json_encode(['items' => []], JSON_THROW_ON_ERROR), 'issued_at' => now()]);
            }
        }
        $pendingBill = DB::table('bills')->insertGetId(['bill_number' => 'unpaid', 'status' => 'pending',
            'currency' => 'PHP', 'subtotal' => '10.00', 'total' => '10.00']);
        $pendingPayment = DB::table('payments')->insertGetId(['bill_id' => $pendingBill, 'payment_method_id' => $method,
            'cashier_id' => $cashier->id, 'status' => 'pending', 'amount' => '10.00']);
        $first = $this->getJson('/api/v1/cashier/transactions')->assertOk()->assertJsonCount(20, 'data')
            ->assertJsonPath('data.0.bill_number', 'bill-22')->json();
        $this->assertNotNull($first['next_before_id']);
        $newBill = DB::table('bills')->insertGetId(['bill_number' => 'newer', 'status' => 'completed',
            'currency' => 'PHP', 'subtotal' => '10.00', 'total' => '10.00']);
        DB::table('payments')->insert(['bill_id' => $newBill, 'payment_method_id' => $method, 'cashier_id' => $cashier->id,
            'status' => 'completed', 'amount' => '10.00', 'paid_at' => now()]);
        $secondPage = $this->getJson('/api/v1/cashier/transactions?before_id='.$first['next_before_id'])->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.bill_number', 'bill-2')->assertJsonPath('next_before_id', null);
        $this->getJson('/api/v1/cashier/transactions/'.$secondPage->json('data.1.id'))->assertOk()
            ->assertJsonPath('data.receipt', null)->assertJsonPath('data.receipt_number', null);
        $this->getJson('/api/v1/cashier/transactions?before_id=0')->assertUnprocessable();
        $this->getJson("/api/v1/cashier/transactions/$pendingPayment")->assertNotFound();
    }

    public function test_completed_transaction_filters_use_restaurant_dates_and_all_pages(): void
    {
        config(['ordering.enabled' => true]);
        $cashier = $this->signIn('cashier');
        $cashier->update(['name' => 'Maria Cashier']);
        $other = User::factory()->create(['name' => 'Alex Cashier']);
        $method = DB::table('payment_methods')->where('code', 'cash')->value('id');
        $add = function (string $number, string $paidAt, User $actor, ?string $receipt = null) use ($method) {
            $bill = DB::table('bills')->insertGetId(['bill_number' => $number, 'status' => 'completed',
                'currency' => 'PHP', 'subtotal' => '10.00', 'total' => '10.00']);
            DB::table('payments')->insert(['bill_id' => $bill, 'payment_method_id' => $method,
                'cashier_id' => $actor->id, 'status' => 'completed', 'amount' => '10.00', 'paid_at' => $paidAt]);
            if ($receipt !== null) {
                DB::table('receipts')->insert(['bill_id' => $bill, 'receipt_number' => $receipt,
                    'content_snapshot' => '{}', 'issued_at' => $paidAt]);
            }
        };
        $add('BEFORE', '2026-12-04 15:59:59', $cashier);
        for ($i = 1; $i <= 22; $i++) {
            $add("TARGET-$i", '2026-12-04 16:00:00', $cashier, "RECEIPT-$i");
        }
        $add('OTHER-CASHIER', '2026-12-05 15:59:59', $other, 'SPECIAL-RECEIPT');
        $add('AFTER', '2026-12-05 16:00:00', $cashier);

        $path = '/api/v1/cashier/transactions?from=2026-12-05&to=2026-12-05&search=TARGET&cashier=Maria';
        $first = $this->getJson($path)->assertOk()->assertJsonCount(20, 'data')
            ->assertJsonPath('data.0.bill_number', 'TARGET-22')->json();
        $this->getJson($path.'&before_id='.$first['next_before_id'])->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.1.bill_number', 'TARGET-1')
            ->assertJsonPath('next_before_id', null);
        $this->getJson('/api/v1/cashier/transactions?from=2026-12-05&to=2026-12-05')->assertOk()
            ->assertJsonPath('data.0.bill_number', 'OTHER-CASHIER');
        foreach (['BEFORE', 'AFTER'] as $number) {
            $this->getJson("/api/v1/cashier/transactions?from=2026-12-05&to=2026-12-05&search=$number")
                ->assertOk()->assertJsonCount(0, 'data');
        }
        $this->getJson('/api/v1/cashier/transactions?search=SPECIAL-RECEIPT&cashier=Alex')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.bill_number', 'OTHER-CASHIER');
        $this->getJson('/api/v1/cashier/transactions?search=SPECIAL-RECEIPT&cashier=Maria')->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/cashier/transactions?from=2026-12-05')->assertUnprocessable();
        $this->getJson('/api/v1/cashier/transactions?from=2026-12-06&to=2026-12-05')->assertUnprocessable();
        $this->getJson('/api/v1/cashier/transactions?from=invalid&to=2026-12-05')->assertUnprocessable();
    }

    public function test_payment_cancels_pending_discount_and_prevents_late_approval(): void
    {
        config(['ordering.enabled' => true]);
        $cashier = $this->signIn('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $table = $this->table();
        DB::table('dining_tables')->where('id', $table)->update(['is_active' => false, 'availability_status' => 'reserved']);
        $dining = DB::table('dining_sessions')->insertGetId(['dining_table_id' => $table, 'opened_by' => $cashier->id, 'opened_at' => now()]);
        $order = DB::table('orders')->insertGetId(['order_number' => 'order-1', 'dining_table_id' => $table,
            'dining_session_id' => $dining, 'status' => 'bill_out', 'currency' => 'PHP', 'subtotal' => '20.00', 'total' => '20.00']);
        DB::table('order_items')->insert(['order_id' => $order, 'name' => 'Meal', 'unit_price' => '20.00',
            'destination' => 'kitchen', 'quantity' => 1, 'line_total' => '20.00', 'status' => 'served']);
        $bill = DB::table('bills')->insertGetId(['bill_number' => 'bill-1', 'status' => 'pending', 'currency' => 'PHP', 'subtotal' => '20.00', 'total' => '20.00']);
        DB::table('bill_orders')->insert(['bill_id' => $bill, 'order_id' => $order]);
        $discount = $this->postJson("/api/v1/cashier/bills/$bill/discount-requests", ['type' => 'fixed', 'value' => '5.00', 'reason' => 'Promotion'])->assertCreated()->json('data.id');
        $this->withHeader('Idempotency-Key', 'payment-pending-1')
            ->postJson("/api/v1/cashier/bills/$bill/cash", ['amount_tendered' => '20.00', 'version' => 1])->assertCreated();
        $this->assertDatabaseHas('discount_requests', ['id' => $discount, 'status' => 'cancelled_on_payment']);
        $this->assertDatabaseHas('dining_tables', ['id' => $table, 'is_active' => false, 'availability_status' => 'reserved']);
        $this->assertNotNull(DB::table('dining_sessions')->where('id', $dining)->value('ended_at'));
        $this->signIn('manager');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->postJson("/api/v1/manager/discount-requests/$discount/decision", ['decision' => 'approve'])->assertStatus(409);
        $this->assertSame(20.0, (float) DB::table('bills')->where('id', $bill)->value('total'));
    }

    public function test_failed_payment_transaction_does_not_reset_the_table(): void
    {
        config(['ordering.enabled' => true]);
        $cashier = $this->signIn('cashier');
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $table = $this->table();
        DB::table('dining_tables')->where('id', $table)->update(['availability_status' => 'occupied']);
        $dining = DB::table('dining_sessions')->insertGetId(['dining_table_id' => $table, 'opened_by' => $cashier->id, 'opened_at' => now()]);
        $order = DB::table('orders')->insertGetId(['order_number' => 'order-1', 'dining_table_id' => $table,
            'dining_session_id' => $dining, 'status' => 'bill_out', 'currency' => 'PHP', 'subtotal' => '20.00', 'total' => '20.00']);
        DB::table('order_items')->insert(['order_id' => $order, 'name' => 'Meal', 'unit_price' => '20.00',
            'destination' => 'kitchen', 'quantity' => 1, 'line_total' => '20.00', 'status' => 'served']);
        $bill = DB::table('bills')->insertGetId(['bill_number' => 'bill-1', 'status' => 'pending', 'currency' => 'PHP', 'subtotal' => '20.00', 'total' => '20.00']);
        DB::table('bill_orders')->insert(['bill_id' => $bill, 'order_id' => $order]);
        $this->mock(OrderLifecycle::class, function ($mock) {
            $mock->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Print dispatch failed.'));
        });

        $this->withHeader('Idempotency-Key', 'payment-rollback-1')
            ->postJson("/api/v1/cashier/bills/$bill/cash", ['amount_tendered' => '20.00', 'version' => 1])->assertStatus(500);
        $this->assertDatabaseHas('dining_sessions', ['id' => $dining, 'paid_at' => null, 'ended_at' => null]);
        $this->assertDatabaseHas('dining_tables', ['id' => $table, 'availability_status' => 'occupied']);
        $this->assertDatabaseHas('orders', ['id' => $order, 'status' => 'bill_out']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('receipts', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'dining_session.ended', 'target_id' => (string) $dining]);
    }
}
