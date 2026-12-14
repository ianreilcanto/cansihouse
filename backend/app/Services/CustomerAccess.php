<?php

namespace App\Services;

use App\Http\Middleware\RequireOrderingEnabled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CustomerAccess
{
    public function current(Request $request): object
    {
        $token = $request->cookie('customer_access');
        abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token), 401, 'Scan the table QR code to begin.');
        $session = DB::table('customer_table_sessions as customer')
            ->join('dining_sessions as dining', 'dining.id', '=', 'customer.dining_session_id')
            ->join('dining_tables as tables', 'tables.id', '=', 'customer.dining_table_id')
            ->join('table_zones as zones', 'zones.id', '=', 'tables.zone_id')
            ->join('table_qr_codes as qr', 'qr.id', '=', 'customer.table_qr_code_id')
            ->where('customer.credential_hash', hash('sha256', $token))
            ->whereNull('customer.revoked_at')->whereNull('dining.ended_at')->whereNull('qr.revoked_at')
            ->when(Schema::hasColumn('dining_sessions', 'paid_at'), fn ($query) => $query->whereNull('dining.paid_at'))
            ->whereNull('tables.deleted_at')->where('tables.is_active', true)
            ->where(function ($query) { $query->whereNull('customer.expires_at')->orWhere('customer.expires_at', '>', now()); })
            ->select('customer.*', 'tables.name as table_name', 'tables.capacity', 'tables.availability_status', 'zones.name as zone_name')
            ->first();
        abort_unless($session, 401, 'Table access has ended. Scan the current QR code again.');
        return $session;
    }

    public function display(object $session): array
    {
        return [
            'table' => ['name' => $session->table_name, 'zone' => $session->zone_name,
                'capacity' => $session->capacity, 'status' => $session->availability_status],
            'reference' => $session->approval_reference,
            'ordering_enabled' => RequireOrderingEnabled::available(),
        ];
    }
}
