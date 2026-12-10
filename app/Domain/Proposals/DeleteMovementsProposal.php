<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\DeleteMovements;
use App\Domain\Actions\MovementScope;
use App\Domain\Enums\PendingType;

/**
 * Apagar lançamentos ({@see DeleteMovements}, soft delete). Como na {@see UpdateMovementsProposal},
 * o escopo é uma lista de IDs.
 */
final readonly class DeleteMovementsProposal implements Proposal
{
    /** @var list<int> */
    public array $ids;

    /**
     * @param  array<int>  $ids
     *
     * @throws ActionException lista vazia ou identificador inválido
     */
    public function __construct(array $ids)
    {
        $this->ids = MovementScope::ids($ids)->ids;
    }

    public function type(): PendingType
    {
        return PendingType::DeleteMovements;
    }

    public function scope(): MovementScope
    {
        return MovementScope::ids($this->ids);
    }

    public function toPayload(): array
    {
        return ['ids' => $this->ids];
    }

    public static function fromPayload(array $data): self
    {
        try {
            return new self((new PayloadReader($data))->ints('ids'));
        } catch (ActionException $e) {
            throw new InvalidProposalPayload('Payload da proposta inválido: '.$e->getMessage(), previous: $e);
        }
    }
}
