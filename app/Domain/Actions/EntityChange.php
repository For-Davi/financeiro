<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * O que uma Action fez numa entidade (devedor, origem ou categoria): o estado antes e depois. Mesmo
 * papel da {@see MovementChange} (matéria-prima do `audit_logs`, F2-05, e do `/desfazer`, F2-09);
 * `kind->value` (`member`/`origin`/`category`) é o `subject_type` do log.
 *
 *  - criar: `before` é `null`;
 *  - renomear: os dois estados;
 *  - arquivar/desarquivar: `archived_at` preenchido/`null` no `after`. Entidade nunca é excluída
 *    (PROJETO.md, 7, regra 7), então não existe "apagar".
 *
 * Os estados são só os campos de domínio ({@see self::snapshot()}), em tipos simples, prontos
 * para JSON.
 */
final readonly class EntityChange
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function __construct(
        public EntityKind $kind,
        public int $id,
        public ?array $before,
        public ?array $after,
    ) {}

    public static function created(Model $entity): self
    {
        return new self(self::kindOf($entity), (int) $entity->getKey(), null, self::snapshot($entity));
    }

    /** @param  array<string, mixed>  $before  {@see self::snapshot()} tirado antes da mudança */
    public static function between(array $before, Model $after): self
    {
        return new self(self::kindOf($after), (int) $after->getKey(), $before, self::snapshot($after));
    }

    /**
     * Os campos de domínio da entidade, em tipos simples. Não inclui `id`, `created_at` nem
     * `updated_at`. Devedor: `name`, `aliases` (lista ou `null`, como no banco) e `archived_at`;
     * origem: `name`, `kind`, `payday`, `member_id` (titular) e `archived_at`; categoria: `name` e
     * `archived_at`.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(Model $entity): array
    {
        $archivedAt = $entity->archived_at?->format('Y-m-d H:i:s');

        return match (true) {
            $entity instanceof Member => [
                'name' => $entity->name,
                'aliases' => $entity->aliases,
                'archived_at' => $archivedAt,
            ],
            $entity instanceof Origin => [
                'name' => $entity->name,
                'kind' => $entity->kind->value,
                'payday' => $entity->payday === null ? null : (int) $entity->payday,
                'member_id' => $entity->member_id === null ? null : (int) $entity->member_id,
                'archived_at' => $archivedAt,
            ],
            $entity instanceof Category => [
                'name' => $entity->name,
                'archived_at' => $archivedAt,
            ],
            default => throw new InvalidArgumentException('Entidade desconhecida: '.$entity::class),
        };
    }

    private static function kindOf(Model $entity): EntityKind
    {
        return match (true) {
            $entity instanceof Member => EntityKind::Member,
            $entity instanceof Origin => EntityKind::Origin,
            $entity instanceof Category => EntityKind::Category,
            default => throw new InvalidArgumentException('Entidade desconhecida: '.$entity::class),
        };
    }
}
