<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StaffPasswordReset
{
    public function reset(User $actor, int $targetId, string $currentPassword, string $password): void
    {
        DB::transaction(function () use ($actor, $targetId, $currentPassword, $password) {
            $users = User::whereIn('id', [$actor->id, $targetId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $admin = $users->get($actor->id);
            $target = $users->get($targetId);
            abort_unless($admin && $admin->is_active && DB::table('role_user')
                ->join('roles', 'roles.id', '=', 'role_user.role_id')
                ->where('role_user.user_id', $actor->id)->where('roles.name', 'admin')->exists(), 403);
            abort_unless($target, 404);
            if (! Hash::check($currentPassword, $admin->password)) {
                throw ValidationException::withMessages(['current_password' => ['Your current password is incorrect.']]);
            }
            $target->forceFill([
                'password' => Hash::make($password),
                'remember_token' => Str::random(60),
                'staff_session_version' => (int) $target->staff_session_version + 1,
            ])->save();
            app(MasterDataAudit::class)->record($admin, 'staff.password_reset', 'user', $targetId, null, ['id' => $targetId]);
        });
    }
}
