<?php

namespace App\Domain\Queries;

use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Movement;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * O que se quer ver dos lançamentos (seção 8.2: `query_movements` e `aggregate` usam o mesmo filtro).
 * Tudo é opcional e os campos se combinam com **E**. Já nasce conferido: intervalo invertido (competência,
 * data ou valor) não chega a existir.
 *
 *  - competência = `period` (`YYYY-MM`), a que vale para saldo; data = `date_buy`, a da compra;
 *  - `text` procura na descrição (sem distinguir acento nem caixa);
 *  - `groupId` = as parcelas de uma mesma compra;
 *  - `kind` = só parceladas ou só à vista ({@see InstallmentKind}); `null` = as duas.
 *
 * Linhas apagadas (soft delete) nunca entram: o `apply()` parte do escopo padrão do model.
 */
final readonly class MovementFilter
{
    /** @throws InvalidArgumentException */
    public function __construct(
        public ?int $memberId = null,
        public ?int $originId = null,
        public ?int $categoryId = null,
        public ?Period $periodFrom = null,
        public ?Period $periodTo = null,
        public ?CarbonInterface $dateBuyFrom = null,
        public ?CarbonInterface $dateBuyTo = null,
        public ?Money $minValue = null,
        public ?Money $maxValue = null,
        public ?string $text = null,
        public ?string $groupId = null,
        public ?InstallmentKind $kind = null,
    ) {
        FilterClauses::assertOrdered($periodFrom, $periodTo, $dateBuyFrom, $dateBuyTo, $minValue, $maxValue);
    }

    /**
     * @param  Builder<Movement>  $query
     * @return Builder<Movement>
     */
    public function apply(Builder $query): Builder
    {
        foreach (['member_id' => $this->memberId, 'origin_id' => $this->originId, 'category_id' => $this->categoryId, 'group_id' => $this->groupId] as $column => $value) {
            if ($value !== null) {
                $query->where($column, $value);
            }
        }

        FilterClauses::periodRange($query, $this->periodFrom, $this->periodTo);
        FilterClauses::dateRange($query, 'date_buy', $this->dateBuyFrom, $this->dateBuyTo);
        FilterClauses::valueRange($query, $this->minValue, $this->maxValue);
        FilterClauses::contains($query, 'description', $this->text);
        $this->kind?->apply($query);

        return $query;
    }
}
