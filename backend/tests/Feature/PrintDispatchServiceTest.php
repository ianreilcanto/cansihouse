<?php

namespace Tests\Feature;

use App\Contracts\PrinterTransport;
use App\Services\PrintDispatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PrintDispatchServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_queued_ticket_is_submitted_once_to_the_configured_com_port(): void
    {
        $dispatch = $this->dispatch();
        $transport = Mockery::mock(PrinterTransport::class);
        $transport->shouldReceive('write')->once()->with('COM4', Mockery::on(
            fn (string $document) => str_contains($document, 'KITCHEN TICKET') && str_contains($document, 'Meal'),
        ));
        $this->app->instance(PrinterTransport::class, $transport);

        $this->app->make(PrintDispatchService::class)->printDispatch($dispatch);

        $this->assertDatabaseHas('print_dispatches', ['id' => $dispatch, 'state' => 'submitted']);
        $this->assertDatabaseHas('print_dispatch_events', ['dispatch_id' => $dispatch, 'event' => 'submitted']);
    }

    public function test_a_failed_submission_is_not_automatically_retried(): void
    {
        $dispatch = $this->dispatch();
        $transport = Mockery::mock(PrinterTransport::class);
        $transport->shouldReceive('write')->once()->with('COM4', Mockery::type('string'))
            ->andThrow(new RuntimeException('Printer unavailable.'));
        $this->app->instance(PrinterTransport::class, $transport);
        $service = $this->app->make(PrintDispatchService::class);

        $service->printDispatch($dispatch);
        $service->printDispatch($dispatch);

        $this->assertDatabaseHas('print_dispatches', ['id' => $dispatch, 'state' => 'failed']);
        $this->assertDatabaseHas('print_dispatch_events', ['dispatch_id' => $dispatch, 'event' => 'failed']);
    }

    public function test_ble_gatt_dispatch_is_left_for_the_browser_and_claimed_once(): void
    {
        $dispatch = $this->dispatch();
        $printerId = DB::table('print_dispatches')->where('id', $dispatch)->value('printer_id');
        DB::table('printers')->where('id', $printerId)->update([
            'configuration' => json_encode([
                'name' => 'BLE printer',
                'bluetooth_mode' => 'ble_gatt',
                'bluetooth_device_id' => 'approved-device-id',
                'bluetooth_device_name' => 'XP-58IIH',
                'gatt_service_uuid' => '0000ffe0-0000-1000-8000-00805f9b34fb',
                'gatt_characteristic_uuid' => '0000ffe1-0000-1000-8000-00805f9b34fb',
                'protocol' => 'esc_pos',
                'paper_width' => 58,
            ], JSON_THROW_ON_ERROR),
        ]);
        $service = $this->app->make(PrintDispatchService::class);

        $service->printDispatch($dispatch);
        $this->assertDatabaseHas('print_dispatches', ['id' => $dispatch, 'state' => 'queued']);
        $this->assertTrue($service->claimBrowserDispatch($dispatch));
        $this->assertFalse($service->claimBrowserDispatch($dispatch));
        $this->assertDatabaseHas('print_dispatches', ['id' => $dispatch, 'state' => 'submitted']);
    }

    private function dispatch(): int
    {
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);
        $table = DB::table('dining_tables')->insertGetId([
            'zone_id' => $zone, 'name' => 'T1', 'capacity' => 2, 'availability_status' => 'available',
        ]);
        $order = DB::table('orders')->insertGetId([
            'order_number' => 'ORD-1', 'dining_table_id' => $table, 'status' => 'in_progress',
            'currency' => 'PHP', 'subtotal' => '100.00', 'total' => '100.00',
        ]);
        $ticket = DB::table('preparation_tickets')->insertGetId([
            'ticket_number' => 'TKT-1', 'order_id' => $order, 'station' => 'kitchen', 'state' => 'preparing',
        ]);
        $printer = DB::table('printers')->insertGetId([
            'station' => 'kitchen',
            'connection_type' => 'bluetooth',
            'configuration' => json_encode([
                'name' => 'Printer001',
                'bluetooth_mac' => 'DC:0D:30:20:40:6A',
                'com_port' => 'COM4',
                'protocol' => 'esc_pos',
                'paper_width' => 58,
            ], JSON_THROW_ON_ERROR),
            'is_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('print_dispatches')->insertGetId([
            'ticket_id' => $ticket,
            'printer_id' => $printer,
            'station' => 'kitchen',
            'payload_snapshot' => json_encode([
                'ticket_number' => 'TKT-1',
                'order_number' => 'ORD-1',
                'table' => 'T1',
                'station' => 'kitchen',
                'items' => [['name' => 'Meal', 'quantity' => 1]],
            ], JSON_THROW_ON_ERROR),
            'state' => 'queued',
            'queued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
