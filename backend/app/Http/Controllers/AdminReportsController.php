<?php

namespace App\Http\Controllers;

use App\Services\Money;
use App\Services\ReportRange;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminReportsController extends Controller
{
    public function sales(Request $request, ReportRange $ranges): JsonResponse
    {
        $range = $ranges->parse($request);
        $query = DB::table('payments')->join('bills', 'bills.id', '=', 'payments.bill_id')
            ->join('users', 'users.id', '=', 'payments.cashier_id')
            ->join('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
            ->where('payments.status', 'completed')->where('bills.status', 'completed')
            ->where('payments.paid_at', '>=', $range['start'])->where('payments.paid_at', '<', $range['end']);
        $totals = (clone $query)->selectRaw('bills.currency, COUNT(*) as transactions, SUM(payments.amount) as total')
            ->groupBy('bills.currency')->orderBy('bills.currency')->get();
        foreach ($totals as $total) {
            $total->total = Money::decimal(Money::cents($total->total));
        }
        $page = $query->select('payments.id', 'payments.paid_at', 'payments.amount', 'bills.bill_number',
            'bills.currency', 'users.name as cashier', 'payment_methods.name as method')
            ->orderByDesc('payments.paid_at')->orderByDesc('payments.id')->paginate(25);
        $page->getCollection()->transform(function ($row) {
            $row->paid_at = CarbonImmutable::parse($row->paid_at, 'UTC')->toISOString();
            return $row;
        });
        return $ranges->response($range, $page, ['totals' => $totals]);
    }

    public function orders(Request $request, ReportRange $ranges): JsonResponse
    {
        $range = $ranges->parse($request, ['status' => ['sometimes', 'required', Rule::in([
            'new', 'in_progress', 'ready_to_serve', 'served', 'bill_out', 'completed', 'cancelled',
        ])]]);
        $query = DB::table('orders')->join('dining_tables', 'dining_tables.id', '=', 'orders.dining_table_id')
            ->where('orders.created_at', '>=', $range['start'])->where('orders.created_at', '<', $range['end'])
            ->when(isset($range['filters']['status']), fn ($q) => $q->where('orders.status', $range['filters']['status']));
        $counts = (clone $query)->selectRaw('orders.status, COUNT(*) as count')
            ->groupBy('orders.status')->orderBy('orders.status')->get();
        $page = $query->select('orders.id', 'orders.order_number', 'orders.status', 'orders.currency',
            'orders.total', 'orders.created_at', 'dining_tables.name as table_name')
            ->orderByDesc('orders.created_at')->orderByDesc('orders.id')->paginate(25);
        $page->getCollection()->transform(function ($row) {
            $row->created_at = CarbonImmutable::parse($row->created_at, 'UTC')->toISOString();
            return $row;
        });
        return $ranges->response($range, $page, ['counts' => $counts]);
    }

    public function attendance(Request $request, ReportRange $ranges): JsonResponse
    {
        $range = $ranges->parse($request, [
            'employee' => ['sometimes', 'required', 'string', 'max:100'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'completed'])],
        ]);
        $query = DB::table('attendance_sessions')->join('users', 'users.id', '=', 'attendance_sessions.user_id')
            ->whereBetween('attendance_sessions.work_date', [$range['from'], $range['to']])
            ->when(isset($range['filters']['status']), fn ($q) => $q->where('attendance_sessions.state', $range['filters']['status']))
            ->when(isset($range['filters']['employee']), function ($q) use ($range) {
                $search = '%'.$range['filters']['employee'].'%';
                $q->where(function ($sub) use ($search) {
                    $sub->where('users.name', 'like', $search)->orWhere('users.username', 'like', $search);
                });
            });
        $page = $query->select('attendance_sessions.id', 'attendance_sessions.user_id', 'attendance_sessions.work_date',
            'attendance_sessions.state', 'users.name as employee', 'users.username')
            ->orderByDesc('attendance_sessions.work_date')->orderByDesc('attendance_sessions.id')->paginate(25);
        $ids = $page->getCollection()->pluck('id');
        $events = DB::table('attendance_events')->whereIn('session_id', $ids)->orderBy('id')->get()->groupBy('session_id');
        $corrected = DB::table('attendance_corrections')->whereIn('session_id', $ids)->pluck('session_id')->flip();
        $page->getCollection()->transform(function ($session) use ($events, $corrected) {
            $punches = $events->get($session->id, collect());
            $ins = $punches->where('event_type', 'time_in')->values();
            $outs = $punches->where('event_type', 'time_out')->values();
            $valid = ! $corrected->has($session->id) && $ins->count() === 1
                && $punches->count() === $ins->count() + $outs->count()
                && (($session->state === 'active' && $outs->isEmpty()) || ($session->state === 'completed' && $outs->count() === 1));
            $start = $ins->count() === 1 ? CarbonImmutable::parse($ins->first()->recorded_at, 'UTC') : null;
            $end = $outs->count() === 1 ? CarbonImmutable::parse($outs->first()->recorded_at, 'UTC') : null;
            $valid = $valid && $start && ($end ?? CarbonImmutable::now('UTC'))->greaterThanOrEqualTo($start);
            $session->time_in = $start?->toISOString();
            $session->time_out = $end?->toISOString();
            $session->needs_attention = ! $valid;
            $session->duration_seconds = $valid && $end ? (int) $start->diffInSeconds($end) : null;
            return $session;
        });
        return $ranges->response($range, $page);
    }
}
