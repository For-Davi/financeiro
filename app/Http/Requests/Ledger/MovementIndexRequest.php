<?php

namespace App\Http\Requests\Ledger;

use App\Domain\Queries\MovementFilter;

/** Filtros da lista de lançamentos: devedor, origem, categoria, competência (de/até) e texto da descrição. */
class MovementIndexRequest extends LedgerFilterRequest
{
    protected const SELECTS = ['devedor', 'origem', 'categoria'];

    public function toFilter(): MovementFilter
    {
        return new MovementFilter(
            memberId: $this->selected('devedor'),
            originId: $this->selected('origem'),
            categoryId: $this->selected('categoria'),
            periodFrom: $this->periodOf('de'),
            periodTo: $this->periodOf('ate'),
            text: $this->filters()['busca'],
        );
    }
}
