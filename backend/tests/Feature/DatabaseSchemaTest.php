<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_cannot_use_another_tables_customer_session(): void
    {
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);
        $firstTable = DB::table('dining_tables')->insertGetId([
            'zone_id' => $zone, 'name' => '1', 'capacity' => 2, 'availability_status' => 'available',
        ]);
        $secondTable = DB::table('dining_tables')->insertGetId([
            'zone_id' => $zone, 'name' => '2', 'capacity' => 2, 'availability_status' => 'available',
        ]);
        $qr = DB::table('table_qr_codes')->insertGetId([
            'dining_table_id' => $firstTable, 'token_hash' => str_repeat('a', 64), 'generated_at' => now(),
        ]);
        $session = DB::table('customer_table_sessions')->insertGetId([
            'dining_table_id' => $firstTable, 'table_qr_code_id' => $qr,
            'credential_hash' => str_repeat('b', 64), 'expires_at' => now()->addHour(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('orders')->insert([
            'order_number' => '1', 'dining_table_id' => $secondTable,
            'customer_table_session_id' => $session, 'status' => 'new',
            'currency' => 'PHP', 'subtotal' => 0, 'total' => 0,
        ]);
    }

    public function test_a_ticket_cannot_have_two_print_dispatches(): void
    {
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);
        $table = DB::table('dining_tables')->insertGetId([
            'zone_id' => $zone, 'name' => '1', 'capacity' => 2, 'availability_status' => 'available',
        ]);
        $order = DB::table('orders')->insertGetId([
            'order_number' => '1', 'dining_table_id' => $table, 'status' => 'new',
            'currency' => 'PHP', 'subtotal' => 0, 'total' => 0,
        ]);
        $ticket = DB::table('preparation_tickets')->insertGetId([
            'ticket_number' => '1', 'order_id' => $order, 'station' => 'kitchen', 'state' => 'new',
        ]);
        $dispatch = [
            'ticket_id' => $ticket, 'station' => 'kitchen', 'payload_snapshot' => '{}',
            'state' => 'queued', 'queued_at' => now(),
        ];
        DB::table('print_dispatches')->insert($dispatch);

        $this->expectException(QueryException::class);
        DB::table('print_dispatches')->insert($dispatch);
    }

    public function test_ticket_item_must_belong_to_the_tickets_order(): void
    {
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Indoor']);
        $table = DB::table('dining_tables')->insertGetId([
            'zone_id' => $zone, 'name' => '1', 'capacity' => 2, 'availability_status' => 'available',
        ]);
        $order = [
            'dining_table_id' => $table, 'status' => 'new',
            'currency' => 'PHP', 'subtotal' => 0, 'total' => 0,
        ];
        $firstOrder = DB::table('orders')->insertGetId($order + ['order_number' => '1']);
        $secondOrder = DB::table('orders')->insertGetId($order + ['order_number' => '2']);
        $item = DB::table('order_items')->insertGetId([
            'order_id' => $secondOrder, 'name' => 'Item', 'unit_price' => 0,
            'destination' => 'kitchen', 'quantity' => 1, 'line_total' => 0, 'status' => 'new',
        ]);
        $ticket = DB::table('preparation_tickets')->insertGetId([
            'ticket_number' => '1', 'order_id' => $firstOrder, 'station' => 'kitchen', 'state' => 'new',
        ]);

        $this->expectException(QueryException::class);
        DB::table('preparation_ticket_items')->insert([
            'ticket_id' => $ticket, 'order_item_id' => $item, 'order_id' => $firstOrder,
            'quantity' => 1, 'item_snapshot' => '{}', 'modifier_snapshots' => '[]', 'state' => 'new',
        ]);
    }

    public function test_mysql_rejects_a_dispatch_without_an_owner(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL-specific CHECK constraints require MySQL.');
        }

        $this->expectException(QueryException::class);
        DB::table('print_dispatches')->insert([
            'station' => 'kitchen', 'payload_snapshot' => '{}',
            'state' => 'queued', 'queued_at' => now(),
        ]);
    }

    public function test_mysql_rejects_an_availability_rule_without_an_owner(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL-specific CHECK constraints require MySQL.');
        }

        $this->expectException(QueryException::class);
        DB::table('menu_availability_rules')->insert([
            'weekday' => 1, 'start_time' => '14:00:00', 'end_time' => '18:00:00',
            'outside_window_display' => 'hidden',
        ]);
    }
}
