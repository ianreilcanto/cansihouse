<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MasterDataApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->seed();
    }

    private function signIn(string $role): void
    {
        $user = User::factory()->create();
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('name', $role)->value('id')]);
        $this->actingAs($user, 'web');
    }

    public function test_table_management_requires_permission_and_audits_changes(): void
    {
        $this->signIn('manager');
        $zone = $this->postJson('/api/v1/admin/table-zones', ['name' => 'Indoor'])->assertCreated()->json('data.id');
        $id = $this->postJson('/api/v1/admin/tables', ['name' => 'T1', 'zone_id' => $zone, 'capacity' => 4])
            ->assertCreated()->assertJsonPath('data.availability_status', 'available')->json('data.id');
        $this->patchJson("/api/v1/admin/tables/$id", ['capacity' => 0])->assertUnprocessable();
        $this->patchJson("/api/v1/admin/tables/$id", ['capacity' => 6])->assertOk()->assertJsonPath('data.capacity', 6);
        $this->patchJson("/api/v1/admin/tables/$id", ['availability_status' => 'occupied'])->assertUnprocessable();
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.updated', 'target_id' => (string) $id]);
        $this->signIn('server');
        $this->getJson('/api/v1/admin/tables')->assertForbidden();
    }

    public function test_item_price_destination_and_bulk_updates(): void
    {
        $this->signIn('admin');
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Meals', 'slug' => 'meals'])->json('data.id');
        $id = $this->postJson('/api/v1/admin/menu/items', [
            'category_id' => $category, 'name' => 'Meal', 'price' => '100.00', 'destination' => 'grilling',
        ])->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/admin/menu/items/$id", ['price' => '125.50', 'destination' => 'bar'])->assertOk();
        $this->getJson("/api/v1/admin/menu/items/$id/price-history")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.old_price', '100.00')->assertJsonPath('data.0.new_price', '125.50');
        $this->patchJson("/api/v1/admin/menu/items/$id", ['price' => '125.5'])->assertOk();
        $this->getJson("/api/v1/admin/menu/items/$id/price-history")->assertJsonCount(1, 'data');
        $this->patchJson("/api/v1/admin/menu/items/$id", ['price' => '-1', 'destination' => 'cashier'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/menu/items/bulk-update', ['item_ids' => [$id]])->assertUnprocessable();
        $this->postJson('/api/v1/admin/menu/items/bulk-update', ['item_ids' => [$id, 9999], 'is_available' => false])->assertNotFound();
        $this->assertDatabaseHas('menu_items', ['id' => $id, 'is_available' => 1]);
        $this->postJson('/api/v1/admin/menu/items/bulk-update', ['item_ids' => [$id], 'is_available' => false])->assertOk();
        $this->assertDatabaseHas('menu_items', ['id' => $id, 'is_available' => 0]);
    }

    public function test_modifier_options_assignments_and_validation(): void
    {
        $this->signIn('manager');
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Meals', 'slug' => 'meals'])->json('data.id');
        $group = $this->postJson('/api/v1/admin/menu/modifier-groups', [
            'name' => 'Side', 'min_selections' => 1, 'max_selections' => 1,
            'options' => [['name' => 'Rice', 'price_adjustment' => '5.00']],
        ])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/admin/menu/categories/$category/modifier-groups", ['group_ids' => [$group]])->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson("/api/v1/admin/menu/modifier-groups/$group", ['min_selections' => 2])->assertUnprocessable();
        $this->patchJson("/api/v1/admin/menu/modifier-groups/$group", ['options' => [['id' => 999, 'name' => 'Invalid', 'price_adjustment' => '0']]])->assertUnprocessable();
        $this->putJson("/api/v1/admin/menu/categories/$category/modifier-groups", ['group_ids' => []])->assertOk()->assertJsonCount(0, 'data');
        $option = DB::table('modifier_options')->where('modifier_group_id', $group)->value('id');
        $this->patchJson("/api/v1/admin/menu/modifier-groups/$group", ['options' => []])->assertOk();
        $this->assertSoftDeleted('modifier_options', ['id' => $option]);
    }

    public function test_schedule_preview_combines_rules_and_handles_overnight_windows(): void
    {
        $this->signIn('admin');
        $category = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Meals', 'slug' => 'meals'])->json('data.id');
        $item = $this->postJson('/api/v1/admin/menu/items', [
            'category_id' => $category, 'name' => 'Meal', 'price' => '100', 'destination' => 'kitchen',
        ])->json('data.id');
        $this->putJson("/api/v1/admin/menu/categories/$category/schedule", ['rules' => [[
            'weekday' => 1, 'start_time' => '22:00', 'end_time' => '02:00',
            'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'outside_window_display' => 'hidden',
        ]]])->assertOk();
        try {
            CarbonImmutable::setTestNow('2026-11-30 17:00:00 UTC');
            $this->getJson('/api/v1/admin/menu/preview')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.availability', 'available');
            $this->putJson("/api/v1/admin/menu/items/$item/schedule", ['rules' => [[
                'weekday' => 2, 'start_time' => '10:00', 'end_time' => '12:00', 'outside_window_display' => 'unavailable',
            ]]])->assertOk();
            $this->getJson('/api/v1/admin/menu/preview')->assertJsonPath('data.0.availability', 'unavailable');
            CarbonImmutable::setTestNow('2026-11-30 18:00:00 UTC');
            $this->getJson('/api/v1/admin/menu/preview')->assertJsonCount(0, 'data');
            $this->putJson("/api/v1/admin/menu/categories/$category/schedule", ['rules' => [[
                'weekday' => 1, 'start_time' => '12:00', 'end_time' => '12:00', 'outside_window_display' => 'hidden',
            ]]])->assertUnprocessable();
            $this->getJson("/api/v1/admin/menu/categories/$category/schedule")->assertJsonCount(1, 'data');
            $this->putJson("/api/v1/admin/menu/categories/$category/schedule", ['rules' => []])->assertOk();
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
