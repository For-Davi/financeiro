<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\ReceiptPatch;
use App\Domain\Actions\UpdateReceipt;
use App\Domain\Enums\PendingType;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;

/**
 * Alterar recebimentos já gravados ({@see UpdateReceipt}), escolhidos por ID. O `payload` guarda só
 * os campos que o patch muda (`changes`); `description` com `null` significa "limpar".
 *
 * Lista de IDs vazia não é recusada aqui: o `ProposalValidator` e a Action já dizem "Informe pelo
 * menos um recebimento." com a mesma mensagem.
 */
final readonly class UpdateReceiptsProposal implements Proposal
{
    /** @var list<int> */
    public array $ids;

    /** @param  array<int>  $ids */
    public function __construct(array $ids, public ReceiptPatch $patch)
    {
        $this->ids = array_values(array_unique($ids));
    }

    public function type(): PendingType
    {
        return PendingType::UpdateReceipts;
    }

    public function toPayload(): array
    {
        $changes = [];

        if ($this->patch->has('value')) {
            /** @var Money $value */
            $value = $this->patch->get('value');
            $changes['value'] = $value->amount();
        }

        if ($this->patch->has('date_receipt')) {
            /** @var CarbonImmutable $date */
            $date = $this->patch->get('date_receipt');
            $changes['date_receipt'] = $date->toDateString();
        }

        if ($this->patch->has('period')) {
            /** @var Period $period */
            $period = $this->patch->get('period');
            $changes['period'] = $period->value();
        }

        foreach (['member_id', 'description'] as $field) {
            if ($this->patch->has($field)) {
                $changes[$field] = $this->patch->get($field);
            }
        }

        return ['ids' => $this->ids, 'changes' => $changes];
    }

    public static function fromPayload(array $data): self
    {
        $reader = new PayloadReader($data);
        $changes = $reader->child('changes');
        $patch = ReceiptPatch::none();

        if ($changes->has('value')) {
            $patch = $patch->value($changes->money('value'));
        }

        if ($changes->has('date_receipt')) {
            $patch = $patch->dateReceipt($changes->date('date_receipt'));
        }

        if ($changes->has('period')) {
            $patch = $patch->period($changes->period('period'));
        }

        if ($changes->has('member_id')) {
            $patch = $patch->member($changes->int('member_id'));
        }

        if ($changes->has('description')) {
            $patch = $patch->description($changes->stringOrNull('description'));
        }

        return new self($reader->ints('ids'), $patch);
    }
}
