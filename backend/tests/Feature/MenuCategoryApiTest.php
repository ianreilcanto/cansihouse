<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MenuCategoryApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->seed();
    }

    private function signInAs(string $role): void
    {
        $user = User::factory()->create();
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('name', $role)->value('id'),
        ]);
        $this->actingAs($user, 'web');
    }

    public function test_admin_can_create_update_list_and_archive_categories_with_audit_history(): void
    {
        $this->signInAs('admin');
        $response = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])
            ->assertCreated()->assertJsonPath('data.name', 'Food');
        $id = $response->json('data.id');
        $this->patchJson("/api/v1/admin/menu/categories/$id", [
            'name' => 'Meals', 'sort_order' => 3, 'is_visible' => false,
        ])->assertOk()->assertJsonPath('data.is_visible', false);
        $this->getJson('/api/v1/admin/menu/categories?search=Meals')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/admin/menu/categories/$id/archive")->assertOk();
        $this->assertSoftDeleted('menu_categories', ['id' => $id]);
        $this->getJson("/api/v1/admin/menu/categories/$id")->assertNotFound();
        $this->getJson('/api/v1/admin/menu/categories?status=archived')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(3, DB::table('audit_logs')->where('target_id', $id)->count());
    }

    public function test_category_parent_cycles_and_archived_parents_are_rejected(): void
    {
        $this->signInAs('manager');
        $parent = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'A', 'slug' => 'a'])->json('data.id');
        $child = $this->postJson('/api/v1/admin/menu/categories', ['name' => 'B', 'slug' => 'b', 'parent_id' => $parent])->json('data.id');
        $this->patchJson("/api/v1/admin/menu/categories/$parent", ['parent_id' => $child])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->postJson("/api/v1/admin/menu/categories/$parent/archive")->assertOk();
        $this->postJson('/api/v1/admin/menu/categories', ['name' => 'C', 'slug' => 'c', 'parent_id' => $parent])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->assertDatabaseHas('menu_categories', ['id' => $child, 'parent_id' => $parent]);
    }

    public function test_duplicate_slug_and_unauthorized_access_are_rejected(): void
    {
        $this->signInAs('admin');
        $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->assertCreated();
        $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Other', 'slug' => 'food'])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->signInAs('server');
        $this->getJson('/api/v1/admin/menu/categories')->assertForbidden();
        $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Other', 'slug' => 'other'])->assertForbidden();
    }

    public function test_seeder_does_not_restore_revoked_permission_grants(): void
    {
        $permission = DB::table('permissions')->where('name', 'menu.categories.manage')->value('id');
        $role = DB::table('roles')->where('name', 'manager')->value('id');
        DB::table('permission_role')->where('permission_id', $permission)->where('role_id', $role)->delete();
        $this->seed();

        $this->assertDatabaseMissing('permission_role', ['permission_id' => $permission, 'role_id' => $role]);
    }
}
