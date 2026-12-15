<?php

namespace App\Http\Controllers;

use App\Actions\Entities\ManageEntities;
use App\Domain\Actions\ActionException;
use App\Domain\Enums\EntityKind;
use App\Http\Requests\Entities\EntityRequest;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * O que as telas de devedores, origens e categorias têm em comum (F6-06). Ver a lista é para os dois papéis; gravar,
 * só para o administrador (`role:admin` nas rotas). O controller só liga requisição, ação e aviso na tela.
 */
abstract class EntityController extends Controller
{
    public function __construct(protected readonly ManageEntities $entities) {}

    /** O tipo que a tela cuida. */
    abstract protected function kind(): EntityKind;

    /** O começo do nome das rotas (`members`, `origins`, `categories`). */
    abstract protected function route(): string;

    protected function createFrom(EntityRequest $request): RedirectResponse
    {
        return $this->write(
            'form',
            fn () => $this->entities->create($request->user(), $request->toEntity()),
            'created',
        );
    }

    protected function updateFrom(EntityRequest $request, int $id): RedirectResponse
    {
        return $this->write(
            'form',
            fn () => $this->entities->update($request->user(), $id, $request->toEntity()),
            'updated',
        );
    }

    protected function archiveById(User $actor, int $id): RedirectResponse
    {
        return $this->write('entity', fn () => $this->entities->archive($actor, $this->kind(), $id), 'archived');
    }

    protected function unarchiveById(User $actor, int $id): RedirectResponse
    {
        return $this->write('entity', fn () => $this->entities->unarchive($actor, $this->kind(), $id), 'unarchived');
    }

    /**
     * @param  string  $errorKey  onde a recusa do domínio aparece: `form` (no diálogo) ou `entity` (na página)
     */
    private function write(string $errorKey, Closure $write, string $message): RedirectResponse
    {
        try {
            $write();
        } catch (ActionException $e) {
            throw ValidationException::withMessages([$errorKey => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('entities.'.$this->kind()->value.'.'.$message)]);

        return to_route($this->route().'.index');
    }
}
