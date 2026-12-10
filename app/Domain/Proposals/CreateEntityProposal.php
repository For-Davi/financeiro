<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\CreateEntity;
use App\Domain\Actions\NewEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Domain\Enums\PendingType;

/**
 * Cadastrar um devedor, uma origem ou uma categoria ({@see CreateEntity}). O `payload` leva só os
 * campos do tipo: devedor tem `aliases`; origem tem `origin_kind`, `payday` e `member_id` (titular);
 * categoria só o nome.
 */
final readonly class CreateEntityProposal implements Proposal
{
    public function __construct(public NewEntity $entity) {}

    public function type(): PendingType
    {
        return PendingType::CreateEntity;
    }

    public function toPayload(): array
    {
        $payload = ['kind' => $this->entity->kind->value, 'name' => $this->entity->name];

        return match ($this->entity->kind) {
            EntityKind::Member => $payload + ['aliases' => $this->entity->aliases],
            EntityKind::Origin => $payload + [
                'origin_kind' => $this->entity->originKind->value,
                'payday' => $this->entity->payday,
                'member_id' => $this->entity->memberId,
            ],
            EntityKind::Category => $payload,
        };
    }

    public static function fromPayload(array $data): self
    {
        $reader = new PayloadReader($data);
        $name = $reader->string('name');

        return new self(match ($reader->enum('kind', EntityKind::class)) {
            EntityKind::Member => NewEntity::member($name, $reader->strings('aliases')),
            EntityKind::Origin => NewEntity::origin(
                $name,
                $reader->enum('origin_kind', OriginKind::class),
                $reader->intOrNull('payday'),
                $reader->intOrNull('member_id'),
            ),
            EntityKind::Category => NewEntity::category($name),
        });
    }
}
