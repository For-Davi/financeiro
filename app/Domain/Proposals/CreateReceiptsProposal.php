<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\CreateReceipt;
use App\Domain\Actions\NewReceipt;
use App\Domain\Enums\PendingType;

/**
 * Um ou mais recebimentos a registrar numa só confirmação ({@see CreateReceipt}): todos ou nenhum.
 * Cada item é uma {@see NewReceipt}, com o devedor em ID e a competência sempre informada.
 */
final readonly class CreateReceiptsProposal implements Proposal
{
    /** @var list<NewReceipt> */
    public array $receipts;

    public function __construct(NewReceipt ...$receipts)
    {
        $this->receipts = array_values($receipts);
    }

    public function type(): PendingType
    {
        return PendingType::CreateReceipts;
    }

    public function toPayload(): array
    {
        return [
            'receipts' => array_map(fn (NewReceipt $receipt): array => [
                'value' => $receipt->value->amount(),
                'period' => $receipt->period->value(),
                'date_receipt' => $receipt->dateReceipt->toDateString(),
                'member_id' => $receipt->memberId,
                'description' => $receipt->description,
            ], $this->receipts),
        ];
    }

    public static function fromPayload(array $data): self
    {
        $receipts = array_map(fn (PayloadReader $item): NewReceipt => new NewReceipt(
            value: $item->money('value'),
            period: $item->period('period'),
            dateReceipt: $item->date('date_receipt'),
            memberId: $item->int('member_id'),
            description: $item->stringOrNull('description'),
        ), (new PayloadReader($data))->items('receipts'));

        return new self(...$receipts);
    }
}
