<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\EntityNameGuard;
use App\Domain\Actions\RenameEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\PendingType;

/**
 * Trocar o nome de uma entidade ({@see RenameEntity}). Os espaços do nome são limpos como no
 * cadastro ({@see EntityNameGuard::clean()}), para o preview mostrar o nome que vai ser gravado.
 */
final readonly class RenameEntityProposal implements Proposal
{
    public string $name;

    public function __construct(public EntityKind $kind, public int $id, string $name)
    {
        $this->name = EntityNameGuard::clean($name);
    }

    public function type(): PendingType
    {
        return PendingType::RenameEntity;
    }

    public function toPayload(): array
    {
        return ['kind' => $this->kind->value, 'id' => $this->id, 'name' => $this->name];
    }

    public static function fromPayload(array $data): self
    {
        $reader = new PayloadReader($data);

        return new self($reader->enum('kind', EntityKind::class), $reader->int('id'), $reader->string('name'));
    }
}
