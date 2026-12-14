<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Idempotency
{
    public function key(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[A-Za-z0-9._-]{8,128}$/', $key), 422, 'A valid Idempotency-Key is required.');
        return hash('sha256', $key);
    }

    public function replay(string $scope, string $operation, string $key, string $hash): ?array
    {
        $record = DB::table('idempotency_records')->where('caller_scope_key', $scope)->where('operation', $operation)
            ->where('idempotency_key_hash', $key)->lockForUpdate()->first();
        if (! $record) {
            return null;
        }
        abort_unless(hash_equals($record->request_hash, $hash), 409, 'Idempotency key was already used with a different request.');
        abort_unless($record->status === 'completed', 409, 'The previous request is still in progress.');
        return json_decode($record->response_body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function save(string $scope, string $operation, string $key, string $hash, int $status, array $response): void
    {
        DB::table('idempotency_records')->insert([
            'caller_scope_key' => $scope, 'operation' => $operation, 'idempotency_key_hash' => $key,
            'request_hash' => $hash, 'status' => 'completed', 'response_status' => $status,
            'response_body' => json_encode($response, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
