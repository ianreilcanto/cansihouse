<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DocumentNumbers
{
    public const DEFAULTS = ['bill_prefix' => 'BILL', 'receipt_prefix' => 'RCT', 'number_digits' => 6];

    public function settings(): array
    {
        $row = DB::table('document_numbering_settings')->orderBy('id')->first();
        return $row ? ['bill_prefix' => $row->bill_prefix, 'receipt_prefix' => $row->receipt_prefix, 'number_digits' => (int) $row->number_digits]
            : self::DEFAULTS;
    }

    /** Temporary unique value used for the insert; replaced by number() once the row id is known. */
    public function placeholder(string $prefix): string
    {
        return $prefix.'-'.Str::upper((string) Str::uuid());
    }

    public function number(string $kind, string $table, string $column, int $id): string
    {
        $settings = $this->settings();
        $base = $settings[$kind.'_prefix'].'-'.str_pad((string) $id, $settings['number_digits'], '0', STR_PAD_LEFT);
        $number = $base;
        $suffix = 2;
        while (DB::table($table)->where($column, $number)->where('id', '!=', $id)->exists()) {
            $number = $base.'-'.$suffix++;
        }
        return $number;
    }
}
