<?php

namespace App\Http\Controllers;

use App\Services\ReportRange;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditLogsController extends Controller
{
    public function index(Request $request, ReportRange $ranges): JsonResponse
    {
        $range = $ranges->parse($request, [
            'action' => ['sometimes', 'required', 'string', 'max:100'],
            'target_type' => ['sometimes', 'required', 'string', 'max:100'],
        ]);
        $query = DB::table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.actor_id')
            ->where('audit_logs.created_at', '>=', $range['start'])->where('audit_logs.created_at', '<', $range['end'])
            ->when(isset($range['filters']['action']), fn ($q) => $q->where('audit_logs.action', $range['filters']['action']))
            ->when(isset($range['filters']['target_type']), fn ($q) => $q->where('audit_logs.target_type', $range['filters']['target_type']));
        $page = $query->select('audit_logs.id', 'audit_logs.action', 'audit_logs.target_type', 'audit_logs.target_id',
            'audit_logs.created_at', 'audit_logs.before', 'audit_logs.after', 'users.name as actor')
            ->orderByDesc('audit_logs.created_at')->orderByDesc('audit_logs.id')->paginate(25);
        $page->getCollection()->transform(function ($row) {
            $row->created_at = CarbonImmutable::parse($row->created_at, 'UTC')->toISOString();
            $fields = match ($row->action) {
                'item.created', 'item.updated', 'item.archived' => ['id', 'category_id', 'name', 'code', 'price', 'destination', 'sort_order', 'is_active', 'is_available', 'is_featured', 'deleted_at'],
                'category.created', 'category.updated', 'category.archived' => ['id', 'parent_id', 'name', 'slug', 'sort_order', 'is_active', 'is_visible', 'deleted_at'],
                'zone.created', 'zone.updated' => ['id', 'name', 'sort_order', 'is_active'],
                'table.created', 'table.updated' => ['id', 'name', 'zone_id', 'capacity', 'is_active', 'availability_status'],
                'printer.created', 'printer.updated', 'printer.tested' => ['id', 'station', 'name', 'connection_type', 'is_enabled', 'diagnostic_status'],
                'staff.created', 'staff.updated' => ['id', 'is_active', 'roles'],
                'staff.password_reset' => ['id'],
                'modifier_group.created', 'modifier_group.updated', 'modifier_group.archived' => ['id', 'name', 'min_selections', 'max_selections', 'is_active', 'sort_order', 'options', 'price_adjustment', 'deleted_at'],
                'schedule.updated' => ['id', 'category_id', 'menu_item_id', 'weekday', 'start_time', 'end_time', 'start_date', 'end_date', 'outside_window_display'],
                'modifier_groups.assigned' => [],
                'discount.approve', 'discount.reject' => ['discount', 'total', 'request_status', 'request_id'],
                'payment.cash.completed' => ['payment_id', 'receipt_id'],
                'order_item.cancelled' => ['item_id', 'status', 'subtotal', 'reason'],
                'dining_session.opened', 'dining_session.ended' => ['id', 'dining_table_id', 'table_id', 'opened_at', 'ended_at', 'opened_by', 'ended_by'],
                'table_qr.issued' => ['table_id'],
                default => null,
            };
            foreach (['before', 'after'] as $side) {
                $row->$side = $fields === null || $row->$side === null ? null
                    : $this->safeSnapshot(json_decode($row->$side, true, 512, JSON_THROW_ON_ERROR), $fields, $row->action === 'modifier_groups.assigned');
            }

            return $row;
        });

        return $ranges->response($range, $page);
    }

    private function safeSnapshot(mixed $value, array $fields, bool $numericList = false): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        if (array_is_list($value)) {
            return $numericList
                ? array_values(array_filter($value, 'is_int'))
                : array_values(array_map(fn ($item) => $this->safeSnapshot($item, $fields),
                    array_filter($value, 'is_array')));
        }
        $safe = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $value)) {
                if ($field === 'options' && is_array($value[$field])) {
                    $safe[$field] = $this->safeSnapshot($value[$field], $fields);
                } elseif ($field === 'roles' && is_array($value[$field])) {
                    $safe[$field] = array_values(array_intersect($value[$field], ['manager', 'employee', 'server', 'kitchen', 'bar', 'grilling', 'cashier']));
                } elseif (is_scalar($value[$field]) || $value[$field] === null) {
                    $safe[$field] = $value[$field];
                }
            }
        }

        return $safe;
    }
}
