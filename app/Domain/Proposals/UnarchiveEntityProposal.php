<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\UnarchiveEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\PendingType;

/** Tirar uma entidade do arquivo ({@see UnarchiveEntity}); o nome é conferido de novo na gravação. */
final readonly class UnarchiveEntityProposal implements Proposal
{
    public function __construct(public EntityKind $kind, public int $id) {}

    public function type(): PendingType
    {
        return PendingType::UnarchiveEntity;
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
