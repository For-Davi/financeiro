<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\CreateMovements;
use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\PendingType;

/**
 * Uma ou mais compras a lançar numa só confirmação ("propose_movements(itens[])"): todas ou nenhuma
 * ({@see CreateMovements}). Cada item é uma {@see NewMovements}, com o devedor, a origem e a categoria
 * já em ID; o valor vai no modo em que foi dito (por parcela ou total) para o preview mostrar os dois.
 */
final readonly class CreateMovementsProposal implements Proposal
{
    /** @var list<NewMovements> */
    public array $purchases;

    public function __construct(NewMovements ...$purchases)
    {
        $this->purchases = array_values($purchases);
    }

    public function type(): PendingType
    {
        return PendingType::CreateMovements;
    }

    public function toPayload(): array
    {
        return [
            'purchases' => array_map(fn (NewMovements $purchase): array => [
                'amount' => $purchase->amount->amount(),
                'mode' => $purchase->mode->value,
                'quantity' => $purchase->quantity,
                'first_period' => $purchase->firstPeriod->value(),
                'date_buy' => $purchase->dateBuy->toDateString(),
                'member_id' => $purchase->memberId,
                'origin_id' => $purchase->originId,
                'category_id' => $purchase->categoryId,
                'description' => $purchase->description,
            ], $this->purchases),
        ];
    }

    public static function fromPayload(array $data): self
    {
        $purchases = array_map(fn (PayloadReader $item): NewMovements => new NewMovements(
            amount: $item->money('amount'),
            mode: $item->enum('mode', AmountMode::class),
            quantity: $item->int('quantity'),
            firstPeriod: $item->period('first_period'),
            dateBuy: $item->date('date_buy'),
            memberId: $item->int('member_id'),
            originId: $item->intOrNull('origin_id'),
            categoryId: $item->intOrNull('category_id'),
            description: $item->stringOrNull('description'),
        ), (new PayloadReader($data))->items('purchases'));

        return new self(...$purchases);
    }
}
