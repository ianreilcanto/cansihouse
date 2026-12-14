<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Http\Requests\ResetStaffPasswordRequest;
use App\Rules\ValidPasswordBytes;
use App\Services\MasterDataAudit;
use App\Services\StaffPasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffManagementController extends Controller
{
    private const ASSIGNABLE_ROLES = ['manager', 'server', 'kitchen', 'bar', 'grilling', 'cashier'];

    public function roles(): JsonResponse
    {
        return response()->json(['data' => DB::table('roles')->whereIn('name', self::ASSIGNABLE_ROLES)->orderBy('name')->pluck('name')])
            ->header('Cache-Control', 'no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'role' => ['sometimes', Rule::in(self::ASSIGNABLE_ROLES)],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = DB::table('users')->whereNull('users.deleted_at')
            ->when(isset($filters['search']) && $filters['search'] !== '', function ($query) use ($filters) {
                $search = '%'.$filters['search'].'%';
                $query->where(fn ($q) => $q->where('users.name', 'like', $search)
                    ->orWhere('users.username', 'like', $search)
                    ->orWhere('users.email', 'like', $search)
                    ->orWhere('users.employee_identifier', 'like', $search));
            })
            ->when(array_key_exists('is_active', $filters), fn ($q) => $q->where('users.is_active', $filters['is_active']))
            ->when(isset($filters['role']), fn ($q) => $q->whereExists(function ($sub) use ($filters) {
                $sub->selectRaw('1')->from('role_user')->join('roles', 'roles.id', '=', 'role_user.role_id')
                    ->whereColumn('role_user.user_id', 'users.id')->where('roles.name', $filters['role']);
            }));
        $page = $query->select('users.id', 'users.name', 'users.username', 'users.email', 'users.employee_identifier', 'users.is_active')
            ->orderBy('users.name')->orderBy('users.id')->paginate($filters['per_page'] ?? 10)->withQueryString();
        $page->through(fn ($user) => $this->present($user, $request->user()->id));
        return response()->json(MasterDataPage::response($page))->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, int $user): JsonResponse
    {
        $record = DB::table('users')->select('id', 'name', 'username', 'email', 'employee_identifier', 'is_active')
            ->where('id', $user)->whereNull('deleted_at')->first();
        abort_unless($record, 404);
        return response()->json(['data' => $this->present($record, $request->user()->id)])->header('Cache-Control', 'no-store');
    }

    public function resetPassword(ResetStaffPasswordRequest $request, int $user, StaffPasswordReset $reset): JsonResponse
    {
        $data = $request->validated();
        $self = (int) $request->user()->id === $user;
        $reset->reset($request->user(), $user, $data['current_password'], $data['password']);
        if ($self) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        return response()->json(['message' => 'Password reset.', 'signed_out' => $self])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->validateStaff($request);
        $id = DB::transaction(function () use ($data, $request, $audit) {
            $user = User::create([
                'name' => $data['name'], 'username' => $data['username'], 'email' => $data['email'], 'password' => $data['password'],
            ]);
            $user->forceFill(['employee_identifier' => $data['employee_identifier'] ?? null, 'is_active' => $data['is_active']])->save();
            $this->assignRoles($user->id, $data['roles']);
            $audit->record($request->user(), 'staff.created', 'user', $user->id, null, [
                'id' => $user->id, 'is_active' => (bool) $user->is_active, 'roles' => $data['roles'],
            ]);
            return $user->id;
        });
        return $this->show($request, $id)->setStatusCode(201);
    }

    public function update(Request $request, int $user, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->validateStaff($request, $user);
        DB::transaction(function () use ($data, $request, $audit, $user) {
            $record = DB::table('users')->where('id', $user)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($record, 404);
            $roles = $this->roleNames($user);
            abort_if($user === (int) $request->user()->id || $roles->diff(self::ASSIGNABLE_ROLES)->isNotEmpty(), 403, 'This account cannot be edited here.');
            $deactivating = (bool) $record->is_active && ! (bool) $data['is_active'];
            if ($deactivating && DB::table('attendance_sessions')->where('user_id', $user)->where('state', 'active')->exists()) {
                abort(409, 'Staff must time out before the account can be deactivated.');
            }
            $before = ['id' => $user, 'is_active' => (bool) $record->is_active, 'roles' => $roles->all()];
            DB::table('users')->where('id', $user)->update([
                'name' => $data['name'], 'username' => $data['username'], 'email' => $data['email'],
                'employee_identifier' => $data['employee_identifier'] ?? null, 'is_active' => $data['is_active'],
                'staff_session_version' => (int) $record->staff_session_version + ($deactivating ? 1 : 0), 'updated_at' => now(),
            ]);
            $this->assignRoles($user, $data['roles']);
            $audit->record($request->user(), 'staff.updated', 'user', $user, $before, [
                'id' => $user, 'is_active' => (bool) $data['is_active'], 'roles' => $data['roles'],
            ]);
        });
        return $this->show($request, $user);
    }

    private function validateStaff(Request $request, ?int $id = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.-]+$/', Rule::unique('users', 'username')->ignore($id)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)],
            'employee_identifier' => ['nullable', 'string', 'max:255', Rule::unique('users', 'employee_identifier')->ignore($id)],
            'is_active' => ['required', 'boolean'],
            'roles' => ['required', 'array', 'min:1', 'max:6'],
            'roles.*' => ['required', 'string', 'distinct', Rule::in(self::ASSIGNABLE_ROLES), Rule::exists('roles', 'name')],
            'password' => $id === null ? ['required', 'string', 'min:12', 'confirmed', new ValidPasswordBytes] : ['prohibited'],
        ]);
    }

    private function roleNames(int $user): \Illuminate\Support\Collection
    {
        return DB::table('roles')->join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $user)->orderBy('roles.name')->pluck('roles.name');
    }

    private function assignRoles(int $user, array $roles): void
    {
        $roleIds = DB::table('roles')->whereIn('name', $roles)->orderBy('id')->lockForUpdate()->pluck('id');
        if ($roleIds->count() !== count($roles)) {
            throw ValidationException::withMessages(['roles' => ['One or more selected roles are no longer available.']]);
        }
        DB::table('role_user')->where('user_id', $user)->delete();
        foreach ($roleIds as $roleId) {
            DB::table('role_user')->insert(['user_id' => $user, 'role_id' => $roleId]);
        }
    }

    private function present(object $user, int $actor): array
    {
        $roles = $this->roleNames($user->id);
        return [
            'id' => $user->id, 'name' => $user->name, 'username' => $user->username,
            'email' => $user->email, 'employee_identifier' => $user->employee_identifier,
            'is_active' => (bool) $user->is_active, 'roles' => $roles,
            'editable' => (int) $user->id !== $actor && $roles->diff(self::ASSIGNABLE_ROLES)->isEmpty(),
        ];
    }
}
