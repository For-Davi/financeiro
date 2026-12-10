<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\DeleteReceipt;
use App\Domain\Enums\PendingType;

/**
 * Apagar recebimentos ({@see DeleteReceipt}, soft delete), escolhidos por ID. Lista vazia fica para
 * o `ProposalValidator` e a Action recusarem, como na {@see UpdateReceiptsProposal}.
 */
final readonly class DeleteReceiptsProposal implements Proposal
{
    /** @var list<int> */
    public array $ids;

    /** @param  array<int>  $ids */
    public function __construct(array $ids)
    {
        $this->ids = array_values(array_unique($ids));
    }

    public function type(): PendingType
    {
        return PendingType::DeleteReceipts;
    }

    public function toPayload(): array
    {
        return ['ids' => $this->ids];
    }

    public static function fromPayload(array $data): self
    {
        return new self((new PayloadReader($data))->ints('ids'));
    }
}
