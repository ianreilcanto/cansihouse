<?php

namespace App\Http\Controllers;

use App\Services\EscPosDocumentFormatter;
use App\Services\MasterDataAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StaffPrinterController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'context' => ['required', Rule::in(['waiter', 'cashier', 'kitchen', 'bar', 'grilling'])],
        ]);
        $this->authorizeContext($request, $data['context']);
        $printers = DB::table('staff_printer_configs')
            ->where('user_id', $request->user()->id)->where('role_context', $data['context'])
            ->orderBy('id')->get()->map(fn ($row) => $this->visible($row));

        return response()->json(['data' => $printers])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->validated($request);
        $this->authorizeContext($request, $data['context']);
        $exists = DB::table('staff_printer_configs')->where('user_id', $request->user()->id)
            ->where('role_context', $data['context'])->where('device_id', $data['device_id'])
            ->where('service_uuid', $data['service_uuid'])
            ->where('characteristic_uuid', $data['characteristic_uuid'])->exists();
        abort_if($exists, 409, 'This printer configuration already exists.');

        $id = DB::transaction(function () use ($request, $data, $audit) {
            $now = now();
            $id = DB::table('staff_printer_configs')->insertGetId([
                'user_id' => $request->user()->id,
                'role_context' => $data['context'],
                'name' => $data['name'],
                'device_id' => $data['device_id'],
                'device_name' => $data['device_name'],
                'service_uuid' => strtolower($data['service_uuid']),
                'characteristic_uuid' => strtolower($data['characteristic_uuid']),
                'is_enabled' => $data['is_enabled'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $audit->record($request->user(), 'staff_printer.created', 'staff_printer', $id, null,
                $this->visible(DB::table('staff_printer_configs')->where('id', $id)->first()));

            return $id;
        });

        return response()->json(['data' => $this->visible(DB::table('staff_printer_configs')->where('id', $id)->first())], 201);
    }

    public function update(Request $request, int $printer, MasterDataAudit $audit): JsonResponse
    {
        $row = $this->owned($request, $printer);
        $data = $this->validated($request, false);
        $this->authorizeContext($request, $row->role_context);
        $exists = DB::table('staff_printer_configs')->where('user_id', $request->user()->id)
            ->where('role_context', $row->role_context)->where('device_id', $data['device_id'])
            ->where('service_uuid', $data['service_uuid'])
            ->where('characteristic_uuid', $data['characteristic_uuid'])->where('id', '!=', $printer)->exists();
        abort_if($exists, 409, 'This printer configuration already exists.');

        DB::transaction(function () use ($request, $printer, $row, $data, $audit) {
            $before = $this->visible($row);
            DB::table('staff_printer_configs')->where('id', $printer)->update([
                'name' => $data['name'],
                'device_id' => $data['device_id'],
                'device_name' => $data['device_name'],
                'service_uuid' => strtolower($data['service_uuid']),
                'characteristic_uuid' => strtolower($data['characteristic_uuid']),
                'is_enabled' => $data['is_enabled'],
                'updated_at' => now(),
            ]);
            $after = $this->visible(DB::table('staff_printer_configs')->where('id', $printer)->first());
            $audit->record($request->user(), 'staff_printer.updated', 'staff_printer', $printer, $before, $after);
        });

        return response()->json(['data' => $this->visible(DB::table('staff_printer_configs')->where('id', $printer)->first())]);
    }

    public function destroy(Request $request, int $printer, MasterDataAudit $audit): JsonResponse
    {
        $row = $this->owned($request, $printer);
        $this->authorizeContext($request, $row->role_context);
        DB::transaction(function () use ($request, $printer, $row, $audit) {
            $before = $this->visible($row);
            DB::table('staff_printer_configs')->where('id', $printer)->delete();
            $audit->record($request->user(), 'staff_printer.deleted', 'staff_printer', $printer, $before, null);
        });

        return response()->json(['message' => 'Printer configuration removed.']);
    }

    public function test(Request $request, int $printer, EscPosDocumentFormatter $formatter): JsonResponse
    {
        $row = $this->owned($request, $printer);
        $this->authorizeContext($request, $row->role_context);

        return response()->json([
            'data' => [
                'document_base64' => base64_encode($formatter->formatDiagnostic($row->role_context, $row->name)),
                'printer' => $this->visible($row),
            ],
        ]);
    }

    public function testResult(Request $request, int $printer, MasterDataAudit $audit): JsonResponse
    {
        $row = $this->owned($request, $printer);
        $this->authorizeContext($request, $row->role_context);
        $data = $request->validate([
            'status' => ['required', Rule::in(['submitted', 'failed'])],
            'error' => ['required_if:status,failed', 'nullable', 'string', 'max:1000'],
        ]);
        $before = $this->visible($row);
        $now = now();
        DB::table('staff_printer_configs')->where('id', $printer)->update([
            'diagnostic_status' => $data['status'],
            'last_tested_at' => $now,
            'updated_at' => $now,
        ]);
        $after = $this->visible(DB::table('staff_printer_configs')->where('id', $printer)->first());
        $audit->record($request->user(), 'staff_printer.tested', 'staff_printer', $printer, $before,
            array_merge($after, ['result' => $data['status'], 'error' => $data['error'] ?? null]));

        return response()->json(['data' => $after]);
    }

    private function validated(Request $request, bool $includeContext = true): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:100', 'regex:/\S/'],
            'device_id' => ['required', 'string', 'max:200'],
            'device_name' => ['required', 'string', 'max:100', 'regex:/\S/'],
            'service_uuid' => ['required', 'string', 'max:36', 'regex:/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/'],
            'characteristic_uuid' => ['required', 'string', 'max:36', 'regex:/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/'],
            'is_enabled' => ['required', 'boolean'],
        ];
        if ($includeContext) {
            $rules['context'] = ['required', Rule::in(['waiter', 'cashier', 'kitchen', 'bar', 'grilling'])];
        }

        return $request->validate($rules);
    }

    private function owned(Request $request, int $printer): object
    {
        return DB::table('staff_printer_configs')
            ->where('id', $printer)->where('user_id', $request->user()->id)->first() ?? abort(404);
    }

    private function authorizeContext(Request $request, string $context): void
    {
        $allowed = match ($context) {
            'waiter' => $request->user()->can('manage-orders'),
            'cashier' => $request->user()->can('process-cash'),
            'kitchen' => $request->user()->can('station-kitchen'),
            'bar' => $request->user()->can('station-bar'),
            'grilling' => $request->user()->can('station-grilling'),
            default => false,
        };
        abort_unless($allowed, 403);
    }

    private function visible(object $row): array
    {
        return [
            'id' => $row->id,
            'context' => $row->role_context,
            'name' => $row->name,
            'device_id' => $row->device_id,
            'device_name' => $row->device_name,
            'service_uuid' => $row->service_uuid,
            'characteristic_uuid' => $row->characteristic_uuid,
            'is_enabled' => (bool) $row->is_enabled,
            'diagnostic_status' => $row->diagnostic_status,
            'last_tested_at' => $row->last_tested_at,
        ];
    }
}
