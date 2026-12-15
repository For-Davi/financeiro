<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use App\Domain\Support\NameNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Grava o cadastro inteiro de um devedor, uma origem ou uma categoria (F6-06, o "editar" do painel; o bot só
 * renomeia, {@see RenameEntity}). Recebe o estado desejado numa {@see NewEntity}: nome e, no devedor, apelidos;
 * na origem, tipo, vencimento e titular. O ID não muda. Numa transação, com a linha travada; devolve uma
 * {@see EntityChange} ou `null` se nada mudou.
 *
 * Recusa ({@see ActionException}, nada gravado): entidade inexistente ou **arquivada**, nome ou apelido inválido,
 * nome ou apelido **novo** que já pertence a outra entidade ativa ({@see EntityNameGuard}), vencimento fora de 1–31
 * e titular **novo** inexistente ou arquivado.
 *
 * O que já estava gravado não é conferido de novo: o legado repete nomes e um titular pode ter sido arquivado
 * depois, e nada disso pode impedir de corrigir outro campo do mesmo cadastro.
 */
final class UpdateEntity
{
    public function __construct(
        private readonly EntityLocator $locator,
        private readonly EntityNameGuard $names,
        private readonly ActiveEntityGuard $guard,
    ) {}

    /** @throws ActionException */
    public function handle(int $id, NewEntity $desired): ?EntityChange
    {
        $kind = $desired->kind;

        if ($desired->payday !== null && ($desired->payday < CreateEntity::MIN_PAYDAY || $desired->payday > CreateEntity::MAX_PAYDAY)) {
            throw new ActionException(sprintf('O dia de vencimento deve ficar entre %d e %d.', CreateEntity::MIN_PAYDAY, CreateEntity::MAX_PAYDAY));
        }

        return DB::transaction(function () use ($kind, $id, $desired): ?EntityChange {
            $entity = $this->locator->lock($kind, $id);

            if ($entity->archived_at !== null) {
                throw new ActionException(sprintf(
                    '%s «%s» está arquivad%s: desarquive antes de editar.',
                    ucfirst($kind->label()),
                    $entity->name,
                    $kind->isFeminine() ? 'a' : 'o',
                ));
            }

            $this->assertNewNames($kind, $entity, $desired);

            $holder = $entity->member_id === null ? null : (int) $entity->member_id;

            if ($kind === EntityKind::Origin && $desired->memberId !== $holder) {
                $this->guard->assertActive(EntityKind::Member, [$desired->memberId]);
            }

            $before = EntityChange::snapshot($entity);

            $this->apply($entity, $desired);

            if (! $entity->isDirty()) {
                return null;
            }

            $entity->save();

            return EntityChange::between($before, $entity);
        });
    }

    /**
     * Confere só o que o cadastro ainda não tinha: texto diferente passa pela regra de formato; texto que também é
     * outro para o resolvedor (sem acento, caixa e pontuação) precisa, além disso, estar livre.
     *
     * @throws ActionException
     */
    private function assertNewNames(EntityKind $kind, Model $entity, NewEntity $desired): void
    {
        $current = array_map(strval(...), [$entity->name, ...($kind->hasAliases() ? (array) $entity->aliases : [])]);
        $normalized = array_map(NameNormalizer::normalize(...), $current);

        $texts = [[$desired->name, 'nome'], ...array_map(fn (string $alias): array => [$alias, 'apelido'], $desired->aliases)];

        foreach ($texts as [$text, $what]) {
            if (in_array($text, $current, true)) {
                continue;
            }

            $this->names->assertValid($text, $what);

            if (! in_array(NameNormalizer::normalize($text), $normalized, true)) {
                $this->names->assertFree($kind, $text, exceptId: (int) $entity->getKey());
            }
        }
    }

    private function apply(Model $entity, NewEntity $desired): void
    {
        $entity->name = $desired->name;

        match ($desired->kind) {
            // Sem apelidos é `null` no banco, não lista vazia (como na CreateEntity).
            EntityKind::Member => $entity->aliases = $desired->aliases === [] ? null : $desired->aliases,
            EntityKind::Origin => $entity->fill([
                'kind' => $desired->originKind,
                'payday' => $desired->payday,
                'member_id' => $desired->memberId,
            ]),
            EntityKind::Category => null,
        };
    }
}
