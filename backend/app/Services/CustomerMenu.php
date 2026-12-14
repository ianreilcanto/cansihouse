<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class CustomerMenu
{
    public function __construct(private MenuAvailability $availability) {}

    public function catalog(bool $lock = false): array
    {
        $result = $this->availability->visibleItems($lock);
        $categories = DB::table('menu_categories')->whereNull('deleted_at')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        $categoryAssignments = DB::table('category_modifier_groups')->when($lock, fn ($q) => $q->lockForUpdate())->get()->groupBy('category_id');
        $itemAssignments = DB::table('item_modifier_groups')->when($lock, fn ($q) => $q->lockForUpdate())->get()->groupBy('menu_item_id');
        $groups = DB::table('modifier_groups')->whereNull('deleted_at')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        $options = DB::table('modifier_options')->whereNull('deleted_at')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->groupBy('modifier_group_id');
        $visibleCategoryIds = DB::table('restaurant_settings')->when($lock, fn ($q) => $q->lockForUpdate())->value('show_empty_categories')
            ? $this->availability->visibleCategoryIds($lock) : [];
        $items = [];
        foreach ($result['items'] as $item) {
            $ids = [];
            $category = $categories->get($item->category_id);
            while ($category) {
                $visibleCategoryIds[$category->id] = true;
                foreach ($categoryAssignments->get($category->id, collect()) as $assignment) {
                    $ids[$assignment->modifier_group_id] = true;
                }
                $category = $category->parent_id === null ? null : $categories->get($category->parent_id);
            }
            foreach ($itemAssignments->get($item->id, collect()) as $assignment) {
                $ids[$assignment->modifier_group_id] = true;
            }
            $itemGroups = [];
            foreach ($groups as $group) {
                if (! isset($ids[$group->id])) {
                    continue;
                }
                $choices = $options->get($group->id, collect())->map(fn ($option) => [
                    'id' => $option->id, 'name' => $option->name,
                    'price_adjustment' => number_format((float) $option->price_adjustment, 2, '.', ''),
                ])->values()->all();
                if (count($choices) < $group->min_selections) {
                    $item->availability = 'unavailable';
                }
                $itemGroups[] = ['id' => $group->id, 'name' => $group->name,
                    'min_selections' => $group->min_selections, 'max_selections' => $group->max_selections, 'options' => $choices];
            }
            $data = ['id' => $item->id, 'category_id' => $item->category_id, 'name' => $item->name,
                'description' => $item->description, 'image_path' => $item->image_path, 'price' => $item->price,
                'availability' => $item->availability, 'modifier_groups' => $itemGroups];
            $data['revision'] = hash('sha256', json_encode([$data, $item->destination], JSON_THROW_ON_ERROR));
            $items[] = $data;
        }
        $shownCategories = $categories->filter(fn ($category) => isset($visibleCategoryIds[$category->id]))
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])->map(fn ($category) => [
                'id' => $category->id, 'name' => $category->name, 'parent_id' => $category->parent_id,
            ])->values()->all();
        $currency = DB::table('restaurant_settings')->when($lock, fn ($q) => $q->lockForUpdate())->value('currency');
        abort_unless($currency, 503, 'Restaurant currency is not configured.');
        return ['categories' => $shownCategories, 'items' => $items, 'currency' => $currency];
    }
}
