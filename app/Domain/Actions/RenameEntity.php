<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use Illuminate\Support\Facades\DB;

/**
 * Renomeia um devedor, uma origem ou uma categoria (PROJETO.md, seção 7, regra 5). O ID continua o
 * mesmo, então o histórico de lançamentos e recebimentos acompanha o novo nome. Numa transação,
 * com a linha travada; devolve uma {@see EntityChange} com os dois estados.
 *
 * Recusa ({@see ActionException}, nada gravado): entidade inexistente ou **arquivada** (arquivada só
 * muda por {@see UnarchiveEntity}), nome vazio, sem letras/números ou com mais de 120 caracteres,
 * nome igual ao atual, e nome que já pertence a **outra** entidade ativa do mesmo tipo
 * ({@see EntityNameGuard}). Trocar só a caixa ou o acento ("nubank" → "Nubank") é uma mudança
 * válida. Os apelidos do devedor não mudam aqui.
 */
final class RenameEntity
{
    public function __construct(
        private readonly EntityLocator $locator,
        private readonly EntityNameGuard $names,
    ) {}

    /** @throws ActionException */
    public function handle(EntityKind $kind, int $id, string $name): EntityChange
    {
        $name = EntityNameGuard::clean($name);

        $this->names->assertValid($name);

        return DB::transaction(function () use ($kind, $id, $name): EntityChange {
            $entity = $this->locator->lock($kind, $id);

            if ($entity->archived_at !== null) {
                throw new ActionException(sprintf(
                    '%s «%s» está arquivad%s: desarquive antes de renomear.',
                    ucfirst($kind->label()),
                    $entity->name,
                    $kind->isFeminine() ? 'a' : 'o',
                ));
            }

            if ($entity->name === $name) {
                throw new ActionException(sprintf('%s já se chama «%s».', ucfirst($kind->label()), $name));
            }

            $this->names->assertFree($kind, $name, exceptId: $id);

            $before = EntityChange::snapshot($entity);

            $entity->name = $name;
            $entity->save();

            return EntityChange::between($before, $entity);
        });
    }
}
