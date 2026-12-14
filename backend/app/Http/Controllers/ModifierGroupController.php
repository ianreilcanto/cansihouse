<?php

namespace App\Http\Controllers;

use App\Services\MasterDataAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ModifierGroupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,100']]);
        $page = DB::table('modifier_groups')->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')
            ->paginate($data['per_page'] ?? 20)->withQueryString();
        $page->through(fn ($group) => $this->group($group->id));
        return response()->json(MasterDataPage::response($page));
    }

    public function show(int $group): JsonResponse
    {
        return response()->json(['data' => $this->group($group)]);
    }

    public function store(Request $request, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->validated($request);
        $id = DB::transaction(function () use ($data, $request, $audit) {
            $options = $data['options'] ?? [];
            unset($data['options']);
            $id = DB::table('modifier_groups')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            $this->saveOptions($id, $options);
            $audit->record($request->user(), 'modifier_group.created', 'modifier_group', $id, null, $this->group($id));
            return $id;
        });
        return response()->json(['data' => $this->group($id)], 201);
    }

    public function update(Request $request, int $group, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->validated($request, true);
        DB::transaction(function () use ($data, $group, $request, $audit) {
            $locked = DB::table('modifier_groups')->where('id', $group)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($locked, 404);
            $before = $this->group($group);
            $min = $data['min_selections'] ?? $locked->min_selections;
            $max = $data['max_selections'] ?? $locked->max_selections;
            if ($min > $max) {
                throw ValidationException::withMessages(['min_selections' => ['Minimum cannot exceed maximum.']]);
            }
            $options = $data['options'] ?? null;
            unset($data['options']);
            DB::table('modifier_groups')->where('id', $group)->update($data + ['updated_at' => now()]);
            if ($options !== null) {
                $this->saveOptions($group, $options);
            }
            $audit->record($request->user(), 'modifier_group.updated', 'modifier_group', $group, $before, $this->group($group));
        });
        return response()->json(['data' => $this->group($group)]);
    }

    public function archive(Request $request, int $group, MasterDataAudit $audit): JsonResponse
    {
        DB::transaction(function () use ($request, $group, $audit) {
            $locked = DB::table('modifier_groups')->where('id', $group)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($locked, 404);
            $before = $this->group($group);
            DB::table('modifier_groups')->where('id', $group)->update(['deleted_at' => now(), 'updated_at' => now()]);
            $audit->record($request->user(), 'modifier_group.archived', 'modifier_group', $group, $before, null);
        });
        return response()->json(['message' => 'Modifier group archived.']);
    }

    public function assignments(string $ownerType, int $owner): JsonResponse
    {
        [$table, $key] = $this->owner($ownerType, $owner);
        return response()->json(['data' => DB::table($table)->where($key, $owner)->pluck('modifier_group_id')]);
    }

    public function replaceAssignments(Request $request, string $ownerType, int $owner, MasterDataAudit $audit): JsonResponse
    {
        $data = $request->validate([
            'group_ids' => ['present', 'array', 'max:100'],
            'group_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        DB::transaction(function () use ($data, $request, $ownerType, $owner, $audit) {
            [$table, $key] = $this->owner($ownerType, $owner, true);
            $groups = DB::table('modifier_groups')->whereIn('id', $data['group_ids'])
                ->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->pluck('id');
            if ($groups->count() !== count($data['group_ids'])) {
                throw ValidationException::withMessages(['group_ids' => ['One or more modifier groups are unavailable.']]);
            }
            $before = DB::table($table)->where($key, $owner)->pluck('modifier_group_id');
            DB::table($table)->where($key, $owner)->delete();
            foreach ($groups as $id) {
                DB::table($table)->insert([$key => $owner, 'modifier_group_id' => $id]);
            }
            $audit->record($request->user(), 'modifier_groups.assigned', $ownerType, $owner, $before, $groups);
        });
        return $this->assignments($ownerType, $owner);
    }

    private function validated(Request $request, bool $update = false): array
    {
        $required = $update ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'min_selections' => [$required, 'integer', 'between:0,65535'],
            'max_selections' => [$required, 'integer', 'between:1,65535'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'between:-2147483648,2147483647'],
            'options' => ['sometimes', 'array', 'max:100'],
            'options.*.id' => ['sometimes', 'integer', 'distinct'],
            'options.*.name' => ['required', 'string', 'max:255'],
            'options.*.price_adjustment' => ['required', 'string', 'regex:/^-?(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/'],
            'options.*.is_active' => ['sometimes', 'boolean'],
            'options.*.sort_order' => ['sometimes', 'integer', 'between:-2147483648,2147483647'],
        ]);
        if (! $update && $data['min_selections'] > $data['max_selections']) {
            throw ValidationException::withMessages(['min_selections' => ['Minimum cannot exceed maximum.']]);
        }
        return $data;
    }

    private function saveOptions(int $group, array $options): void
    {
        $existing = DB::table('modifier_options')->where('modifier_group_id', $group)->whereNull('deleted_at')->lockForUpdate()->get()->keyBy('id');
        $keep = [];
        foreach ($options as $option) {
            $id = $option['id'] ?? null;
            unset($option['id']);
            if ($id !== null) {
                if (! $existing->has($id)) {
                    throw ValidationException::withMessages(['options' => ['An option does not belong to this group.']]);
                }
                DB::table('modifier_options')->where('id', $id)->update($option + ['updated_at' => now()]);
            } else {
                $id = DB::table('modifier_options')->insertGetId($option + [
                    'modifier_group_id' => $group, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $keep[] = $id;
        }
        DB::table('modifier_options')->where('modifier_group_id', $group)->whereNull('deleted_at')
            ->whereNotIn('id', $keep)->update(['deleted_at' => now(), 'updated_at' => now()]);
    }

    private function group(int $id): object
    {
        $group = DB::table('modifier_groups')->where('id', $id)->whereNull('deleted_at')->first() ?? abort(404);
        $group->options = DB::table('modifier_options')->where('modifier_group_id', $id)
            ->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->get();
        $group->options->each(function ($option) {
            $option->price_adjustment = number_format((float) $option->price_adjustment, 2, '.', '');
        });
        return $group;
    }

    private function owner(string $type, int $id, bool $lock = false): array
    {
        $query = DB::table($type === 'categories' ? 'menu_categories' : 'menu_items')->where('id', $id)->whereNull('deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }
        abort_unless($query->first(), 404);
        return $type === 'categories' ? ['category_modifier_groups', 'category_id'] : ['item_modifier_groups', 'menu_item_id'];
    }
}
