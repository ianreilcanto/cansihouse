<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StaffPrinterControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173')->withCredentials();
        $this->seed();
    }

    public function test_waiter_can_save_multiple_printers_and_test_one(): void
    {
        $this->actingAs($this->user('server'), 'web');
        $first = $this->printerPayload('Waiter printer 1', 'device-1');
        $second = $this->printerPayload('Waiter printer 2', 'device-2');

        $firstId = $this->postJson('/api/v1/staff/printer-configs', $first)
            ->assertCreated()->assertJsonPath('data.name', 'Waiter printer 1')->json('data.id');
        $this->postJson('/api/v1/staff/printer-configs', $second)->assertCreated();
        $this->getJson('/api/v1/staff/printer-configs?context=waiter')
            ->assertOk()->assertJsonCount(2, 'data');

        $this->postJson("/api/v1/staff/printer-configs/$firstId/test")
            ->assertOk()->assertJsonStructure(['data' => ['document_base64', 'printer']]);
        $this->postJson("/api/v1/staff/printer-configs/$firstId/test-result", ['status' => 'submitted'])
            ->assertOk()->assertJsonPath('data.diagnostic_status', 'submitted');
        $this->assertDatabaseHas('staff_printer_configs', [
            'id' => $firstId,
            'role_context' => 'waiter',
            'diagnostic_status' => 'submitted',
        ]);
    }

    public function test_cashier_can_manage_cashier_printers_but_not_waiter_printers(): void
    {
        $this->actingAs($this->user('cashier'), 'web');
        $this->postJson('/api/v1/staff/printer-configs', $this->printerPayload('Cashier printer', 'cashier-device', 'waiter'))
            ->assertForbidden();

        $id = $this->postJson('/api/v1/staff/printer-configs', $this->printerPayload('Cashier printer', 'cashier-device', 'cashier'))
            ->assertCreated()->json('data.id');
        $this->putJson("/api/v1/staff/printer-configs/$id", [
            'name' => 'Updated cashier printer',
            'device_id' => 'cashier-device',
            'device_name' => 'Cashier BLE',
            'service_uuid' => '0000ffe0-0000-1000-8000-00805f9b34fb',
            'characteristic_uuid' => '0000ffe1-0000-1000-8000-00805f9b34fb',
            'is_enabled' => false,
        ])->assertOk()->assertJsonPath('data.name', 'Updated cashier printer')
            ->assertJsonPath('data.is_enabled', false);
        $this->deleteJson("/api/v1/staff/printer-configs/$id")->assertOk();
        $this->assertDatabaseMissing('staff_printer_configs', ['id' => $id]);
    }

    public function test_staff_cannot_read_another_users_printer_configuration(): void
    {
        $first = $this->user('server');
        $this->actingAs($first, 'web');
        $id = $this->postJson('/api/v1/staff/printer-configs', $this->printerPayload('Private printer', 'private-device'))
            ->assertCreated()->json('data.id');

        $this->actingAs($this->user('server'), 'web');
        $this->getJson('/api/v1/staff/printer-configs?context=waiter')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/staff/printer-configs/$id/test")->assertNotFound();
    }

    public function test_preparation_station_can_save_and_test_its_printer(): void
    {
        $this->actingAs($this->user('kitchen'), 'web');
        $id = $this->postJson('/api/v1/staff/printer-configs', $this->printerPayload('Kitchen printer', 'kitchen-device', 'kitchen'))
            ->assertCreated()->json('data.id');
        $this->getJson('/api/v1/staff/printer-configs?context=kitchen')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/staff/printer-configs/$id/test")
            ->assertOk()->assertJsonStructure(['data' => ['document_base64', 'printer']]);
    }

    private function printerPayload(string $name, string $deviceId, string $context = 'waiter'): array
    {
        return [
            'context' => $context,
            'name' => $name,
            'device_id' => $deviceId,
            'device_name' => 'XP-58IIH',
            'service_uuid' => '0000ffe0-0000-1000-8000-00805f9b34fb',
            'characteristic_uuid' => '0000ffe1-0000-1000-8000-00805f9b34fb',
            'is_enabled' => true,
        ];
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('name', $role)->value('id'),
        ]);

        return $user;
    }
}
