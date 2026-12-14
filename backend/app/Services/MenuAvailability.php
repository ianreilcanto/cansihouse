<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MenuAvailability
{
    public function visibleCategoryIds(bool $lock = false): array
    {
        $timezone = DB::table('restaurant_settings')->when($lock, fn ($q) => $q->lockForUpdate())->value('timezone');
        abort_unless($timezone, 503, 'Restaurant timezone is not configured.');
        $now = CarbonImmutable::now($timezone);
        $categories = DB::table('menu_categories')->whereNull('deleted_at')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        $rules = DB::table('menu_availability_rules')->whereNotNull('category_id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->groupBy('category_id');
        $visible = [];
        foreach ($categories as $candidate) {
            $category = $candidate;
            $seen = [];
            $hidden = false;
            while ($category) {
                abort_if(isset($seen[$category->id]), 409, 'Invalid category hierarchy.');
                $seen[$category->id] = true;
                if (! $category->is_active || ! $category->is_visible
                    || $this->state($rules->get($category->id, collect()), $now) === 'hidden') {
                    $hidden = true;
                    break;
                }
                $parentId = $category->parent_id;
                $category = $parentId === null ? null : $categories->get($parentId);
                if ($parentId !== null && ! $category) {
                    $hidden = true;
                }
            }
            if (! $hidden) {
                $visible[$candidate->id] = true;
            }
        }
        return $visible;
    }

    public function visibleItems(bool $lock = false): array
    {
        $timezone = DB::table('restaurant_settings')->when($lock, fn ($q) => $q->lockForUpdate())->value('timezone');
        abort_unless($timezone, 503, 'Restaurant timezone is not configured.');
        $now = CarbonImmutable::now($timezone);
        $categories = DB::table('menu_categories')->whereNull('deleted_at')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        $rules = DB::table('menu_availability_rules')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $items = DB::table('menu_items')->whereNull('deleted_at')->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $visible = [];
        foreach ($items as $item) {
            $category = $categories->get($item->category_id);
            $states = [];
            $seen = [];
            while ($category) {
                abort_if(isset($seen[$category->id]), 409, 'Invalid category hierarchy.');
                $seen[$category->id] = true;
                if (! $category->is_active || ! $category->is_visible) {
                    $states[] = 'hidden';
                    break;
                }
                $states[] = $this->state($rules->where('category_id', $category->id), $now);
                $parentId = $category->parent_id;
                $category = $parentId === null ? null : $categories->get($parentId);
                if ($parentId !== null && ! $category) {
                    $states[] = 'hidden';
                }
            }
            if (! $seen) {
                continue;
            }
            $states[] = $this->state($rules->where('menu_item_id', $item->id), $now);
            if (in_array('hidden', $states, true)) {
                continue;
            }
            $item->availability = $item->is_available && ! in_array('unavailable', $states, true) ? 'available' : 'unavailable';
            $item->price = number_format((float) $item->price, 2, '.', '');
            $visible[] = $item;
        }
        return ['items' => $visible, 'timezone' => $timezone];
    }

    private function state(Collection $rules, CarbonImmutable $now): string
    {
        if ($rules->isEmpty()) {
            return 'available';
        }
        foreach ($rules as $rule) {
            $start = substr($rule->start_time, 0, 5);
            $end = substr($rule->end_time, 0, 5);
            $time = $now->format('H:i');
            $day = $now;
            if ($end < $start && $time < $end) {
                $day = $now->subDay();
            }
            $inside = $end > $start ? ($time >= $start && $time < $end) : ($time >= $start || $time < $end);
            $date = $day->toDateString();
            if ($inside && $day->dayOfWeek === (int) $rule->weekday
                && (! $rule->start_date || $date >= $rule->start_date)
                && (! $rule->end_date || $date <= $rule->end_date)) {
                return 'available';
            }
        }
        return $rules->contains('outside_window_display', 'hidden') ? 'hidden' : 'unavailable';
    }
}
