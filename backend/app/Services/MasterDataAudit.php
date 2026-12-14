<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class MasterDataAudit
{
    public function record(User $actor, string $action, string $type, int $id, mixed $before, mixed $after): void
    {
        DB::table('audit_logs')->insert([
            'actor_id' => $actor->id,
            'action' => $action,
            'target_type' => $type,
            'target_id' => (string) $id,
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
