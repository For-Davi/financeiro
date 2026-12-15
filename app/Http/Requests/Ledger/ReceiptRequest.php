<?php

namespace App\Http\Requests\Ledger;

use App\Domain\Actions\NewReceipt;

/** O recebimento inteiro, como o formulário o manda (criar e editar usam o mesmo corpo). */
class ReceiptRequest extends LedgerRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            ...$this->commonRules(),
            'date_receipt' => $this->dateRules(),
        ];
    }

    public function toReceipt(): NewReceipt
    {
        return new NewReceipt(
            $this->moneyField(),
            $this->periodField(),
            $this->dateField('date_receipt'),
            (int) $this->validated('member_id'),
            $this->validated('description'),
        );
    }
}
