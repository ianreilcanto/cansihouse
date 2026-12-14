<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StaffAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
    }

    public function test_staff_can_log_in_view_their_roles_and_log_out(): void
    {
        $this->seed();
        $user = User::factory()->create(['username' => 'admin', 'password' => 'initial-password']);
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('name', 'admin')->value('id'),
        ]);

        $this->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'initial-password'])
            ->assertOk()->assertJsonPath('data.username', 'admin')->assertJsonPath('data.roles.0', 'admin')
            ->assertJsonMissingPath('data.password');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.username', 'admin');
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_invalid_inactive_and_deleted_accounts_cannot_log_in(): void
    {
        User::factory()->create(['username' => 'inactive', 'password' => 'initial-password', 'is_active' => false]);
        $deleted = User::factory()->create(['username' => 'deleted', 'password' => 'initial-password']);
        $deleted->delete();

        foreach ([
            ['username' => 'inactive', 'password' => 'initial-password'],
            ['username' => 'deleted', 'password' => 'initial-password'],
            ['username' => 'missing', 'password' => 'wrong'],
        ] as $credentials) {
            $this->postJson('/api/v1/auth/login', $credentials)->assertUnprocessable();
        }
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_existing_session_is_rejected_when_user_is_deactivated(): void
    {
        $user = User::factory()->create(['username' => 'staff', 'password' => 'initial-password']);
        $this->postJson('/api/v1/auth/login', ['username' => 'staff', 'password' => 'initial-password'])->assertOk();
        $user->forceFill(['is_active' => false])->save();

        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_legacy_and_new_sessions_respect_session_version(): void
    {
        $user = User::factory()->create(['username' => 'staff', 'password' => 'initial-password']);
        $credentials = ['username' => 'staff', 'password' => 'initial-password'];
        $this->postJson('/api/v1/auth/login', $credentials)->assertOk()->assertSessionHas('staff_session_version', 0);
        $this->withSession(['staff_session_version' => null])->getJson('/api/v1/auth/me')
            ->assertOk()->assertSessionHas('staff_session_version', 0);

        $user->forceFill(['is_active' => false, 'staff_session_version' => 1])->save();
        $user->forceFill(['is_active' => true])->save();
        $this->withSession(['staff_session_version' => null])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', $credentials)->assertOk()->assertSessionHas('staff_session_version', 1);
        $this->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_staff_cannot_change_their_own_password(): void
    {
        $user = User::factory()->create(['username' => 'staff', 'password' => 'initial-password']);
        $this->postJson('/api/v1/auth/login', ['username' => 'staff', 'password' => 'initial-password'])->assertOk();
        $this->postJson('/api/v1/auth/password/change', [
            'current_password' => 'initial-password',
            'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password',
        ])->assertNotFound();
        $this->assertTrue(Hash::check('initial-password', $user->fresh()->password));
    }

    public function test_login_requires_a_first_party_session(): void
    {
        $this->withHeader('Origin', 'http://untrusted.example');
        $this->postJson('/api/v1/auth/login', ['username' => 'staff', 'password' => 'anything'])->assertForbidden();
    }

    public function test_login_accepts_the_configured_lan_frontend_origin(): void
    {
        config(['sanctum.stateful' => ['2.168.254.106:5173', '192.168.254.106:5173']]);
        $this->withHeader('Origin', 'http://2.168.254.106:5173');
        $this->seed();
        User::factory()->create(['username' => 'staff', 'password' => 'initial-password']);

        $this->postJson('/api/v1/auth/login', ['username' => 'staff', 'password' => 'initial-password'])->assertOk();

        $this->withHeader('Origin', 'http://192.168.254.106:5173');
        $this->postJson('/api/v1/auth/login', ['username' => 'staff', 'password' => 'initial-password'])->assertOk();
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['username' => 'missing', 'password' => 'wrong'])->assertUnprocessable();
        }
        $this->postJson('/api/v1/auth/login', ['username' => 'missing', 'password' => 'wrong'])->assertTooManyRequests();
    }

    public function test_invalid_username_and_oversized_password_are_rejected(): void
    {
        $this->postJson('/api/v1/auth/login', ['username' => ['staff'], 'password' => 'wrong'])
            ->assertUnprocessable()->assertJsonValidationErrors('username');
        $this->postJson('/api/v1/auth/login', ['username' => 'staff', 'password' => str_repeat("\xC3\xA9", 37)])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
    }
}
