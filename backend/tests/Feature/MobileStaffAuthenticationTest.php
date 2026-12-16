<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MobileStaffAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_can_issue_use_and_revoke_an_android_token(): void
    {
        $this->seed();
        $user = User::factory()->create(['username' => 'cashier', 'password' => 'initial-password']);
        $this->assignRole($user, 'cashier');

        $response = $this->postJson('/api/v1/auth/mobile-login', [
            'username' => 'cashier',
            'password' => 'initial-password',
        ])->assertOk()->assertJsonPath('data.username', 'cashier')->assertJsonPath('data.roles.0', 'cashier');

        $token = $response->json('token');
        $this->withToken($token)->getJson('/api/v1/auth/mobile-me')
            ->assertOk()->assertJsonPath('data.username', 'cashier');
        config(['ordering.enabled' => true]);
        $this->withToken($token)->getJson('/api/v1/cashier/order-tables')->assertOk();
        $this->postJson('/api/v1/auth/mobile-logout', [], ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->withToken($token)->getJson('/api/v1/auth/mobile-me')->assertUnauthorized();
    }

    public function test_android_login_rejects_staff_without_a_waiter_or_cashier_role(): void
    {
        $this->seed();
        $user = User::factory()->create(['username' => 'admin', 'password' => 'initial-password']);
        $this->assignRole($user, 'admin');

        $this->postJson('/api/v1/auth/mobile-login', [
            'username' => 'admin',
            'password' => 'initial-password',
        ])->assertForbidden();
    }

    public function test_android_tokens_stop_working_after_staff_session_version_changes(): void
    {
        $this->seed();
        $user = User::factory()->create(['username' => 'server', 'password' => 'initial-password']);
        $this->assignRole($user, 'server');
        $token = $this->postJson('/api/v1/auth/mobile-login', [
            'username' => 'server',
            'password' => 'initial-password',
        ])->assertOk()->json('token');

        $user->forceFill(['staff_session_version' => 1])->save();

        $this->withToken($token)->getJson('/api/v1/auth/mobile-me')->assertUnauthorized();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);
    }

    private function assignRole(User $user, string $role): void
    {
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('name', $role)->value('id'),
        ]);
    }
}
