<?php

namespace App\Domain\Queries;

use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Receipt;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * O que se quer ver dos recebimentos (`query_receipts`). Mesmas regras do {@see MovementFilter}:
 * campos opcionais combinados com **E**, intervalo invertido recusado na criação, apagados fora.
 *
 * Competência = `period` (a que o pagamento quita); data = `date_receipt` (o dia em que o dinheiro entrou).
 */
final readonly class ReceiptFilter
{
    /** @throws InvalidArgumentException */
    public function __construct(
        public ?int $memberId = null,
        public ?Period $periodFrom = null,
        public ?Period $periodTo = null,
        public ?CarbonInterface $dateFrom = null,
        public ?CarbonInterface $dateTo = null,
        public ?Money $minValue = null,
        public ?Money $maxValue = null,
        public ?string $text = null,
    ) {
        FilterClauses::assertOrdered($periodFrom, $periodTo, $dateFrom, $dateTo, $minValue, $maxValue);
    }

    /**
     * @param  Builder<Receipt>  $query
     * @return Builder<Receipt>
     */
    public function apply(Builder $query): Builder
    {
        if ($this->memberId !== null) {
            $query->where('member_id', $this->memberId);
        }

        FilterClauses::periodRange($query, $this->periodFrom, $this->periodTo);
        FilterClauses::dateRange($query, 'date_receipt', $this->dateFrom, $this->dateTo);
        FilterClauses::valueRange($query, $this->minValue, $this->maxValue);
        FilterClauses::contains($query, 'description', $this->text);

        return $query;
    }
}
