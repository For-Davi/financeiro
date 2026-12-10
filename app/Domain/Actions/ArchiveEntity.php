<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use Illuminate\Support\Facades\DB;

/**
 * Arquiva um devedor, uma origem ou uma categoria: a entidade sai do catálogo e deixa de aceitar
 * lançamentos novos, mas **o histórico fica** (PROJETO.md, seção 7, regra 7: entidade em uso só
 * pode ser arquivada, nunca excluída; por isso não existe ação de excluir). Lançamentos e
 * recebimentos antigos continuam apontando para ela e aparecem nos relatórios.
 *
 * Numa transação, com a linha travada; devolve uma {@see EntityChange} (`after.archived_at`
 * preenchido). Recusa ({@see ActionException}) entidade inexistente ou que já está arquivada.
 * Arquivar um devedor **não** arquiva as origens de que ele é titular (são cadastros independentes).
 * Desfaz-se com {@see UnarchiveEntity}.
 */
final class ArchiveEntity
{
    public function __construct(private readonly EntityLocator $locator) {}

    /** @throws ActionException */
    public function handle(EntityKind $kind, int $id): EntityChange
    {
        return DB::transaction(function () use ($kind, $id): EntityChange {
            $entity = $this->locator->lock($kind, $id);

            if ($entity->archived_at !== null) {
                throw new ActionException(sprintf(
                    '%s «%s» já está arquivad%s.',
                    ucfirst($kind->label()),
                    $entity->name,
                    $kind->isFeminine() ? 'a' : 'o',
                ));
            }

            $before = EntityChange::snapshot($entity);

            $entity->archived_at = now();
            $entity->save();

            return EntityChange::between($before, $entity);
        });
    }
}
