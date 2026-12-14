<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureActiveStaff;
use App\Http\Middleware\RequireActiveAttendance;
use App\Http\Middleware\RequireStaffSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AttendanceEnforcementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->seed();
        Route::middleware(['api', RequireStaffSession::class, 'auth:web', EnsureActiveStaff::class, RequireActiveAttendance::class])
            ->post('/api/test-operational-change', function () {
                DB::table('audit_logs')->insert([
                    'action' => 'test', 'target_type' => 'test', 'target_id' => '1', 'created_at' => now(),
                ]);

                return response()->json(['ok' => true]);
            });
        Route::middleware(['api', RequireStaffSession::class, 'auth:web', EnsureActiveStaff::class, RequireActiveAttendance::class])
            ->post('/api/test-failed-change', function () {
                DB::table('audit_logs')->insert([
                    'action' => 'failed_test', 'target_type' => 'test', 'target_id' => '1', 'created_at' => now(),
                ]);

                return response()->json(['message' => 'Failed.'], 422);
            });
    }

    private function userWithRoles(array $roles): User
    {
        $user = User::factory()->create();
        foreach (DB::table('roles')->whereIn('name', $roles)->pluck('id') as $id) {
            DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $id]);
        }
        $this->actingAs($user, 'web');

        return $user;
    }

    public function test_punches_gate_operational_changes_and_preserve_own_history(): void
    {
        $user = $this->userWithRoles(['server']);
        CarbonImmutable::setTestNow('2026-11-30 17:00:00 UTC');
        try {
            $this->postJson('/api/test-operational-change')->assertForbidden()->assertJsonPath('code', 'attendance_required');
            $this->postJson('/api/v1/attendance/time-in')->assertCreated()
                ->assertJsonPath('data.work_date', '2026-12-01')
                ->assertJsonPath('data.status', 'active')->assertJsonPath('data.duration_seconds', null);
            $this->postJson('/api/v1/attendance/time-in')->assertStatus(409);
            $this->postJson('/api/test-operational-change')->assertOk();
            CarbonImmutable::setTestNow('2026-11-30 18:00:00 UTC');
            $this->postJson('/api/v1/attendance/time-out')->assertOk()
                ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.duration_seconds', 3600);
            $this->postJson('/api/v1/attendance/time-out')->assertStatus(409);
            $this->postJson('/api/test-operational-change')->assertForbidden();
            $this->getJson('/api/v1/attendance/me')->assertOk()->assertJsonCount(1, 'data');
            $this->assertSame(2, DB::table('attendance_events')->where('user_id', $user->id)->count());
            $this->assertSame(1, DB::table('audit_logs')->where('action', 'test')->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_admin_is_exempt_even_with_restricted_roles_but_other_restricted_roles_require_attendance(): void
    {
        foreach (['manager', 'server', 'cashier'] as $role) {
            $this->userWithRoles([$role]);
            $this->postJson('/api/test-operational-change')->assertForbidden();
        }
        $this->userWithRoles(['manager', 'cashier']);
        $this->postJson('/api/test-operational-change')->assertForbidden();
        foreach (['manager', 'server', 'cashier'] as $role) {
            $this->userWithRoles(['admin', $role]);
            $this->postJson('/api/test-operational-change')->assertOk();
        }
        foreach (['admin', 'kitchen', 'bar', 'grilling'] as $role) {
            $this->userWithRoles([$role]);
            $this->postJson('/api/test-operational-change')->assertOk();
        }
    }

    public function test_off_duty_manager_keeps_administrative_access(): void
    {
        $this->userWithRoles(['manager']);
        $this->postJson('/api/v1/admin/menu/categories', ['name' => 'Food', 'slug' => 'food'])->assertCreated();
        $this->postJson('/api/test-operational-change')->assertForbidden();
        $this->getJson('/api/v1/attendance/me')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_admin_attendance_exemption_does_not_grant_order_permissions(): void
    {
        config(['ordering.enabled' => true]);
        $this->userWithRoles(['admin']);
        $this->getJson('/api/v1/staff/orders')->assertForbidden();
    }

    public function test_existing_corrections_block_punches_and_restricted_actions_until_supported(): void
    {
        $user = $this->userWithRoles(['server']);
        $session = $this->postJson('/api/v1/attendance/time-in')->assertCreated()->json('data.id');
        DB::table('attendance_corrections')->insert([
            'session_id' => $session, 'actor_id' => $user->id,
            'original_values' => '{}', 'corrected_values' => '{}', 'reason' => 'Correction',
            'occurred_at' => now(),
        ]);
        $this->postJson('/api/test-operational-change')->assertStatus(409);
        $this->postJson('/api/v1/attendance/time-out')->assertStatus(409);
        $this->getJson('/api/v1/attendance/me')->assertStatus(409);
    }

    public function test_invalid_active_session_is_rejected_and_failed_operations_roll_back(): void
    {
        $user = $this->userWithRoles(['cashier']);
        $session = $this->postJson('/api/v1/attendance/time-in')->assertCreated()->json('data.id');
        $this->postJson('/api/test-failed-change')->assertUnprocessable();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'failed_test']);
        DB::table('attendance_events')->where('session_id', $session)->delete();
        $this->postJson('/api/test-operational-change')->assertStatus(409);
        $this->postJson('/api/v1/attendance/time-out')->assertStatus(409);
        $this->assertSame('active', DB::table('attendance_sessions')->where('user_id', $user->id)->value('state'));
    }

    public function test_attendance_history_is_limited_to_the_signed_in_user(): void
    {
        $this->userWithRoles(['server']);
        $this->postJson('/api/v1/attendance/time-in')->assertCreated();
        $this->userWithRoles(['server']);
        $this->getJson('/api/v1/attendance/me')->assertOk()->assertJsonCount(0, 'data');
    }
}
