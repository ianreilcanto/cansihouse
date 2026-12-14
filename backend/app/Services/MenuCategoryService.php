<?php

namespace App\Services;

use App\Models\MenuCategory;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MenuCategoryService
{
    public function create(array $attributes, User $actor): MenuCategory
    {
        return DB::transaction(function () use ($attributes, $actor) {
            $categories = $this->lockCategories();
            $this->validateParent($categories, $attributes['parent_id'] ?? null, null);
            $category = MenuCategory::create($attributes);
            $this->audit($category, $actor, 'category.created', null, $category->fresh()->toArray());

            return $category->fresh();
        });
    }

    public function update(int $id, array $attributes, User $actor): MenuCategory
    {
        return DB::transaction(function () use ($id, $attributes, $actor) {
            $categories = $this->lockCategories();
            $category = MenuCategory::findOrFail($id);
            if (array_key_exists('parent_id', $attributes)) {
                $this->validateParent($categories, $attributes['parent_id'], $category->id);
            }
            $before = $category->toArray();
            $category->fill($attributes);
            if ($category->isDirty()) {
                $category->save();
                $this->audit($category, $actor, 'category.updated', $before, $category->fresh()->toArray());
            }

            return $category->fresh();
        });
    }

    public function archive(int $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor) {
            $this->lockCategories();
            $category = MenuCategory::findOrFail($id);
            $before = $category->toArray();
            $category->delete();
            $this->audit($category, $actor, 'category.archived', $before, $category->fresh()->toArray());
        });
    }

    private function lockCategories(): Collection
    {
        return DB::table('menu_categories')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    private function validateParent(Collection $categories, mixed $parentId, ?int $categoryId): void
    {
        $visited = [];
        while ($parentId !== null) {
            $parentId = (int) $parentId;
            $parent = $categories->get($parentId);
            if (! $parent || $parent->deleted_at !== null || $parentId === $categoryId || isset($visited[$parentId])) {
                throw ValidationException::withMessages([
                    'parent_id' => ['The parent must be an unarchived category and cannot create a cycle.'],
                ]);
            }
            $visited[$parentId] = true;
            $parentId = $parent->parent_id;
        }
    }

    private function audit(MenuCategory $category, User $actor, string $action, ?array $before, array $after): void
    {
        DB::table('audit_logs')->insert([
            'actor_id' => $actor->id,
            'action' => $action,
            'target_type' => 'menu_category',
            'target_id' => (string) $category->id,
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after' => json_encode($after, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
