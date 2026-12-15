<?php

namespace App\Http\Requests\Ledger;

use App\Actions\Ledger\DesiredMovement;
use App\Models\Category;
use App\Models\Origin;
use Illuminate\Validation\Rule;

/** O lançamento inteiro, como o formulário o manda (criar e editar partem daqui). */
abstract class MovementRequest extends LedgerRequest
{
    /** @return array<string, list<mixed>> */
    protected function movementRules(): array
    {
        return [
            ...$this->commonRules(),
            'date_buy' => $this->dateRules(),
            'origin_id' => ['present', 'nullable', 'integer', Rule::exists(Origin::class, 'id')],
            'category_id' => ['present', 'nullable', 'integer', Rule::exists(Category::class, 'id')],
        ];
    }

    /** Como o administrador quer o lançamento (usado na edição; na criação, o {@see MovementStoreRequest::toPurchase()}). */
    public function toDesired(): DesiredMovement
    {
        return new DesiredMovement(
            $this->moneyField(),
            $this->dateField('date_buy'),
            $this->periodField(),
            (int) $this->validated('member_id'),
            $this->optionalId('origin_id'),
            $this->optionalId('category_id'),
            $this->validated('description'),
        );
    }
}
