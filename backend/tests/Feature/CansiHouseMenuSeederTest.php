<?php

namespace Tests\Feature;

use App\Services\CustomerMenu;
use App\Services\CansiHouseMenuUpdate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\CansiHouseMenuSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class CansiHouseMenuSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_creates_the_menu_and_required_meal_choices(): void
    {
        $this->seed();
        $this->seed(CansiHouseMenuSeeder::class);

        $this->assertDatabaseHas('menu_items', ['code' => 'M1', 'name' => 'Beef Bulgogi', 'price' => '159.00', 'destination' => 'kitchen']);
        $this->assertDatabaseHas('menu_items', ['code' => 'M2', 'name' => 'Pork BBQ (3 pcs)', 'price' => '109.00', 'destination' => 'grilling']);
        $this->assertDatabaseHas('menu_items', ['code' => 'L10', 'name' => 'Sizzling Fish', 'price' => '299.00', 'destination' => 'kitchen']);
        $this->assertDatabaseHas('menu_items', ['code' => 'L11', 'name' => 'Korean Yangnyeom Chicken', 'price' => '249.00']);
        $this->assertDatabaseHas('menu_items', ['name' => 'Pork BBQ (50 sticks, Tray)', 'price' => '1200.00', 'destination' => 'grilling']);
        $chicken = DB::table('menu_categories')->where('slug', 'chicken-rice-meals')->value('id');
        $aLaCarte = DB::table('menu_categories')->where('slug', 'a-la-carte-favorites')->value('id');
        $this->assertDatabaseHas('menu_items', ['category_id' => $aLaCarte, 'code' => 'L11', 'name' => 'Korean Yangnyeom Chicken', 'price' => '249.00']);
        $this->assertDatabaseHas('menu_items', ['category_id' => $chicken, 'name' => 'Korean Yangnyeom Chicken', 'code' => null]);
        $this->assertDatabaseHas('menu_items', ['category_id' => $chicken, 'name' => 'Spicy Korean Chicken', 'code' => null]);
        $this->assertDatabaseHas('menu_items', ['name' => 'Tropical Fruits (Watermelon and Oranges)', 'price' => '220.00', 'destination' => 'bar']);
        $this->assertSame(4, DB::table('category_modifier_groups')->count());
        $this->assertSame(7, DB::table('menu_availability_rules')->count());

        $catalog = app(CustomerMenu::class)->catalog();
        $meal = collect($catalog['items'])->firstWhere('name', 'Beef Bulgogi');
        $this->assertCount(2, $meal['modifier_groups']);
        $this->assertSame(['Choice of Rice', 'Choice of Side Dish'], array_column($meal['modifier_groups'], 'name'));
        foreach ($meal['modifier_groups'] as $group) {
            $this->assertSame(1, $group['min_selections']);
            $this->assertSame(1, $group['max_selections']);
            $this->assertCount(2, $group['options']);
            $this->assertSame(['0.00', '0.00'], array_column($group['options'], 'price_adjustment'));
        }
    }

    public function test_pasta_is_only_available_between_2_and_6_pm_restaurant_time(): void
    {
        $this->seed();
        $this->seed(CansiHouseMenuSeeder::class);
        try {
            foreach (['05:59' => 'unavailable', '06:00' => 'available', '09:59' => 'available', '10:00' => 'unavailable'] as $time => $expected) {
                CarbonImmutable::setTestNow("2026-11-30 $time:00 UTC");
                $item = collect(app(CustomerMenu::class)->catalog()['items'])->firstWhere('name', 'Pinoy Spaghetti');
                $this->assertSame($expected, $item['availability']);
            }
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_import_refuses_to_change_an_existing_catalog(): void
    {
        $this->seed();
        $this->seed(CansiHouseMenuSeeder::class);
        DB::table('menu_items')->where('code', 'M1')->update(['price' => '140.00']);
        try {
            $this->seed(CansiHouseMenuSeeder::class);
            $this->fail('A nonempty catalog must not be overwritten.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('empty catalog', $exception->getMessage());
        }
        $this->assertDatabaseHas('menu_items', ['code' => 'M1', 'price' => '140.00']);
    }

    public function test_update_preserves_order_snapshots_and_audits_changes_without_duplicates(): void
    {
        $this->seed();
        $this->seed(CansiHouseMenuSeeder::class);
        $actor = User::factory()->create(['username' => 'menu-admin']);
        $pork = DB::table('menu_items')->where('code', 'M2')->first();
        DB::table('menu_items')->where('id', $pork->id)->update(['code' => 'M1', 'price' => '139.00']);
        DB::table('menu_items')->where('name', 'Cansi Solo')->update(['price' => '220.00']);
        DB::table('menu_items')->where('name', 'Strawberry Shake')->delete();
        $zone = DB::table('table_zones')->insertGetId(['name' => 'Test zone']);
        $table = DB::table('dining_tables')->insertGetId(['zone_id' => $zone, 'name' => 'T1', 'capacity' => 4, 'availability_status' => 'available']);
        $order = DB::table('orders')->insertGetId(['order_number' => 'ORD-TEST', 'dining_table_id' => $table,
            'status' => 'completed', 'currency' => 'PHP', 'subtotal' => '139.00', 'total' => '139.00']);
        DB::table('order_items')->insert(['order_id' => $order, 'menu_item_id' => $pork->id, 'code' => 'M1',
            'name' => $pork->name, 'unit_price' => '139.00', 'destination' => 'grilling', 'quantity' => 1,
            'line_total' => '139.00', 'status' => 'served']);

        app(CansiHouseMenuUpdate::class)->apply($actor);

        $this->assertDatabaseHas('order_items', ['order_id' => $order, 'menu_item_id' => $pork->id, 'code' => 'M1', 'unit_price' => '139.00']);
        $this->assertDatabaseHas('menu_items', ['id' => $pork->id, 'code' => 'M2', 'price' => '109.00']);
        $this->assertDatabaseHas('menu_item_price_history', ['menu_item_id' => $pork->id, 'old_price' => '139.00', 'new_price' => '109.00', 'actor_id' => $actor->id]);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $actor->id, 'action' => 'item.updated', 'target_id' => (string) $pork->id]);
        $this->assertDatabaseHas('menu_items', ['name' => 'Strawberry Shake', 'price' => '89.00', 'destination' => 'bar']);
        $count = DB::table('menu_items')->count();
        $auditCount = DB::table('audit_logs')->count();
        app(CansiHouseMenuUpdate::class)->apply($actor);
        $this->assertSame($count, DB::table('menu_items')->count());
        $this->assertSame($auditCount, DB::table('audit_logs')->count());
    }

    public function test_update_rolls_back_if_an_unrelated_item_has_a_conflicting_code(): void
    {
        $this->seed();
        $this->seed(CansiHouseMenuSeeder::class);
        $actor = User::factory()->create(['username' => 'menu-admin']);
        DB::table('menu_items')->where('name', 'Cansi Solo')->update(['price' => '220.00']);
        DB::table('menu_items')->where('name', 'Tosilog')->update(['code' => 'M1']);
        try {
            app(CansiHouseMenuUpdate::class)->apply($actor);
            $this->fail('A conflicting menu code must stop the update.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('M1', $exception->getMessage());
        }
        $this->assertDatabaseHas('menu_items', ['name' => 'Cansi Solo', 'price' => '220.00']);
        $this->assertSame(0, DB::table('audit_logs')->count());
    }
}
