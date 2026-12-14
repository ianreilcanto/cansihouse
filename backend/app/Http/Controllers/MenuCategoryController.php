<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveMenuCategoryRequest;
use App\Http\Resources\MenuCategoryResource;
use App\Models\MenuCategory;
use App\Services\MenuCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class MenuCategoryController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'archived'])],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $query = MenuCategory::query();
        if (($filters['status'] ?? null) === 'archived') {
            $query->onlyTrashed();
        } elseif (isset($filters['status'])) {
            $query->where('is_active', $filters['status'] === 'active');
        }
        if (isset($filters['search'])) {
            $query->where('name', 'like', '%'.$filters['search'].'%');
        }

        return MenuCategoryResource::collection(
            $query->orderBy('sort_order')->orderBy('id')->paginate($filters['per_page'] ?? 20)->withQueryString()
        );
    }

    public function store(SaveMenuCategoryRequest $request, MenuCategoryService $service): JsonResponse
    {
        return (new MenuCategoryResource($service->create($request->validated(), $request->user())))
            ->response()->setStatusCode(201);
    }

    public function show(int $category): MenuCategoryResource
    {
        return new MenuCategoryResource(MenuCategory::findOrFail($category));
    }

    public function update(SaveMenuCategoryRequest $request, int $category, MenuCategoryService $service): MenuCategoryResource
    {
        return new MenuCategoryResource($service->update($category, $request->validated(), $request->user()));
    }

    public function archive(Request $request, int $category, MenuCategoryService $service): JsonResponse
    {
        $service->archive($category, $request->user());

        return response()->json(['message' => 'Category archived.']);
    }
}
