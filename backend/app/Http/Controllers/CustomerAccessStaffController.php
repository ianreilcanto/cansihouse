<?php

namespace App\Http\Controllers;

use App\Services\MasterDataAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerAccessStaffController extends Controller
{
    public function tables(): JsonResponse
    {
        $tables = DB::table('dining_tables')->join('table_zones', 'dining_tables.zone_id', '=', 'table_zones.id')
            ->whereNull('dining_tables.deleted_at')
            ->where(function ($query) {
                $query->where('dining_tables.is_active', true)->orWhereExists(function ($session) {
                    $session->selectRaw('1')->from('dining_sessions')
                        ->whereColumn('dining_sessions.dining_table_id', 'dining_tables.id')->whereNull('dining_sessions.ended_at');
                });
            })
            ->select('dining_tables.id', 'dining_tables.name', 'dining_tables.capacity', 'dining_tables.is_active', 'table_zones.name as zone')
            ->orderBy('dining_tables.name')->get();
        foreach ($tables as $table) {
            $table->session = DB::table('dining_sessions')->where('dining_table_id', $table->id)->whereNull('ended_at')->first();
        }
        return response()->json(['data' => $tables]);
    }

    public function open(Request $request, int $table, MasterDataAudit $audit): JsonResponse
    {
        $id = DB::transaction(function () use ($request, $table, $audit) {
            $row = $this->lockTable($table);
            abort_unless($row->is_active && $row->deleted_at === null, 409, 'Table is inactive.');
            abort_unless($row->availability_status === 'available', 409, 'Table is not available.');
            abort_if(DB::table('orders')->where('dining_table_id', $table)
                ->whereNotIn('status', ['completed', 'cancelled'])->exists(), 409, 'An unfinished order prevents opening this table.');
            abort_if(DB::table('dining_sessions')->where('dining_table_id', $table)->whereNull('ended_at')->exists(), 409, 'A dining session is already open.');
            abort_unless(DB::table('table_qr_codes')->where('dining_table_id', $table)->whereNull('revoked_at')->exists(), 409, 'A table QR code must be issued first.');
            $id = DB::table('dining_sessions')->insertGetId([
                'dining_table_id' => $table, 'opened_by' => $request->user()->id, 'opened_at' => now(),
            ]);
            $audit->record($request->user(), 'dining_session.opened', 'dining_session', $id, null, ['table_id' => $table]);
            return $id;
        });
        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function end(Request $request, int $table, MasterDataAudit $audit): JsonResponse
    {
        DB::transaction(function () use ($request, $table, $audit) {
            $this->lockTable($table);
            $session = DB::table('dining_sessions')->where('dining_table_id', $table)->whereNull('ended_at')->lockForUpdate()->first();
            abort_unless($session, 404, 'No open dining session.');
            abort_if(DB::table('orders')->where('dining_table_id', $table)
                ->whereNotIn('status', ['completed', 'cancelled'])->exists(), 409, 'An unfinished order prevents closing this session.');
            DB::table('dining_sessions')->where('id', $session->id)->update(['ended_at' => now(), 'ended_by' => $request->user()->id]);
            DB::table('customer_table_sessions')->where('dining_session_id', $session->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $audit->record($request->user(), 'dining_session.ended', 'dining_session', $session->id, $session, ['table_id' => $table]);
        });
        return response()->json(['message' => 'Dining session ended.']);
    }

    public function issueQr(Request $request, int $table, MasterDataAudit $audit): JsonResponse
    {
        $token = bin2hex(random_bytes(32));
        $id = DB::transaction(function () use ($request, $table, $token, $audit) {
            $row = $this->lockTable($table);
            abort_unless($row->is_active && $row->deleted_at === null, 409, 'Table is inactive.');
            DB::table('table_qr_codes')->where('dining_table_id', $table)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoked_by' => $request->user()->id]);
            $id = DB::table('table_qr_codes')->insertGetId([
                'dining_table_id' => $table, 'token_hash' => hash('sha256', $token),
                'generated_at' => now(), 'created_by' => $request->user()->id,
            ]);
            $audit->record($request->user(), 'table_qr.issued', 'table_qr_code', $id, null, ['table_id' => $table]);
            return $id;
        });
        return response()->json(['data' => ['id' => $id, 'token' => $token]], 201)->header('Cache-Control', 'no-store');
    }

    private function lockTable(int $id): object
    {
        return DB::table('dining_tables')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
    }
}
