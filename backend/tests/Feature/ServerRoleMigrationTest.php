<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ServerRoleMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_rename_preserves_assignments_permissions_and_revoked_grants(): void
    {
        $this->seed();
        $roleId = DB::table('roles')->where('name', 'server')->value('id');
        DB::table('roles')->where('id', $roleId)->update(['name' => 'employee']);
        $user = User::factory()->create();
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $roleId]);
        $revoked = DB::table('permissions')->where('name', 'orders.manage')->value('id');
        DB::table('permission_role')->where('permission_id', $revoked)->where('role_id', $roleId)->delete();
        $before = DB::table('permission_role')->where('role_id', $roleId)->orderBy('permission_id')->pluck('permission_id')->all();
        $migration = require database_path('migrations/2026_11_30_000012_rename_employee_role_to_server.php');

        $this->assertTrue(app(AttendanceService::class)->requiresAttendance($user->id));
        $migration->up();
        $this->seed();

        $this->assertDatabaseHas('roles', ['id' => $roleId, 'name' => 'server']);
        $this->assertDatabaseMissing('roles', ['name' => 'employee']);
        $this->assertDatabaseHas('role_user', ['user_id' => $user->id, 'role_id' => $roleId]);
        $this->assertSame($before, DB::table('permission_role')->where('role_id', $roleId)->orderBy('permission_id')->pluck('permission_id')->all());
        $this->assertTrue(app(AttendanceService::class)->requiresAttendance($user->id));
    }

    public function test_rename_stops_when_server_role_already_exists(): void
    {
        $this->seed();
        DB::table('roles')->insert(['name' => 'employee']);
        $migration = require database_path('migrations/2026_11_30_000012_rename_employee_role_to_server.php');

        try {
            $migration->up();
            $this->fail('A conflicting server role must prevent migration.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('server role already exists', $exception->getMessage());
        }
        $this->assertDatabaseHas('roles', ['name' => 'employee']);
        $this->assertDatabaseHas('roles', ['name' => 'server']);
    }
}
