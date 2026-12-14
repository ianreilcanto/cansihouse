<?php

namespace App\Http\Controllers;

use App\Services\AttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    public function timeIn(Request $request, AttendanceService $attendance): JsonResponse
    {
        $id = $attendance->timeIn($request->user());

        return response()->json(['data' => $this->sessionData($id, $request->user()->id)], 201);
    }

    public function timeOut(Request $request, AttendanceService $attendance): JsonResponse
    {
        $id = $attendance->timeOut($request->user());

        return response()->json(['data' => $this->sessionData($id, $request->user()->id)]);
    }

    public function me(Request $request, AttendanceService $attendance): JsonResponse
    {
        $attendance->ensureCorrectionsSupported($request->user()->id);
        $sessions = DB::table('attendance_sessions')->where('user_id', $request->user()->id)
            ->orderByDesc('id')->paginate(20);
        $data = $sessions->getCollection()->map(fn ($session) => $this->formatSession($session));

        return response()->json([
            'data' => $data,
            'links' => ['first' => $sessions->url(1), 'last' => $sessions->url($sessions->lastPage()),
                'prev' => $sessions->previousPageUrl(), 'next' => $sessions->nextPageUrl()],
            'meta' => ['current_page' => $sessions->currentPage(), 'last_page' => $sessions->lastPage(),
                'per_page' => $sessions->perPage(), 'total' => $sessions->total()],
        ]);
    }

    private function sessionData(int $id, int $userId): array
    {
        $session = DB::table('attendance_sessions')->where('id', $id)->where('user_id', $userId)->first();
        if (! $session) {
            abort(404);
        }

        return $this->formatSession($session);
    }

    private function formatSession(object $session): array
    {
        $events = DB::table('attendance_events')->where('session_id', $session->id)->orderBy('id')->get();
        $ins = $events->where('event_type', 'time_in')->values();
        $outs = $events->where('event_type', 'time_out')->values();
        if ($ins->count() !== 1 || $events->count() !== $ins->count() + $outs->count()
            || ($session->state === 'active' && $outs->isNotEmpty())
            || ($session->state === 'completed' && $outs->count() !== 1)
            || ! in_array($session->state, ['active', 'completed'], true)) {
            abort(409, 'Attendance needs administrative attention.');
        }

        $start = CarbonImmutable::parse($ins->first()->recorded_at, 'UTC');
        $end = $outs->isEmpty() ? null : CarbonImmutable::parse($outs->first()->recorded_at, 'UTC');
        $effectiveEnd = $end ?? CarbonImmutable::now('UTC');
        if ($effectiveEnd->lessThan($start)) {
            abort(409, 'Attendance needs administrative attention.');
        }

        return [
            'id' => $session->id,
            'work_date' => $session->work_date,
            'status' => $session->state,
            'time_in' => $start->toISOString(),
            'time_out' => $end?->toISOString(),
            'duration_seconds' => $end ? (int) $start->diffInSeconds($end) : null,
            'elapsed_seconds' => $end ? null : (int) $start->diffInSeconds($effectiveEnd),
        ];
    }
}
