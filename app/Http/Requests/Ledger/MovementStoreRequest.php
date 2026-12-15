<?php

namespace App\Http\Requests\Ledger;

use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use Illuminate\Validation\Rule;

/** Lançar uma compra, à vista ou em parcelas (a quantidade e o "por parcela" ou "total" só existem aqui). */
class MovementStoreRequest extends MovementRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            ...$this->movementRules(),
            'mode' => ['required', Rule::enum(AmountMode::class)],
            // Os limites (1 a 1000) são do ProposalValidator, com a mesma mensagem do bot.
            'quantity' => ['required', 'integer'],
        ];
    }

    public function toPurchase(): NewMovements
    {
        return new NewMovements(
            $this->moneyField(),
            AmountMode::from($this->validated('mode')),
            (int) $this->validated('quantity'),
            $this->periodField(),
            $this->dateField('date_buy'),
            (int) $this->validated('member_id'),
            $this->optionalId('origin_id'),
            $this->optionalId('category_id'),
            $this->validated('description'),
        );
    }
}
