<?php

namespace App\Http\Controllers;

use App\Services\MasterDataAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MenuItemController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:255'],
            'category_id' => ['sometimes', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
            'is_available' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $query = DB::table('menu_items')->whereNull('deleted_at');
        if (isset($filters['search'])) {
            $query->where('name', 'like', '%'.$filters['search'].'%');
        }
        foreach (['category_id', 'is_active', 'is_available'] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }
        $page = $query->orderBy('sort_order')->orderBy('id')->paginate($filters['per_page'] ?? 20)->withQueryString();
        $page->through(fn ($item) => $this->formatItem($item));
        return response()->json(MasterDataPage::response($page));
    }

    public function show(int $item): JsonResponse
    {
        return response()->json(['data' => $this->item($item)]);
    }

    public function store(Request $request, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->validated($request);
        $id = DB::transaction(function () use ($data, $request, $audit) {
            $id = DB::table('menu_items')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            $audit->record($request->user(), 'item.created', 'menu_item', $id, null, $this->item($id));
            return $id;
        });
        return response()->json(['data' => $this->item($id)], 201);
    }

    public function update(Request $request, int $item, MasterDataAudit $audit): JsonResponse
    {
        $data = $this->validated($request, true);
        DB::transaction(function () use ($data, $item, $request, $audit) {
            $before = DB::table('menu_items')->where('id', $item)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($before, 404);
            DB::table('menu_items')->where('id', $item)->update($data + ['updated_at' => now()]);
            $after = $this->item($item);
            if (array_key_exists('price', $data) && number_format((float) $before->price, 2, '.', '') !== number_format((float) $after->price, 2, '.', '')) {
                DB::table('menu_item_price_history')->insert([
                    'menu_item_id' => $item, 'old_price' => $before->price, 'new_price' => $after->price,
                    'effective_at' => now(), 'actor_id' => $request->user()->id,
                ]);
            }
            $audit->record($request->user(), 'item.updated', 'menu_item', $item, $before, $after);
        });
        return response()->json(['data' => $this->item($item)]);
    }

    public function archive(Request $request, int $item, MasterDataAudit $audit): JsonResponse
    {
        DB::transaction(function () use ($request, $item, $audit) {
            $before = DB::table('menu_items')->where('id', $item)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($before, 404);
            DB::table('menu_items')->where('id', $item)->update(['deleted_at' => now(), 'updated_at' => now()]);
            $audit->record($request->user(), 'item.archived', 'menu_item', $item, $before,
                DB::table('menu_items')->where('id', $item)->first());
        });
        return response()->json(['message' => 'Item archived.']);
    }

    public function priceHistory(int $item): JsonResponse
    {
        abort_unless(DB::table('menu_items')->where('id', $item)->exists(), 404);
        $history = DB::table('menu_item_price_history')->where('menu_item_id', $item)->orderByDesc('id')->get();
        $history->each(function ($entry) {
            $entry->old_price = number_format((float) $entry->old_price, 2, '.', '');
            $entry->new_price = number_format((float) $entry->new_price, 2, '.', '');
        });
        return response()->json(['data' => $history]);
    }

    public function bulkUpdate(Request $request, MasterDataAudit $audit): JsonResponse
    {
        $data = $request->validate([
            'item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'item_ids.*' => ['required', 'integer', 'distinct'],
            'is_active' => ['sometimes', 'boolean', 'required_without:is_available'],
            'is_available' => ['sometimes', 'boolean', 'required_without:is_active'],
        ]);
        if (! array_key_exists('is_active', $data) && ! array_key_exists('is_available', $data)) {
            throw ValidationException::withMessages(['is_active' => ['Choose an active or availability change.']]);
        }
        DB::transaction(function () use ($data, $request, $audit) {
            $items = DB::table('menu_items')->whereIn('id', $data['item_ids'])->whereNull('deleted_at')
                ->orderBy('id')->lockForUpdate()->get();
            abort_if($items->count() !== count($data['item_ids']), 404, 'One or more items were not found.');
            $changes = array_intersect_key($data, array_flip(['is_active', 'is_available']));
            foreach ($items as $item) {
                DB::table('menu_items')->where('id', $item->id)->update($changes + ['updated_at' => now()]);
                $audit->record($request->user(), 'item.updated', 'menu_item', $item->id, $item, $this->item($item->id));
            }
        });
        return response()->json(['message' => 'Items updated.']);
    }

    private function validated(Request $request, bool $update = false): array
    {
        $required = $update ? 'sometimes' : 'required';
        return $request->validate([
            'category_id' => [$required, 'integer', Rule::exists('menu_categories', 'id')->whereNull('deleted_at')],
            'name' => [$required, 'string', 'max:255'],
            'code' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'price' => [$required, 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/'],
            'destination' => [$required, Rule::in(['kitchen', 'bar', 'grilling'])],
            'sort_order' => ['sometimes', 'integer', 'between:-2147483648,2147483647'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'is_available' => ['sometimes', 'boolean'],
        ]);
    }

    private function item(int $id): object
    {
        $item = DB::table('menu_items')->where('id', $id)->whereNull('deleted_at')->first() ?? abort(404);
        return $this->formatItem($item);
    }

    private function formatItem(object $item): object
    {
        $item->price = number_format((float) $item->price, 2, '.', '');
        return $item;
    }
}
