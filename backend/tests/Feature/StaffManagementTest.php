<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StaffManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->seed();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create();
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('name', $role)->value('id')]);
        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Jane Staff', 'username' => 'jane', 'email' => 'jane@example.test',
            'employee_identifier' => 'EMP-12', 'is_active' => true, 'roles' => ['server', 'kitchen'],
            'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ], $overrides);
    }

    public function test_admin_and_manager_create_staff_but_other_roles_cannot(): void
    {
        $this->getJson('/api/v1/admin/staff')->assertUnauthorized();
        $this->actingAs($this->staff('cashier'), 'web')->getJson('/api/v1/admin/staff')->assertForbidden();
        $this->postJson('/api/v1/admin/staff', $this->payload())->assertForbidden();
        $this->actingAs($this->staff('manager'), 'web');
        $this->getJson('/api/v1/admin/staff/roles')->assertOk()
            ->assertJsonFragment(['server'])->assertJsonMissing(['employee']);
        $id = $this->postJson('/api/v1/admin/staff', $this->payload())
            ->assertCreated()->assertJsonPath('data.username', 'jane')->assertJsonMissingPath('data.password')->json('data.id');
        $this->assertTrue(Hash::check('a-strong-password', DB::table('users')->where('id', $id)->value('password')));
        $this->assertSame(2, DB::table('role_user')->where('user_id', $id)->count());
        $audit = DB::table('audit_logs')->where('action', 'staff.created')->first();
        $this->assertStringNotContainsString('password', $audit->after);
        $this->getJson('/api/v1/admin/audit-logs?action=staff.created')->assertOk()
            ->assertJsonPath('data.0.after.roles.0', 'server')->assertJsonMissingPath('data.0.after.password')
            ->assertJsonMissingPath('data.0.after.email');
        DB::table('audit_logs')->where('id', $audit->id)->update([
            'after' => json_encode(['id' => $id, 'roles' => ['employee'], 'email' => 'private@example.test']),
        ]);
        $this->getJson('/api/v1/admin/audit-logs?action=staff.created')->assertOk()
            ->assertJsonPath('data.0.after.roles.0', 'employee')->assertJsonMissingPath('data.0.after.email');
        $this->actingAs($this->staff('admin'), 'web')->getJson('/api/v1/admin/staff/'.$id)->assertOk()->assertJsonPath('data.name', 'Jane Staff');
    }

    public function test_rejects_admin_roles_duplicates_and_invalid_passwords(): void
    {
        $this->actingAs($this->staff('manager'), 'web');
        $this->postJson('/api/v1/admin/staff', $this->payload(['roles' => ['admin']]))->assertUnprocessable();
        $this->postJson('/api/v1/admin/staff', $this->payload(['roles' => ['server', 'server']]))->assertUnprocessable();
        $this->postJson('/api/v1/admin/staff', $this->payload(['password' => 'short', 'password_confirmation' => 'short']))->assertUnprocessable();
        $this->postJson('/api/v1/admin/staff', $this->payload())->assertCreated();
        $this->postJson('/api/v1/admin/staff', $this->payload())->assertUnprocessable();
    }

    public function test_search_role_status_and_pagination_are_combined(): void
    {
        $this->actingAs($this->staff('admin'), 'web');
        for ($i = 1; $i <= 12; $i++) {
            $user = $this->staff('server');
            $user->forceFill([
                'name' => sprintf('Waiter %02d', $i), 'email' => "waiter{$i}@example.test", 'is_active' => $i !== 12,
            ])->save();
        }
        $this->getJson('/api/v1/admin/staff?search=Waiter&role=server&is_active=1&per_page=10&page=2')
            ->assertOk()->assertJsonPath('meta.total', 11)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Waiter 11')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/v1/admin/staff?search=Waiter&is_active=0')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Waiter 12');
        $this->getJson('/api/v1/admin/staff?search=0&role=server')
            ->assertOk()->assertJsonPath('meta.total', 10);
    }

    public function test_protects_admin_and_self_and_updates_operational_staff(): void
    {
        $manager = $this->staff('manager');
        $admin = $this->staff('admin');
        $employee = $this->staff('server');
        $this->actingAs($manager, 'web');
        $payload = $this->payload(); unset($payload['password'], $payload['password_confirmation']);
        $this->putJson('/api/v1/admin/staff/'.$manager->id, $payload)->assertForbidden();
        $this->putJson('/api/v1/admin/staff/'.$admin->id, $payload)->assertForbidden();
        $customRole = DB::table('roles')->insertGetId(['name' => 'custom', 'created_at' => now(), 'updated_at' => now()]);
        $customUser = $this->staff('server');
        DB::table('role_user')->insert(['user_id' => $customUser->id, 'role_id' => $customRole]);
        $this->getJson('/api/v1/admin/staff/'.$customUser->id)->assertOk()->assertJsonPath('data.editable', false);
        $this->putJson('/api/v1/admin/staff/'.$customUser->id, $payload)->assertForbidden();
        $this->putJson('/api/v1/admin/staff/'.$employee->id, $payload + ['password' => 'unsafe'])->assertUnprocessable();
        $this->putJson('/api/v1/admin/staff/'.$employee->id, $payload)->assertOk()->assertJsonPath('data.roles.1', 'server');
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'username' => 'jane']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff.updated', 'target_id' => (string) $employee->id]);
    }

    public function test_deactivation_requires_time_out_and_invalidates_old_sessions_even_after_reactivation(): void
    {
        $manager = $this->staff('manager');
        $employee = $this->staff('server');
        $session = DB::table('attendance_sessions')->insertGetId(['user_id' => $employee->id, 'work_date' => '2026-11-30', 'state' => 'active']);
        $payload = $this->payload(['is_active' => false]); unset($payload['password'], $payload['password_confirmation']);
        $this->actingAs($manager, 'web')->putJson('/api/v1/admin/staff/'.$employee->id, $payload)->assertStatus(409);
        DB::table('attendance_sessions')->where('id', $session)->update(['state' => 'completed']);
        $this->putJson('/api/v1/admin/staff/'.$employee->id, $payload)->assertOk();
        $payload['is_active'] = true;
        $this->putJson('/api/v1/admin/staff/'.$employee->id, $payload)->assertOk();
        $this->actingAs($employee, 'web')->withSession(['staff_session_version' => 0])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->actingAs($employee, 'web')->withSession(['staff_session_version' => 1])->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_only_admin_can_reset_password_and_existing_sessions_are_revoked(): void
    {
        $admin = $this->staff('admin');
        $admin->forceFill(['username' => 'admin', 'password' => Hash::make('admin-password-123')])->save();
        $employee = $this->staff('server');
        $employee->forceFill(['username' => 'server', 'password' => Hash::make('old-password-123')])->save();
        $payload = ['current_password' => 'admin-password-123', 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'];
        $this->postJson("/api/v1/admin/staff/{$employee->id}/password", $payload)->assertUnauthorized();
        $this->actingAs($this->staff('manager'), 'web')->postJson("/api/v1/admin/staff/{$employee->id}/password", $payload)->assertForbidden();
        $this->flushSession()->actingAs($employee, 'web')->postJson("/api/v1/admin/staff/{$employee->id}/password", $payload)->assertForbidden();
        $this->flushSession()->actingAs($admin, 'web')->postJson("/api/v1/admin/staff/{$employee->id}/password", array_replace($payload, ['current_password' => 'incorrect']))
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->postJson("/api/v1/admin/staff/{$employee->id}/password", array_replace($payload, ['password_confirmation' => 'different']))
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson("/api/v1/admin/staff/{$employee->id}/password", array_replace($payload, ['password' => str_repeat('x', 73), 'password_confirmation' => str_repeat('x', 73)]))
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertTrue(Hash::check('old-password-123', $employee->fresh()->password));
        $this->postJson("/api/v1/admin/staff/{$employee->id}/password", $payload)
            ->assertOk()->assertJsonPath('signed_out', false)->assertJsonMissingPath('password');
        $this->assertTrue(Hash::check('new-password-123', $employee->fresh()->password));
        $audit = DB::table('audit_logs')->where('action', 'staff.password_reset')->first();
        $this->assertSame((int) $admin->id, (int) $audit->actor_id);
        $this->assertSame((string) $employee->id, $audit->target_id);
        $this->assertStringNotContainsString('password', $audit->after);
        $this->assertStringNotContainsString('password', $audit->before ?? '');
        $this->getJson('/api/v1/admin/audit-logs?action=staff.password_reset')->assertOk()->assertJsonPath('data.0.after.id', $employee->id);
        $this->flushSession()->actingAs($employee, 'web')->withSession(['staff_session_version' => 0])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['username' => 'server', 'password' => 'old-password-123'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['username' => 'server', 'password' => 'new-password-123'])->assertOk();
    }

    public function test_admin_can_reset_admin_accounts_and_their_own_password_without_users_manage(): void
    {
        $admin = $this->staff('admin');
        $admin->forceFill(['username' => 'admin', 'password' => Hash::make('admin-password-123')])->save();
        $other = $this->staff('admin');
        $other->forceFill(['password' => Hash::make('other-password-123')])->save();
        DB::table('permission_role')->where('role_id', DB::table('roles')->where('name', 'admin')->value('id'))
            ->where('permission_id', DB::table('permissions')->where('name', 'users.manage')->value('id'))->delete();
        $this->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'admin-password-123'])->assertOk();
        $this->getJson('/api/v1/admin/staff')->assertOk();
        $this->postJson('/api/v1/admin/staff', $this->payload())->assertForbidden();
        $payload = ['current_password' => 'admin-password-123', 'password' => 'replacement-password', 'password_confirmation' => 'replacement-password'];
        $this->postJson("/api/v1/admin/staff/{$other->id}/password", $payload)->assertOk()->assertJsonPath('signed_out', false);
        $this->assertTrue(Hash::check('replacement-password', $other->fresh()->password));
        $this->postJson("/api/v1/admin/staff/{$admin->id}/password", $payload)->assertOk()->assertJsonPath('signed_out', true);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->flushSession()->actingAs($admin, 'web')->withSession(['staff_session_version' => 0])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'admin-password-123'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'replacement-password'])->assertOk();
    }

    public function test_admin_can_reset_inactive_accounts_but_not_deleted_accounts(): void
    {
        $admin = $this->staff('admin');
        $admin->forceFill(['password' => Hash::make('admin-password-123')])->save();
        $inactive = $this->staff('cashier');
        $inactive->forceFill(['is_active' => false])->save();
        $deleted = $this->staff('server');
        $deleted->delete();
        $payload = ['current_password' => 'admin-password-123', 'password' => 'replacement-password', 'password_confirmation' => 'replacement-password'];
        $this->actingAs($admin, 'web')->postJson("/api/v1/admin/staff/{$deleted->id}/password", $payload)->assertNotFound();
        $this->postJson("/api/v1/admin/staff/{$inactive->id}/password", $payload)->assertOk();
        $this->assertTrue(Hash::check('replacement-password', $inactive->fresh()->password));
        $this->assertFalse((bool) $inactive->fresh()->is_active);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'staff.password_reset')->count());
    }

    public function test_password_reset_attempts_are_rate_limited(): void
    {
        $admin = $this->staff('admin');
        $admin->forceFill(['password' => Hash::make('admin-password-123')])->save();
        $target = $this->staff('server');
        $payload = ['current_password' => 'incorrect', 'password' => 'replacement-password', 'password_confirmation' => 'replacement-password'];
        $this->actingAs($admin, 'web');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson("/api/v1/admin/staff/{$target->id}/password", $payload)->assertUnprocessable();
        }
        $this->postJson("/api/v1/admin/staff/{$target->id}/password", $payload)->assertTooManyRequests();
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'staff.password_reset')->count());
    }
}
