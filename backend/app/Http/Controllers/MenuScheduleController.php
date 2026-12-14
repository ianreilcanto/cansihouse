<?php

namespace App\Http\Controllers;

use App\Services\MasterDataAudit;
use App\Services\MenuAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MenuScheduleController extends Controller
{
    public function show(string $ownerType, int $owner): JsonResponse
    {
        [$key] = $this->owner($ownerType, $owner);
        return response()->json(['data' => DB::table('menu_availability_rules')->where($key, $owner)->orderBy('id')->get()]);
    }

    public function replace(Request $request, string $ownerType, int $owner, MasterDataAudit $audit): JsonResponse
    {
        $data = $request->validate([
            'rules' => ['present', 'array', 'max:100'],
            'rules.*.weekday' => ['required', 'integer', 'between:0,6'],
            'rules.*.start_time' => ['required', 'date_format:H:i'],
            'rules.*.end_time' => ['required', 'date_format:H:i'],
            'rules.*.start_date' => ['nullable', 'date_format:Y-m-d'],
            'rules.*.end_date' => ['nullable', 'date_format:Y-m-d'],
            'rules.*.outside_window_display' => ['required', Rule::in(['hidden', 'unavailable'])],
        ]);
        DB::transaction(function () use ($data, $request, $ownerType, $owner, $audit) {
            [$key] = $this->owner($ownerType, $owner, true);
            $before = DB::table('menu_availability_rules')->where($key, $owner)->orderBy('id')->get();
            DB::table('menu_availability_rules')->where($key, $owner)->delete();
            foreach ($data['rules'] as $rule) {
                if ($rule['start_time'] === $rule['end_time']) {
                    throw ValidationException::withMessages(['rules' => ['A window must have different start and end times.']]);
                }
                if (! empty($rule['start_date']) && ! empty($rule['end_date']) && $rule['end_date'] < $rule['start_date']) {
                    throw ValidationException::withMessages(['rules' => ['End date cannot precede start date.']]);
                }
                DB::table('menu_availability_rules')->insert($rule + [$key => $owner, 'created_at' => now(), 'updated_at' => now()]);
            }
            $after = DB::table('menu_availability_rules')->where($key, $owner)->orderBy('id')->get();
            $audit->record($request->user(), 'schedule.updated', $ownerType, $owner, $before, $after);
        });
        return $this->show($ownerType, $owner);
    }

    public function preview(MenuAvailability $availability): JsonResponse
    {
        $result = $availability->visibleItems();
        return response()->json(['data' => $result['items'], 'timezone' => $result['timezone']]);
    }

    private function owner(string $type, int $id, bool $lock = false): array
    {
        $query = DB::table($type === 'categories' ? 'menu_categories' : 'menu_items')->where('id', $id)->whereNull('deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }
        abort_unless($query->first(), 404);
        return [$type === 'categories' ? 'category_id' : 'menu_item_id'];
    }
}
