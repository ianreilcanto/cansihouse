<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class AttendanceService
{
    public function timeIn(User $user): int
    {
        return DB::transaction(function () use ($user) {
            $this->lockActiveUser($user->id);
            $this->ensureCorrectionsSupported($user->id);

            if ($this->activeSessions($user->id)->exists()) {
                abort(409, 'You are already timed in.');
            }

            $timezone = DB::table('restaurant_settings')->value('timezone');
            if (! $timezone) {
                abort(503, 'Restaurant timezone is not configured.');
            }

            $now = CarbonImmutable::now('UTC');
            $sessionId = DB::table('attendance_sessions')->insertGetId([
                'user_id' => $user->id,
                'work_date' => $now->setTimezone($timezone)->toDateString(),
                'state' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->recordEvent($sessionId, $user->id, 'time_in', $now);

            return $sessionId;
        });
    }

    public function timeOut(User $user): int
    {
        return DB::transaction(function () use ($user) {
            $this->lockActiveUser($user->id);
            $this->ensureCorrectionsSupported($user->id);
            $sessions = $this->activeSessions($user->id)->lockForUpdate()->get();
            if ($sessions->count() !== 1) {
                abort(409, $sessions->isEmpty()
                    ? 'You are not timed in.'
                    : 'Attendance needs administrative attention.');
            }

            $session = $sessions->first();
            $this->ensureValidActiveSession($session->id);
            $now = CarbonImmutable::now('UTC');
            $this->recordEvent($session->id, $user->id, 'time_out', $now);
            DB::table('attendance_sessions')->where('id', $session->id)->update([
                'state' => 'completed',
                'version' => $session->version + 1,
                'updated_at' => $now,
            ]);

            return $session->id;
        });
    }

    public function lockActiveUser(int $userId): void
    {
        $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
        if (! $user || ! $user->is_active || $user->deleted_at !== null) {
            abort(401, 'Unauthenticated.');
        }
    }

    public function requiresAttendance(int $userId): bool
    {
        $roles = DB::table('roles')
            ->join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $userId)
            ->whereIn('roles.name', ['admin', 'manager', 'employee', 'server', 'cashier'])
            ->pluck('roles.name');

        return ! $roles->contains('admin') && $roles->isNotEmpty();
    }

    public function activeSessions(int $userId): Builder
    {
        return DB::table('attendance_sessions')->where('user_id', $userId)->where('state', 'active');
    }

    public function ensureCorrectionsSupported(int $userId): void
    {
        $hasCorrections = DB::table('attendance_corrections')
            ->join('attendance_sessions', 'attendance_corrections.session_id', '=', 'attendance_sessions.id')
            ->where('attendance_sessions.user_id', $userId)
            ->exists();
        if ($hasCorrections) {
            abort(409, 'Attendance corrections need administrative attention.');
        }
    }

    public function ensureValidActiveSession(int $sessionId): void
    {
        $events = DB::table('attendance_events')->where('session_id', $sessionId)->pluck('event_type');
        if ($events->count() !== 1 || $events->first() !== 'time_in') {
            abort(409, 'Attendance needs administrative attention.');
        }
    }

    private function recordEvent(int $sessionId, int $userId, string $event, CarbonImmutable $now): void
    {
        DB::table('attendance_events')->insert([
            'session_id' => $sessionId,
            'user_id' => $userId,
            'recorded_by' => $userId,
            'event_type' => $event,
            'recorded_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
    }
}
