<?php

namespace App\Services;

class Money
{
    public const MAX_CENTS = 999999999999;

    public static function cents(string|int|float $value): int
    {
        if (! is_numeric($value)) {
            throw new \InvalidArgumentException('Invalid monetary value.');
        }
        $formatted = is_string($value) && preg_match('/^-?\d+(?:\.\d{1,2})?$/', $value)
            ? $value : number_format((float) $value, 2, '.', '');
        $negative = str_starts_with($formatted, '-');
        $parts = explode('.', ltrim($formatted, '-'), 2);
        $cents = (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
        return $negative ? -$cents : $cents;
    }

    public static function decimal(int $cents): string
    {
        $absolute = abs($cents);
        return ($cents < 0 ? '-' : '').intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
