<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use Illuminate\Database\Eloquent\Model;

/**
 * Acha a entidade pelo ID, **travando a linha** (`FOR UPDATE`) para alterá-la. Chamar **dentro** da
 * transação da Action. Arquivada também é achada: quem decide o que fazer com ela é a Action.
 */
final class EntityLocator
{
    /**
     * @throws ActionException se não existe
     */
    public function lock(EntityKind $kind, int $id): Model
    {
        $entity = $kind->modelClass()::query()->lockForUpdate()->find($id);

        if ($entity === null) {
            throw new ActionException(sprintf('%s #%d não existe.', ucfirst($kind->label()), $id));
        }

        return $entity;
    }
}
