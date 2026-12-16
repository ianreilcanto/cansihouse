<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;
use Traversable;

class EscPosDocumentFormatter
{
    private const WIDTH = 32;

    private const STATIONS = ['kitchen', 'bar', 'grilling', 'cashier', 'waiter'];

    public function formatTicket(array $snapshot): string
    {
        $station = $this->text($snapshot['station'] ?? '');
        if (! in_array(strtolower($station), ['kitchen', 'bar', 'grilling'], true)) {
            throw new InvalidArgumentException('A preparation ticket must target a valid station.');
        }
        $this->requireFields($snapshot, ['ticket_number', 'order_number', 'table']);
        $items = $this->value($snapshot['items'] ?? []);
        if ($items === []) {
            throw new InvalidArgumentException('A preparation ticket must contain at least one item.');
        }

        $lines = $this->header(strtoupper($station).' TICKET');
        $lines[] = $this->text('Ticket: '.($snapshot['ticket_number'] ?? ''));
        $lines[] = $this->text('Order: '.($snapshot['order_number'] ?? ''));
        $lines[] = $this->text('Table: '.($snapshot['table'] ?? ''));
        $lines[] = str_repeat('-', self::WIDTH);
        $this->appendItems($lines, $items, false);
        if (! empty($snapshot['notes'])) {
            $lines[] = str_repeat('-', self::WIDTH);
            $this->appendWrapped($lines, 'Order notes: '.$snapshot['notes']);
        }

        return $this->document($lines);
    }

    public function formatReceipt(array $snapshot): string
    {
        $this->requireFields($snapshot, ['receipt_number', 'bill_number', 'order_number', 'table', 'cashier', 'paid_at',
            'currency', 'subtotal', 'total', 'method']);

        $restaurant = $this->value($snapshot['restaurant'] ?? []);
        $this->requireFields($restaurant, ['name']);
        $items = $this->value($snapshot['items'] ?? []);
        if ($items === []) {
            throw new InvalidArgumentException('A customer receipt must contain at least one item.');
        }

        $lines = $this->header($restaurant['name']);
        foreach (['address', 'contact_details'] as $field) {
            if (! empty($restaurant[$field])) {
                $this->appendWrapped($lines, $restaurant[$field]);
            }
        }
        $lines[] = str_repeat('-', self::WIDTH);
        $lines[] = $this->text('Receipt: '.$snapshot['receipt_number']);
        $lines[] = $this->text('Bill: '.($snapshot['bill_number'] ?? ''));
        $lines[] = $this->text('Order: '.($snapshot['order_number'] ?? ''));
        $lines[] = $this->text('Table: '.($snapshot['table'] ?? ''));
        $lines[] = $this->text('Cashier: '.($snapshot['cashier'] ?? ''));
        $lines[] = $this->text('Paid: '.($snapshot['paid_at'] ?? ''));
        $lines[] = str_repeat('-', self::WIDTH);
        $this->appendItems($lines, $items, true);
        $lines[] = str_repeat('-', self::WIDTH);

        foreach (['subtotal' => 'Subtotal', 'discount' => 'Discount', 'service_charge' => 'Service charge', 'tax' => 'Tax', 'total' => 'TOTAL'] as $field => $label) {
            if (array_key_exists($field, $snapshot) && $snapshot[$field] !== null) {
                $lines[] = $this->amountLine($label, $snapshot[$field], $snapshot['currency'] ?? '');
            }
        }
        foreach (['method' => 'Payment', 'amount_tendered' => 'Tendered', 'change' => 'Change', 'reference' => 'Reference'] as $field => $label) {
            if (! empty($snapshot[$field])) {
                $lines[] = $this->text($label.': '.$snapshot[$field]);
            }
        }

        return $this->document($lines);
    }

    public function formatDiagnostic(string $station, string $printerName): string
    {
        if (! in_array($station, self::STATIONS, true)) {
            throw new InvalidArgumentException('A diagnostic print requires a valid station.');
        }

        return $this->document(array_merge(
            $this->header('*** PRINTER TEST ***'),
            [$this->text('Not an order or receipt.'), $this->text('Station: '.$station),
                $this->text('Printer: '.$printerName), $this->text('Time: '.now()->toIso8601String())],
        ));
    }

    private function header(string $title): array
    {
        return ["\x1ba\x01", "\x1bE\x01", ...$this->wrap($title), "\x1bE\x00", "\x1ba\x00"];
    }

    private function appendItems(array &$lines, mixed $items, bool $includeAmounts): void
    {
        foreach ($this->value($items) as $item) {
            $item = $this->value($item);
            $name = trim((string) ($item['name'] ?? 'Item'));
            $quantity = (int) ($item['quantity'] ?? 1);
            $this->appendWrapped($lines, $quantity.' x '.$name);
            if ($includeAmounts && isset($item['line_total'])) {
                $lines[] = $this->amountLine('', $item['line_total'], '');
            }
            foreach ($this->value($item['modifiers'] ?? []) as $modifier) {
                $modifier = $this->value($modifier);
                $label = trim(($modifier['group_name'] ?? '').': '.($modifier['option_name'] ?? ''), ': ');
                if (isset($modifier['unit_price_adjustment']) && (float) $modifier['unit_price_adjustment'] !== 0.0) {
                    $label .= ' ('.($modifier['unit_price_adjustment'] > 0 ? '+' : '').$modifier['unit_price_adjustment'].')';
                }
                if ($label !== '') {
                    $this->appendWrapped($lines, '  + '.$label);
                }
            }
            if (! empty($item['notes'])) {
                $this->appendWrapped($lines, '  Note: '.$item['notes']);
            }
        }
    }

    private function amountLine(string $label, mixed $amount, string $currency): string
    {
        $left = trim($label.' '.$currency);
        $right = (string) $amount;
        $space = max(1, self::WIDTH - strlen($left) - strlen($right));

        return $this->text($left.str_repeat(' ', $space).$right);
    }

    private function appendWrapped(array &$lines, string $text): void
    {
        array_push($lines, ...$this->wrap($text));
    }

    private function wrap(string $text): array
    {
        $text = $this->text($text);

        return explode("\n", wordwrap($text, self::WIDTH, "\n", true));
    }

    private function text(string $value): string
    {
        if (! function_exists('iconv')) {
            throw new RuntimeException('The PHP iconv extension is required to format printer documents.');
        }
        $value = str_replace(['₱ ', '₱', '—', '–'], ['PHP ', 'PHP ', '-', '-'], $value);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($ascii === false) {
            throw new RuntimeException('Could not encode text for the ESC/POS document.');
        }

        return preg_replace('/[^\x20-\x7E]/', '?', $ascii) ?? '';
    }

    private function document(array $lines): string
    {
        $body = implode("\n", array_map(fn ($line) => is_string($line) ? $line : $this->text((string) $line), $lines));

        return "\x1b@\x1bt\x00".$body."\n\n\n";
    }

    private function value(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if ($value instanceof Traversable) {
            return iterator_to_array($value);
        }
        if (is_object($value)) {
            return (array) $value;
        }

        return [];
    }

    private function requireFields(array $data, array $fields): void
    {
        foreach ($fields as $field) {
            if (! isset($data[$field]) || ! is_scalar($data[$field]) || trim((string) $data[$field]) === '') {
                throw new InvalidArgumentException('A required field is missing from the printer document: '.$field);
            }
        }
    }
}
