<?php

namespace App\Http\Presenters;

use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use Illuminate\Database\Eloquent\Model;

/**
 * O que as telas de lançamentos e de recebimentos entregam ao navegador sobre devedores, origens e categorias (F6-07):
 * só `id`, `name` e se está arquivado. Cadastro arquivado continua nas listas, marcado: serve para filtrar o passado e
 * para o formulário não tirar o cadastro de um registro antigo sem querer, mas a tela não deixa escolhê-lo de novo.
 */
final class LedgerLookups
{
    /** @return list<array{id: int, name: string, is_archived: bool}> */
    public static function members(): array
    {
        return self::all(Member::class);
    }

    /** @return list<array{id: int, name: string, is_archived: bool}> */
    public static function origins(): array
    {
        return self::all(Origin::class);
    }

    /** @return list<array{id: int, name: string, is_archived: bool}> */
    public static function categories(): array
    {
        return self::all(Category::class);
    }

    /** @return array{id: int, name: string, is_archived: bool}|null */
    public static function entity(?Model $entity): ?array
    {
        if ($entity === null) {
            return null;
        }

        return ['id' => (int) $entity->getKey(), 'name' => (string) $entity->name, 'is_archived' => $entity->archived_at !== null];
    }

    /**
     * Ativos primeiro, depois por nome.
     *
     * @param  class-string<Model>  $model
     * @return list<array{id: int, name: string, is_archived: bool}>
     */
    private static function all(string $model): array
    {
        return $model::query()
            ->select(['id', 'name', 'archived_at'])
            ->orderByRaw('archived_at is not null')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (Model $entity): array => self::entity($entity))
            ->all();
    }
}
