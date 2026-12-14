<?php

namespace Tests\Unit;

use App\Services\EscPosDocumentFormatter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class EscPosDocumentFormatterTest extends TestCase
{
    public function test_ticket_formats_its_station_and_ticket_item_details(): void
    {
        $output = (new EscPosDocumentFormatter)->formatTicket([
            'ticket_number' => 'TKT-123',
            'order_number' => 'ORD-456',
            'table' => 'Table 4',
            'station' => 'kitchen',
            'items' => [
                ['name' => 'Chicken Ala King', 'quantity' => 2, 'notes' => 'No onions',
                    'modifiers' => [['group_name' => 'Rice', 'option_name' => 'Garlic', 'unit_price_adjustment' => '10.00']]],
            ],
        ]);

        $this->assertStringContainsString('KITCHEN TICKET', $output);
        $this->assertStringContainsString('TKT-123', $output);
        $this->assertStringContainsString('2 x Chicken Ala King', $output);
        $this->assertStringContainsString('Rice: Garlic (+10.00)', $output);
        $this->assertStringContainsString('No onions', $output);
        $this->assertStringNotContainsString("\x1dV", $output);
    }

    public function test_long_text_is_wrapped_and_control_bytes_are_not_passed_through(): void
    {
        $output = (new EscPosDocumentFormatter)->formatTicket([
            'station' => 'bar',
            'ticket_number' => 'TKT-7',
            'order_number' => 'ORD-8',
            'table' => 'Table 2',
            'items' => [['name' => 'A very long beverage name for wrapping', 'quantity' => 1, 'notes' => "No ice\x1bE\x01"]],
        ]);

        $this->assertStringContainsString("1 x A very long beverage name\nfor wrapping", $output);
        $this->assertStringNotContainsString("ice\x1bE\x01", $output);
    }

    public function test_receipt_includes_paid_receipt_data_and_transliterates_unsupported_text(): void
    {
        $output = (new EscPosDocumentFormatter)->formatReceipt([
            'receipt_number' => 'RCT-000042',
            'restaurant' => ['name' => 'Cansi ₱ House 3', 'address' => 'Iloilo City'],
            'bill_number' => 'BILL-1',
            'order_number' => 'ORD-2',
            'table' => 'Outdoor 1',
            'cashier' => 'Alex',
            'paid_at' => '2026-12-05T09:00:00+00:00',
            'currency' => 'PHP',
            'items' => [(object) ['name' => 'Pasta', 'quantity' => 1, 'line_total' => '209.00',
                'modifiers' => [(object) ['group_name' => 'Choice', 'option_name' => 'Garlic rice', 'unit_price_adjustment' => '15.00']]]],
            'subtotal' => '209.00',
            'discount' => '0.00',
            'total' => '209.00',
            'method' => 'Cash',
            'amount_tendered' => '500.00',
            'change' => '291.00',
        ]);

        $this->assertStringContainsString('RCT-000042', $output);
        $this->assertStringContainsString('Cansi PHP House 3', $output);
        $this->assertStringContainsString('1 x Pasta', $output);
        $this->assertStringContainsString('Choice: Garlic rice (+15.00)', $output);
        $this->assertStringContainsString('PHP', $output);
        $this->assertStringContainsString('500.00', $output);
        $this->assertStringContainsString('291.00', $output);
        $this->assertStringNotContainsString('₱', $output);
    }

    public function test_diagnostic_is_explicitly_not_a_receipt_or_order(): void
    {
        $output = (new EscPosDocumentFormatter)->formatDiagnostic('cashier', 'Receipt printer');

        $this->assertStringContainsString('PRINTER TEST', $output);
        $this->assertStringContainsString('Not an order or receipt.', $output);
        $this->assertStringNotContainsString('RCT-', $output);
    }

    public function test_invalid_ticket_station_is_rejected(): void
    {
        $formatter = new EscPosDocumentFormatter;
        $this->expectException(InvalidArgumentException::class);
        $formatter->formatTicket(['station' => 'cashier']);
    }

    public function test_receipt_requires_its_immutable_identifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EscPosDocumentFormatter)->formatReceipt([]);
    }
}
