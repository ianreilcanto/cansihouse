<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CansiHouseMenuSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            foreach (['menu_categories', 'menu_items', 'modifier_groups', 'modifier_options', 'menu_availability_rules'] as $table) {
                if (DB::table($table)->exists()) {
                    throw new RuntimeException("Menu import requires an empty catalog; $table already contains records.");
                }
            }
            if (DB::table('restaurant_settings')->value('currency') !== 'PHP') {
                throw new RuntimeException('Menu import requires the restaurant currency to be PHP.');
            }

            $categories = self::categories();
            $categoryIds = [];
            $timestamp = now();
            foreach ($categories as $slug => $category) {
                [$name, $items] = $category;
                $categoryIds[$slug] = DB::table('menu_categories')->insertGetId([
                    'slug' => $slug, 'name' => $name, 'sort_order' => count($categoryIds),
                    'is_active' => true, 'is_visible' => true, 'created_at' => $timestamp, 'updated_at' => $timestamp,
                ]);
                foreach ($items as $index => $item) {
                    DB::table('menu_items')->insert([
                        'category_id' => $categoryIds[$slug], 'name' => $item[0],
                        'price' => number_format($item[1], 2, '.', ''), 'code' => $item[2] ?? null,
                        'destination' => $item[3] ?? $category[2] ?? 'kitchen',
                        'description' => $item[4] ?? ($slug === 'breakfast-meals' ? 'Served with salted egg salad and a sunny-side-up egg.' : null),
                        'sort_order' => $index, 'is_active' => true, 'is_available' => true,
                        'created_at' => $timestamp, 'updated_at' => $timestamp,
                    ]);
                }
            }

            foreach ([
                ['Choice of Rice', ['Plain Rice', 'Garlic Rice']],
                ['Choice of Side Dish', ['Buttered Corn & Carrots', 'Atchara']],
            ] as $sortOrder => [$name, $options]) {
                $groupId = DB::table('modifier_groups')->insertGetId([
                    'name' => $name, 'min_selections' => 1, 'max_selections' => 1,
                    'is_active' => true, 'sort_order' => $sortOrder,
                    'created_at' => $timestamp, 'updated_at' => $timestamp,
                ]);
                foreach ($options as $index => $option) {
                    DB::table('modifier_options')->insert([
                        'modifier_group_id' => $groupId, 'name' => $option, 'price_adjustment' => '0.00',
                        'is_active' => true, 'sort_order' => $index, 'created_at' => $timestamp, 'updated_at' => $timestamp,
                    ]);
                }
                foreach (['pork-fish-rice-meals', 'chicken-rice-meals'] as $slug) {
                    DB::table('category_modifier_groups')->insert([
                        'category_id' => $categoryIds[$slug], 'modifier_group_id' => $groupId,
                    ]);
                }
            }

            foreach (range(0, 6) as $weekday) {
                DB::table('menu_availability_rules')->insert([
                    'category_id' => $categoryIds['pasta'], 'weekday' => $weekday,
                    'start_time' => '14:00:00', 'end_time' => '18:00:00',
                    'outside_window_display' => 'unavailable', 'created_at' => $timestamp, 'updated_at' => $timestamp,
                ]);
            }
        });
    }

    public static function categories(): array
    {
        return [
                'specialties' => ['Specialties', [
                    ['Cansi Solo', 230], ['Cansi My Love', 340], ['Cansi Barkada', 450],
                ]],
                'nilaga' => ['Nilaga', [
                    ['Nilaga Kasudlan', 130], ['Nilaga Mix', 150], ['Kadyos Baboy Langka (KBL)', 150], ['Batchoy', 100],
                ]],
                'appetizers' => ['Appetizers', [
                    ['Salted Egg Salad', 129, 'A1', 'kitchen', 'With onions and tomatoes.'],
                    ['Veggie Rolls (8 pcs)', 149, 'A2'], ['Spicy Chicken Necks', 149, 'A3'],
                    ['Kawali Bites', 179, 'A4'], ['Chicharong Bulaklak', 179, 'A5'],
                    ['Chicken Fingers', 199, 'A6'], ['Fish and Chips', 199, 'A7'],
                    ['Lumpia Shanghai (10 pcs)', 199, 'A8'], ['Fish Civechi', 199, 'A9'],
                ]],
                'a-la-carte-favorites' => ['A La Carte Favorites', [
                    ['Classic Pork Sisig with Egg', 239, 'L1'], ['Classic Orange Chicken', 249, 'L2'],
                    ['Classic Lemon Chicken', 249, 'L3'], ['Sweet and Sour Fish', 249, 'L4'],
                    ['Buffalo Wings', 249, 'L5'], ['Sweet and Sour Pork', 259, 'L6'],
                    ['Garlic Boneless Bangus', 259, 'L7'], ['Baby Back Ribs', 279, 'L8'],
                    ['Buttered Garlic Shrimp', 289, 'L9'], ['Sizzling Fish', 299, 'L10'],
                    ['Korean Yangnyeom Chicken', 249, 'L11'], ['Spicy Korean Chicken', 249, 'L12'],
                    ['Soy Garlic Chicken', 249, 'L13'], ['Korean Yangnyeom Wings', 249, 'L14'],
                    ['Spicy Korean Wings', 249, 'L15'], ['Soy Garlic Wings', 249, 'L16'],
                ]],
                'pork-fish-rice-meals' => ['Pork, Fish & Beef Rice Meals', [
                    ['Beef Bulgogi', 159, 'M1'], ['Pork BBQ (3 pcs)', 109, 'M2', 'grilling'],
                    ['Pork Tocino (3 pcs)', 109, 'M3', 'grilling'], ['Fish Fillet', 139, 'M4'],
                    ['Pork Tonkatsu', 159, 'M5'], ['Sweet and Sour Fish', 159, 'M6'],
                    ['Sweet and Sour Pork', 159, 'M7'], ['Classic Pork Sisig', 139, 'M8'],
                    ['Grilled Pork Belly', 189, 'M9', 'grilling'], ['Burger Steak', 189, 'M10'],
                    ['Lechon Kawali', 189, 'M11'], ['Classic Pork Sisig with Egg', 169],
                    ['Burger Steak (2 pcs)', 189],
                ]],
                'chicken-rice-meals' => ['Chicken Rice Meals', [
                    ['Chicken Inasal - Paa', 149, 'M12', 'grilling'],
                    ['Chicken Inasal - Pecho Pak', 159, 'M13', 'grilling'],
                    ['Chicken Tonkatsu', 149, 'M14'], ['Classic Lemon Chicken', 149, 'M15'],
                    ['Chicken Pesto', 159, 'M16'], ['Soy Garlic Chicken', 149, 'M17'],
                    ['Korean Yangnyeom Chicken', 149], ['Spicy Korean Chicken', 149],
                    ['Buffalo Chicken', 149, 'M20'], ['Soy Garlic Wings', 159, 'M21'],
                    ['Korean Yangnyeom Wings', 149, 'M22'], ['Spicy Korean Wings', 149, 'M23'],
                    ['Buffalo Wings', 149, 'M24'], ['Crispy Chicken Fingers', 149],
                    ['Chicken Ala King', 159], ['Classic Orange Chicken', 159],
                ]],
                'grilling-station' => ['Grilling Station', [
                    ['Inasal Pechopak (Chicken Breast & Wing)', 130], ['Inasal Paa (Chicken Leg)', 115],
                    ['Liempo (Grilled Pork Belly)', 180], ['Pork Tocino', 35], ['Pork BBQ', 35],
                    ['Baticulon (Gizzard)', 35], ['Pork Liver', 35], ['Isaw (Intestine)', 35],
                    ['Maskara (Pork Face)', 60], ['Hotdog', 45], ['Chorizo Jumbo', 35],
                ], 'grilling'],
                'pasta' => ['Pasta', [
                    ['Pinoy Spaghetti', 209], ['Pinoy Carbonara', 229], ['Creamy Pesto Pasta', 249],
                ]],
                'noodles' => ['Noodles', [
                    ['Sotanghon Guisado', 259], ['Canton Guisado', 259], ['Bam-e Guisado', 259],
                ]],
                'vegetables' => ['Vegetables', [['Chopsuey', 259]]],
                'sinigang' => ['Sinigang', [
                    ['Fish Sinigang', 350], ['Pork Sinigang', 350], ['Shrimp Sinigang', 350],
                ]],
                'breakfast-meals' => ['Breakfast Meals', [
                    ['Tosilog', 109], ['Porktapsilog', 109], ['Chicktosilog', 109], ['Chosilog', 109],
                    ['Beeftapsilog', 129], ['Cornsilog', 129], ['Baconsilog', 129],
                    ['Hungariansilog', 149], ['Bangsilog', 179], ['Sisiglog', 169],
                ]],
                'extras' => ['Extras', [
                    ['Egg', 25], ['Plain rice', 25], ['Garlic rice', 35], ['Tocino', 59],
                    ['Chicken tocino', 59], ['Chorizo de cebu', 59], ['Corned beef', 69],
                    ['Bacon', 69], ['Hungarian', 89], ['Boneless Bangus', 119],
                ]],
                'bottled-softdrinks' => ['Bottled Softdrinks', [
                    ['Pepsi', 35], ['Mountain Dew', 35], ['Coke', 35], ['Lift', 35],
                ], 'bar'],
                'canned-drinks' => ['Canned Drinks', [
                    ['Coke', 75], ['Coke Zero', 75], ['Pineapple Juice', 70],
                    ['Del Monte Fruit Seasons', 70], ['CALI', 55],
                ], 'bar'],
                'alcoholic-drinks' => ['Alcoholic Drinks', [
                    ['San Mig Light', 80], ['San Mig Apple', 80], ['Red Horse (in can)', 80],
                ], 'bar'],
                'pitchers' => ['Pitchers', [
                    ['Citrus Coolers (Tea and Calamansi)', 180],
                    ['Tropic Orange Coolers (Orange and Lemons)', 200],
                    ['Cucumber Lemonade', 200], ['Tropical Fruits (Watermelon and Oranges)', 220],
                ], 'bar'],
                'coffee' => ['Coffee', [
                    ['Hot Coffee (3 in 1)', 35], ['Hot Brewed Coffee', 39], ['Iced Coffee', 49],
                ], 'bar'],
                'shakes' => ['Shakes', [
                    ['Strawberry Shake', 89], ['Blueberry Shake', 89], ['Mango Shake', 99],
                ], 'bar'],
                'fresh-juices' => ['Fresh Juices', [
                    ['Fresh Mango Juice (Glass)', 49], ['Calamansi Juice (Glass)', 49],
                    ['Fresh Mango Juice (Pitcher)', 220],
                ], 'bar'],
                'holiday-food-trays' => ['Holiday Food Trays', [
                    ['Pinoy Spaghetti (Tray)', 1000], ['Pinoy Carbonara (Tray)', 1000],
                    ['Sotanghon Guisado (Tray)', 1000], ['Pancit Guisado (Tray)', 1000],
                    ['Bam-e (Tray)', 1000], ['Lumpia Shanghai (Tray)', 1000], ['Chopsuey (Tray)', 1000],
                    ['Pork Tocino (50 sticks, Tray)', 1200, null, 'grilling'],
                    ['Pork BBQ (50 sticks, Tray)', 1200, null, 'grilling'],
                    ['Pork Humba (Tray)', 1200], ['Chicken Pork Adobo (Tray)', 1200],
                    ['Sweet and Sour Pork (Tray)', 1200], ['Sweet and Sour Fish Fillet (Tray)', 1200],
                    ['Fish Fillet (Tray)', 1200], ['Chicken Fingers (Tray)', 1200],
                    ['Buttered Chicken (Tray)', 1200], ['Buttered Garlic Shrimp (Tray)', 1200],
                    ['Sweet Chili Shrimp (Tray)', 1200], ['Kinilaw na Isda (Tray)', 1200],
                ]],
        ];
    }
}
