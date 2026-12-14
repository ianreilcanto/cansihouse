<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportRange
{
    public function parse(Request $request, array $rules = []): array
    {
        $data = $request->validate(array_merge([
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'required', 'integer', 'min:1'],
        ], $rules));
        $timezone = DB::table('restaurant_settings')->value('timezone');
        abort_unless($timezone && in_array($timezone, timezone_identifiers_list(), true), 503, 'Restaurant timezone is not configured correctly.');
        $today = CarbonImmutable::now($timezone)->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $today;
        abort_if($from > $to, 422, 'Start date must not be after end date.');
        return [
            'filters' => $data, 'from' => $from, 'to' => $to, 'timezone' => $timezone,
            'start' => CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone)->utc()->format('Y-m-d H:i:s'),
            'end' => CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone)->addDay()->utc()->format('Y-m-d H:i:s'),
        ];
    }

    public function response(array $range, $page, array $extra = []): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'range' => ['from' => $range['from'], 'to' => $range['to'], 'timezone' => $range['timezone']],
        ] + $extra)->header('Cache-Control', 'no-store');
    }
}
