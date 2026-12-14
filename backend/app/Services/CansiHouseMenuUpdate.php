<?php

namespace App\Services;

use App\Models\User;
use Database\Seeders\CansiHouseMenuSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CansiHouseMenuUpdate
{
    public function apply(User $actor): void
    {
        DB::transaction(function () use ($actor) {
            if (DB::table('restaurant_settings')->value('currency') !== 'PHP') {
                throw new RuntimeException('Menu update requires the restaurant currency to be PHP.');
            }
            $audit = app(MasterDataAudit::class);
            $catalog = CansiHouseMenuSeeder::categories();
            $existing = ['specialties', 'a-la-carte-favorites', 'pork-fish-rice-meals', 'chicken-rice-meals', 'grilling-station', 'alcoholic-drinks'];
            $new = ['shakes', 'fresh-juices', 'holiday-food-trays'];
            $legacy = [
                'pork-fish-rice-meals' => ['Classic Pork Sisig with Egg', 'Burger Steak (2 pcs)'],
                'chicken-rice-meals' => ['Crispy Chicken Fingers', 'Chicken Ala King', 'Classic Orange Chicken'],
            ];
            $categories = DB::table('menu_categories')->orderBy('id')->lockForUpdate()->get()->keyBy('slug');
            $items = DB::table('menu_items')->orderBy('id')->lockForUpdate()->get();
            $nextSort = (int) $categories->max('sort_order') + 1;

            foreach (array_merge($existing, $new) as $slug) {
                [$name, $entries] = $catalog[$slug];
                $category = $categories->get($slug);
                if ($category && $category->deleted_at !== null) {
                    throw new RuntimeException("Category $slug is archived; review it before importing.");
                }
                if (! $category && in_array($slug, $existing, true)) {
                    throw new RuntimeException("Category $slug is missing; review the catalog before importing.");
                }
                if (! $category) {
                    $id = DB::table('menu_categories')->insertGetId([
                        'slug' => $slug, 'name' => $name, 'sort_order' => $nextSort++,
                        'is_active' => true, 'is_visible' => true, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $category = DB::table('menu_categories')->where('id', $id)->first();
                    $audit->record($actor, 'category.created', 'menu_category', $id, null, $category);
                } elseif ($category->name !== $name) {
                    DB::table('menu_categories')->where('id', $category->id)->update(['name' => $name, 'updated_at' => now()]);
                    $audit->record($actor, 'category.updated', 'menu_category', $category->id, $category,
                        DB::table('menu_categories')->where('id', $category->id)->first());
                }

                foreach ($entries as $index => $entry) {
                    $matches = $items->where('category_id', $category->id)->where('name', $entry[0]);
                    if ($matches->count() > 1 || ($matches->count() === 1 && $matches->first()->deleted_at !== null)) {
                        throw new RuntimeException("Ambiguous or archived menu item: $slug / $entry[0].");
                    }
                    $before = $matches->first();
                    $price = number_format($entry[1], 2, '.', '');
                    $code = $entry[2] ?? null;
                    if ($before && in_array($entry[0], $legacy[$slug] ?? [], true)) {
                        $price = number_format((float) $before->price, 2, '.', '');
                    }
                    if (! $before) {
                        $id = DB::table('menu_items')->insertGetId([
                            'category_id' => $category->id, 'name' => $entry[0], 'price' => $price, 'code' => $code,
                            'destination' => $entry[3] ?? $catalog[$slug][2] ?? 'kitchen',
                            'description' => $entry[4] ?? null, 'sort_order' => $index,
                            'is_active' => true, 'is_available' => true, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                        $audit->record($actor, 'item.created', 'menu_item', $id, null,
                            DB::table('menu_items')->where('id', $id)->first());
                        continue;
                    }
                    $oldPrice = number_format((float) $before->price, 2, '.', '');
                    if ($oldPrice !== $price || $before->code !== $code || (int) $before->sort_order !== $index) {
                        DB::table('menu_items')->where('id', $before->id)->update([
                            'price' => $price, 'code' => $code, 'sort_order' => $index, 'updated_at' => now(),
                        ]);
                        if ($oldPrice !== $price) {
                            DB::table('menu_item_price_history')->insert([
                                'menu_item_id' => $before->id, 'old_price' => $oldPrice, 'new_price' => $price,
                                'effective_at' => now(), 'actor_id' => $actor->id,
                            ]);
                        }
                        $audit->record($actor, 'item.updated', 'menu_item', $before->id, $before,
                            DB::table('menu_items')->where('id', $before->id)->first());
                    }
                }
            }

            $codes = [];
            foreach (array_merge($existing, $new) as $slug) {
                foreach ($catalog[$slug][1] as $entry) {
                    if (isset($entry[2])) {
                        $codes[] = $entry[2];
                    }
                }
            }
            $duplicate = DB::table('menu_items')->whereNull('deleted_at')->whereIn('code', $codes)
                ->select('code')->groupBy('code')->havingRaw('COUNT(*) > 1')->first();
            if ($duplicate) {
                throw new RuntimeException("Menu code {$duplicate->code} is duplicated; review the catalog.");
            }
        });
    }
}
