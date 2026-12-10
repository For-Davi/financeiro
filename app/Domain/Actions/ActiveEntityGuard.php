<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;

/**
 * Confere, na hora de gravar, que os devedores, origens e categorias citados ainda existem e não
 * foram arquivados (PROJETO.md, 4.2). Chamar **dentro** da transação da Action.
 */
final class ActiveEntityGuard
{
    /**
     * @param  array<int|null>  $ids  `null` é ignorado (origem e categoria são opcionais)
     *
     * @throws ActionException
     */
    public function assertActive(EntityKind $kind, array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, fn (?int $id): bool => $id !== null)));

        if ($ids === []) {
            return;
        }

        $found = $kind->modelClass()::query()
            ->whereKey($ids)
            ->get(['id', 'name', 'archived_at'])
            ->keyBy('id');

        foreach ($ids as $id) {
            $entity = $found->get($id);

            if ($entity === null) {
                throw new ActionException(sprintf('%s #%d não existe.', ucfirst($kind->label()), $id));
            }

            if ($entity->archived_at !== null) {
                throw new ActionException(sprintf(
                    '%s «%s» está arquivad%s.',
                    ucfirst($kind->label()),
                    $entity->name,
                    $kind->isFeminine() ? 'a' : 'o',
                ));
            }
        }
    }
}
