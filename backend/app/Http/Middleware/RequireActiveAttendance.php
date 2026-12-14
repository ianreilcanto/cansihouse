<?php

namespace App\Http\Middleware;

use App\Services\AttendanceService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RequireActiveAttendance
{
    public function __construct(private AttendanceService $attendance) {}

    public function handle(Request $request, Closure $next): Response
    {
        DB::beginTransaction();
        try {
            $userId = $request->user()->id;
            $this->attendance->lockActiveUser($userId);
            if ($this->attendance->requiresAttendance($userId)) {
                $this->attendance->ensureCorrectionsSupported($userId);
                $sessions = $this->attendance->activeSessions($userId)->get();
                $count = $sessions->count();
                if ($count !== 1) {
                    DB::rollBack();

                    return response()->json([
                        'code' => $count === 0 ? 'attendance_required' : 'attendance_state_invalid',
                        'message' => $count === 0 ? 'Time in before performing this action.' : 'Attendance needs administrative attention.',
                    ], $count === 0 ? 403 : 409);
                }
                $this->attendance->ensureValidActiveSession($sessions->first()->id);
            }

            $response = $next($request);
            if ($response->getStatusCode() >= 400) {
                DB::rollBack();
            } else {
                DB::commit();
            }

            return $response;
        } catch (Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }
    }
}
