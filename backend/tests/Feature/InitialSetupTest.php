<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InitialSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeding_is_repeatable_and_preserves_existing_settings(): void
    {
        $this->seed();
        DB::table('restaurant_settings')->update(['name' => 'Updated restaurant']);
        $this->seed();

        $this->assertSame(7, DB::table('roles')->count());
        $this->assertSame(1, DB::table('restaurant_settings')->count());
        $this->assertDatabaseHas('restaurant_settings', [
            'name' => 'Updated restaurant', 'currency' => 'PHP', 'timezone' => 'Asia/Manila',
        ]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_admin_command_creates_a_hashed_password_and_assigns_the_admin_role(): void
    {
        $this->seed();

        $this->artisan('app:create-admin')
            ->expectsQuestion('Administrator username', 'admin')
            ->expectsQuestion('Administrator email', 'admin@example.test')
            ->expectsQuestion('Administrator password (at least 12 characters)', 'test-password-123')
            ->expectsQuestion('Confirm administrator password', 'test-password-123')
            ->assertExitCode(0);

        $user = User::where('username', 'admin')->firstOrFail();
        $this->assertTrue(Hash::check('test-password-123', $user->password));
        $this->assertNotSame('test-password-123', $user->password);
        $this->assertDatabaseHas('role_user', [
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('name', 'admin')->value('id'),
        ]);
    }

    public function test_admin_command_rejects_mismatched_passwords_without_creating_a_user(): void
    {
        $this->seed();

        $this->artisan('app:create-admin')
            ->expectsQuestion('Administrator username', 'admin')
            ->expectsQuestion('Administrator email', 'admin@example.test')
            ->expectsQuestion('Administrator password (at least 12 characters)', 'test-password-123')
            ->expectsQuestion('Confirm administrator password', 'different-password')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }
}
