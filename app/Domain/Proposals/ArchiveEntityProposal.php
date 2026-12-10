<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\ArchiveEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\PendingType;

/**
 * Arquivar uma entidade ({@see ArchiveEntity}). Entidade nunca é excluída (PROJETO.md, seção 7,
 * regra 7): o histórico continua apontando para ela.
 */
final readonly class ArchiveEntityProposal implements Proposal
{
    public function __construct(public EntityKind $kind, public int $id) {}

    public function type(): PendingType
    {
        return PendingType::ArchiveEntity;
    }

    public function toPayload(): array
    {
        return ['kind' => $this->kind->value, 'id' => $this->id];
    }

    public static function fromPayload(array $data): self
    {
        $reader = new PayloadReader($data);

        return new self($reader->enum('kind', EntityKind::class), $reader->int('id'));
    }
}
