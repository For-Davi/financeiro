<?php

namespace App\Http\Requests\Ledger;

use App\Domain\Queries\ReceiptFilter;

/** Filtros da lista de recebimentos: devedor, competência (de/até) e texto da descrição. */
class ReceiptIndexRequest extends LedgerFilterRequest
{
    public function toFilter(): ReceiptFilter
    {
        return new ReceiptFilter(
            memberId: $this->selected('devedor'),
            periodFrom: $this->periodOf('de'),
            periodTo: $this->periodOf('ate'),
            text: $this->filters()['busca'],
        );
    }
}
