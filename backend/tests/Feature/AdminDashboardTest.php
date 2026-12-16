<?php

namespace Tests\Feature;

use App\Contracts\PrinterTransport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173')->withCredentials();
        $this->seed();
    }

    private function user(string $role, string $name = 'Staff'): User
    {
        $user = User::factory()->create(['name' => $name]);
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('name', $role)->value('id')]);

        return $user;
    }

    public function test_admin_and_manager_can_access_dashboard_but_other_roles_cannot(): void
    {
        $paths = ['/api/v1/admin/attendance/sessions', '/api/v1/admin/reports/sales',
            '/api/v1/admin/reports/orders', '/api/v1/admin/audit-logs', '/api/v1/admin/printers'];
        foreach (['admin', 'manager', 'cashier'] as $role) {
            $this->actingAs($this->user($role), 'web');
            foreach ($paths as $path) {
                $response = $this->getJson($path);
                $role === 'cashier' ? $response->assertForbidden() : $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
            }
            if ($role === 'cashier') {
                $this->putJson('/api/v1/admin/printers/kitchen', ['name' => 'Printer', 'connection_type' => 'network', 'is_enabled' => true])->assertForbidden();
            }
        }
    }

    public function test_sales_and_orders_use_restaurant_local_dates_and_only_completed_payments_count_as_sales(): void
    {
        $admin = $this->user('admin');
        $cashier = $this->user('cashier');
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);
        $table = DB::table('dining_tables')->insertGetId(['name' => 'T1', 'zone_id' => $zone, 'capacity' => 4, 'availability_status' => 'available']);
        foreach ([['ORD-1', 'new', '2026-03-10 16:00:00'], ['ORD-2', 'completed', '2026-03-11 15:59:59'],
            ['ORD-3', 'served', '2026-03-11 16:00:00']] as [$number, $status, $at]) {
            DB::table('orders')->insert(['order_number' => $number, 'dining_table_id' => $table, 'status' => $status,
                'currency' => 'PHP', 'subtotal' => '10.00', 'total' => '10.00', 'created_at' => $at]);
        }
        $method = DB::table('payment_methods')->where('code', 'cash')->value('id');
        foreach ([['A', 'completed', 'completed', '110.25', '2026-03-10 16:00:00'],
            ['B', 'completed', 'completed', '70.00', '2026-03-11 16:00:00'],
            ['C', 'pending', 'pending', '99.00', '2026-03-11 12:00:00']] as [$number, $billStatus, $paymentStatus, $amount, $at]) {
            $bill = DB::table('bills')->insertGetId(['bill_number' => $number, 'status' => $billStatus,
                'currency' => 'PHP', 'subtotal' => $amount, 'total' => $amount]);
            DB::table('payments')->insert(['bill_id' => $bill, 'payment_method_id' => $method, 'cashier_id' => $cashier->id,
                'status' => $paymentStatus, 'amount' => $amount, 'paid_at' => $at]);
        }
        $this->actingAs($admin, 'web');
        $this->getJson('/api/v1/admin/reports/sales?from=2026-03-11&to=2026-03-11')
            ->assertOk()->assertJsonPath('range.timezone', 'Asia/Manila')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('totals.0.total', '110.25')->assertJsonPath('data.0.bill_number', 'A');
        $this->getJson('/api/v1/admin/reports/orders?from=2026-03-11&to=2026-03-11')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonCount(2, 'counts');
        $this->getJson('/api/v1/admin/reports/orders?from=2026-03-11&to=2026-03-11&status=completed')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.order_number', 'ORD-2');
        $this->getJson('/api/v1/admin/reports/sales?from=2026-03-12&to=2026-03-11')->assertUnprocessable();
        $this->getJson('/api/v1/admin/reports/sales?from=2026-03-11')->assertUnprocessable();
    }

    public function test_attendance_filter_and_corrections_are_visible_without_inventing_effective_duration(): void
    {
        $admin = $this->user('admin');
        $employee = $this->user('server', 'Alice');
        foreach ([false, true] as $corrected) {
            $session = DB::table('attendance_sessions')->insertGetId(['user_id' => $employee->id, 'work_date' => '2026-03-11', 'state' => 'completed']);
            DB::table('attendance_events')->insert([
                ['session_id' => $session, 'user_id' => $employee->id, 'recorded_by' => $employee->id, 'event_type' => 'time_in', 'recorded_at' => '2026-03-11 00:00:00'],
                ['session_id' => $session, 'user_id' => $employee->id, 'recorded_by' => $employee->id, 'event_type' => 'time_out', 'recorded_at' => '2026-03-11 08:00:00'],
            ]);
            if ($corrected) {
                DB::table('attendance_corrections')->insert(['session_id' => $session, 'actor_id' => $admin->id,
                    'original_values' => '{}', 'corrected_values' => '{}', 'reason' => 'Test', 'occurred_at' => now()]);
            }
        }
        $this->actingAs($admin, 'web')->getJson('/api/v1/admin/attendance/sessions?from=2026-03-11&to=2026-03-11&employee=Alice&status=completed')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.needs_attention', true)
            ->assertJsonPath('data.0.duration_seconds', null)->assertJsonPath('data.1.duration_seconds', 28800);
        $this->getJson('/api/v1/admin/attendance/sessions?from=2026-03-11&to=2026-03-11&employee=Nobody')
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_printer_configuration_is_audited_without_exposing_or_overwriting_secrets(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin, 'web');
        $body = ['name' => 'Kitchen printer', 'connection_type' => 'network', 'is_enabled' => true];
        $this->putJson('/api/v1/admin/printers/kitchen', $body)->assertOk()->assertJsonPath('data.name', 'Kitchen printer');
        $this->putJson('/api/v1/admin/printers/invalid', $body)->assertNotFound();
        $this->putJson('/api/v1/admin/printers/bar', $body + ['encrypted_secret' => 'bad'])->assertUnprocessable();
        DB::table('printers')->where('station', 'kitchen')->update([
            'encrypted_secret' => 'sensitive-marker', 'configuration' => json_encode(['name' => 'Kitchen printer', 'credential' => 'secret-marker']),
        ]);
        $body['name'] = 'Main kitchen';
        $body['is_enabled'] = false;
        $this->putJson('/api/v1/admin/printers/kitchen', $body)->assertOk()->assertJsonMissingPath('data.encrypted_secret')
            ->assertJsonMissingPath('data.configuration');
        $this->getJson('/api/v1/admin/printers')->assertOk()->assertDontSee('secret-marker')->assertJsonPath('data.0.name', 'Main kitchen');
        $printer = DB::table('printers')->where('station', 'kitchen')->first();
        $this->assertSame('sensitive-marker', $printer->encrypted_secret);
        $this->assertSame('secret-marker', json_decode($printer->configuration, true)['credential']);
        $this->assertDatabaseCount('audit_logs', 2);
        $this->assertStringNotContainsString('secret-marker', DB::table('audit_logs')->orderByDesc('id')->value('after'));
    }

    public function test_bluetooth_printer_connection_details_are_configurable(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin, 'web');

        $this->putJson('/api/v1/admin/printers/kitchen', [
            'name' => 'Printer001',
            'connection_type' => 'bluetooth',
            'is_enabled' => true,
            'bluetooth_mac' => 'DC:0D:30:20:40:6A',
            'com_port' => 'COM4',
            'protocol' => 'esc_pos',
            'paper_width' => 58,
        ])
            ->assertOk()
            ->assertJsonPath('data.bluetooth_mac', 'DC:0D:30:20:40:6A')
            ->assertJsonPath('data.com_port', 'COM4')
            ->assertJsonPath('data.protocol', 'esc_pos')
            ->assertJsonPath('data.paper_width', 58);
    }

    public function test_ble_gatt_printer_details_are_configurable_for_android_testing(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin, 'web');

        $this->putJson('/api/v1/admin/printers/cashier', [
            'name' => 'BLE receipt printer',
            'connection_type' => 'bluetooth',
            'bluetooth_mode' => 'ble_gatt',
            'is_enabled' => true,
            'bluetooth_device_id' => 'approved-device-id',
            'bluetooth_device_name' => 'XP-58IIH',
            'gatt_service_uuid' => '0000ffe0-0000-1000-8000-00805f9b34fb',
            'gatt_characteristic_uuid' => '0000ffe1-0000-1000-8000-00805f9b34fb',
            'protocol' => 'esc_pos',
            'paper_width' => 58,
        ])
            ->assertOk()
            ->assertJsonPath('data.bluetooth_mode', 'ble_gatt')
            ->assertJsonPath('data.bluetooth_device_id', 'approved-device-id')
            ->assertJsonPath('data.gatt_service_uuid', '0000ffe0-0000-1000-8000-00805f9b34fb')
            ->assertJsonPath('data.gatt_characteristic_uuid', '0000ffe1-0000-1000-8000-00805f9b34fb');

        $this->postJson('/api/v1/admin/printers/cashier/test')
            ->assertOk()
            ->assertJsonPath('data.diagnostic_status', 'ready_for_android')
            ->assertJsonStructure(['data' => ['document_base64', 'printer' => ['bluetooth_device_id']]]);

        $this->postJson('/api/v1/admin/printers/cashier/test-result', ['status' => 'submitted'])
            ->assertOk()
            ->assertJsonPath('data.diagnostic_status', 'submitted');
    }

    public function test_authorized_admin_can_submit_a_diagnostic_test_print(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin, 'web');
        $this->putJson('/api/v1/admin/printers/cashier', [
            'name' => 'Printer001',
            'connection_type' => 'bluetooth',
            'is_enabled' => true,
            'bluetooth_mac' => 'DC:0D:30:20:40:6A',
            'com_port' => 'COM4',
            'protocol' => 'esc_pos',
            'paper_width' => 58,
        ])->assertOk();

        $transport = Mockery::mock(PrinterTransport::class);
        $transport->shouldReceive('write')->once()->with('COM4', Mockery::on(
            fn (string $document) => str_contains($document, 'PRINTER TEST')
                && str_contains($document, 'Printer001')
                && str_contains($document, 'Not an order or receipt'),
        ));
        $this->app->instance(PrinterTransport::class, $transport);

        $this->postJson('/api/v1/admin/printers/cashier/test')
            ->assertOk()
            ->assertJsonPath('data.diagnostic_status', 'submitted')
            ->assertJsonPath('data.com_port', 'COM4');
        $this->assertDatabaseHas('printers', ['station' => 'cashier', 'diagnostic_status' => 'submitted']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'printer.tested', 'target_type' => 'printer']);
    }

    public function test_audit_log_exposes_allowlisted_changes_only_and_supports_filters(): void
    {
        $admin = $this->user('admin');
        DB::table('audit_logs')->insert(['actor_id' => $admin->id, 'action' => 'item.updated', 'target_type' => 'menu_item',
            'target_id' => '12', 'before' => '{"price":"10.00","secret":"sensitive-marker"}', 'created_at' => '2026-03-11 00:00:00']);
        $this->actingAs($admin, 'web')->getJson('/api/v1/admin/audit-logs?from=2026-03-11&to=2026-03-11&action=item.updated')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.actor', 'Staff')->assertDontSee('sensitive-marker')
            ->assertJsonPath('data.0.before.price', '10.00')->assertJsonMissingPath('data.0.before.secret');
        $this->getJson('/api/v1/admin/audit-logs?from=2026-03-11&to=2026-03-11&target_type=printer')
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_reports_paginate_without_truncating_the_sales_totals(): void
    {
        $admin = $this->user('admin');
        $cashier = $this->user('cashier');
        $method = DB::table('payment_methods')->where('code', 'cash')->value('id');
        for ($i = 1; $i <= 26; $i++) {
            $bill = DB::table('bills')->insertGetId(['bill_number' => "B-$i", 'status' => 'completed',
                'currency' => 'PHP', 'subtotal' => '1.25', 'total' => '1.25']);
            DB::table('payments')->insert(['bill_id' => $bill, 'payment_method_id' => $method, 'cashier_id' => $cashier->id,
                'status' => 'completed', 'amount' => '1.25', 'paid_at' => '2026-03-11 00:00:00']);
        }
        $this->actingAs($admin, 'web')->getJson('/api/v1/admin/reports/sales?from=2026-03-11&to=2026-03-11')
            ->assertOk()->assertJsonPath('meta.total', 26)->assertJsonCount(25, 'data')
            ->assertJsonPath('totals.0.total', '32.50');
        $this->getJson('/api/v1/admin/reports/sales?from=2026-03-11&to=2026-03-11&page=2')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('totals.0.total', '32.50');
    }

    public function test_revoked_dashboard_permission_is_enforced_and_not_restored_by_seeding(): void
    {
        $manager = $this->user('manager');
        $role = DB::table('roles')->where('name', 'manager')->value('id');
        $permission = DB::table('permissions')->where('name', 'audit.view')->value('id');
        DB::table('permission_role')->where('role_id', $role)->where('permission_id', $permission)->delete();
        $this->seed();
        $this->actingAs($manager, 'web')->getJson('/api/v1/admin/audit-logs')->assertForbidden();
        $this->getJson('/api/v1/admin/reports/sales')->assertOk();
    }
}
