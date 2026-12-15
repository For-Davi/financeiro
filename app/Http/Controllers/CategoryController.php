<?php

namespace App\Http\Controllers;

use App\Domain\Enums\EntityKind;
use App\Http\Requests\Entities\CategoryRequest;
use App\Models\Category;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Tela de categorias (F6-06). */
class CategoryController extends EntityController
{
    public function index(): Response
    {
        $categories = Category::query()
            ->orderByRaw('archived_at is not null')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (Category $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'archived_at' => $category->archived_at?->toIso8601String(),
            ])
            ->all();

        return Inertia::render('categories/index', ['categories' => $categories]);
    }

    public function store(CategoryRequest $request): RedirectResponse
    {
        return $this->createFrom($request);
    }

    public function update(CategoryRequest $request, Category $category): RedirectResponse
    {
        return $this->updateFrom($request, $category->id);
    }

    public function archive(Request $request, Category $category): RedirectResponse
    {
        return $this->archiveById($request->user(), $category->id);
    }

    public function unarchive(Request $request, Category $category): RedirectResponse
    {
        return $this->unarchiveById($request->user(), $category->id);
    }

    protected function kind(): EntityKind
    {
        return EntityKind::Category;
    }

    protected function route(): string
    {
        return 'categories';
    }
}
