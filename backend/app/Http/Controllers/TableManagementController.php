<?php

namespace App\Http\Controllers;

use App\Services\MasterDataAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TableManagementController extends Controller
{
    public function zones(Request $request): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,100']]);
        return response()->json(MasterDataPage::response(DB::table('table_zones')->orderBy('sort_order')->orderBy('id')->paginate($data['per_page'] ?? 20)->withQueryString()));
    }

    public function createZone(Request $request, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->zoneData($request);
        $id = DB::transaction(function () use ($data, $request, $audit) {
            $id = DB::table('table_zones')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            $audit->record($request->user(), 'zone.created', 'table_zone', $id, null, $this->zone($id));
            return $id;
        });
        return response()->json(['data' => $this->zone($id)], 201);
    }

    public function updateZone(Request $request, int $zone, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->zoneData($request, $zone);
        DB::transaction(function () use ($data, $zone, $request, $audit) {
            $before = DB::table('table_zones')->where('id', $zone)->lockForUpdate()->first();
            abort_unless($before, 404);
            DB::table('table_zones')->where('id', $zone)->update($data + ['updated_at' => now()]);
            $audit->record($request->user(), 'zone.updated', 'table_zone', $zone, $before, $this->zone($zone));
        });
        return response()->json(['data' => $this->zone($zone)]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'zone_id' => ['sometimes', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'string', 'max:255'],
        ]);
        $query = DB::table('dining_tables')->whereNull('deleted_at');
        foreach (['zone_id', 'is_active'] as $field) {
            if (array_key_exists($field, $data)) {
                $query->where($field, $data[$field]);
            }
        }
        if (isset($data['search'])) {
            $query->where('name', 'like', '%'.$data['search'].'%');
        }
        return response()->json(MasterDataPage::response($query->orderBy('name')->orderBy('id')->paginate($data['per_page'] ?? 20)->withQueryString()));
    }

    public function show(int $table): JsonResponse
    {
        return response()->json(['data' => $this->table($table)]);
    }

    public function store(Request $request, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->tableData($request);
        $id = DB::transaction(function () use ($data, $request, $audit) {
            $id = DB::table('dining_tables')->insertGetId($data + [
                'availability_status' => 'available', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $audit->record($request->user(), 'table.created', 'dining_table', $id, null, $this->table($id));
            return $id;
        });
        return response()->json(['data' => $this->table($id)], 201);
    }

    public function update(Request $request, int $table, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->tableData($request, $table);
        DB::transaction(function () use ($data, $table, $request, $audit) {
            $before = DB::table('dining_tables')->where('id', $table)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($before, 404);
            DB::table('dining_tables')->where('id', $table)->update($data + ['updated_at' => now()]);
            $audit->record($request->user(), 'table.updated', 'dining_table', $table, $before, $this->table($table));
        });
        return response()->json(['data' => $this->table($table)]);
    }

    private function zoneData(Request $request, ?int $id = null): array
    {
        return $request->validate([
            'name' => [$id ? 'sometimes' : 'required', 'string', 'max:255', Rule::unique('table_zones')->ignore($id)],
            'sort_order' => ['sometimes', 'integer', 'between:-2147483648,2147483647'],
            'is_active' => ['sometimes', 'boolean'],
            'percentage_charge' => ['sometimes', 'decimal:0,4', 'between:0,100'],
        ]);
    }

    private function tableData(Request $request, ?int $id = null): array
    {
        return $request->validate([
            'name' => [$id ? 'sometimes' : 'required', 'string', 'max:255', Rule::unique('dining_tables')->ignore($id)],
            'zone_id' => [$id ? 'sometimes' : 'required', 'integer', Rule::exists('table_zones', 'id')],
            'capacity' => [$id ? 'sometimes' : 'required', 'integer', 'between:1,65535'],
            'is_active' => ['sometimes', 'boolean'],
            'availability_status' => ['prohibited'],
        ]);
    }

    private function zone(int $id): object
    {
        return DB::table('table_zones')->where('id', $id)->first() ?? abort(404);
    }

    private function table(int $id): object
    {
        return DB::table('dining_tables')->where('id', $id)->whereNull('deleted_at')->first() ?? abort(404);
    }
}
