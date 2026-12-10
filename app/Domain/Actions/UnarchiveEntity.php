<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use Illuminate\Support\Facades\DB;

/**
 * Tira do arquivo um devedor, uma origem ou uma categoria (o inverso da {@see ArchiveEntity}; é
 * também o que o `/desfazer` de um arquivamento usa, F2-09). Numa transação, com a linha travada;
 * devolve uma {@see EntityChange} (`after.archived_at = null`).
 *
 * Recusa ({@see ActionException}): entidade inexistente, que não está arquivada, ou cujo nome (ou
 * apelido, no devedor) **já foi tomado** por outra entidade ativa do mesmo tipo enquanto ela estava
 * arquivada ({@see EntityNameGuard}). Uma arquivada não pode ser renomeada, então a saída é
 * renomear (ou arquivar) a que está ativa e desarquivar de novo.
 */
final class UnarchiveEntity
{
    public function __construct(
        private readonly EntityLocator $locator,
        private readonly EntityNameGuard $names,
    ) {}

    /** @throws ActionException */
    public function handle(EntityKind $kind, int $id): EntityChange
    {
        return DB::transaction(function () use ($kind, $id): EntityChange {
            $entity = $this->locator->lock($kind, $id);

            if ($entity->archived_at === null) {
                throw new ActionException(sprintf(
                    '%s «%s» não está arquivad%s.',
                    ucfirst($kind->label()),
                    $entity->name,
                    $kind->isFeminine() ? 'a' : 'o',
                ));
            }

            foreach ([$entity->name, ...($kind->hasAliases() ? (array) $entity->aliases : [])] as $text) {
                $conflict = is_string($text) ? $this->names->findConflict($kind, $text, exceptId: $id) : null;

                if ($conflict !== null) {
                    throw new ActionException(sprintf(
                        'Não dá para desarquivar %s «%s»: já existe %s «%s» com %s. Renomeie ou arquive a entidade ativa antes.',
                        $kind->label(),
                        $entity->name,
                        $kind->label(),
                        $conflict->name,
                        $conflict->alias === null ? 'esse nome' : 'esse apelido',
                    ));
                }
            }

            $before = EntityChange::snapshot($entity);

            $entity->archived_at = null;
            $entity->save();

            return EntityChange::between($before, $entity);
        });
    }
}
